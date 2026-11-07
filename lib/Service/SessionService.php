<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TalkBot\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IMemcache;

/**
 * Conversation memory: one history per (conversation, user).
 *
 * Kept deliberately small — only the last few turns are replayed to the model,
 * and anything older is dropped on write rather than accumulating forever.
 */
class SessionService {

	public const TABLE = 'talkbot_sessions';

	public function __construct(
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
		private ConfigService $config,
		private ICacheFactory $cacheFactory,
	) {
	}

	/**
	 * @return list<array{role: string, text: string}> Oldest first.
	 */
	public function getHistory(string $token, string $userId): array {
		$query = $this->db->getQueryBuilder();
		$query->select('history')
			->from(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)))
			->setMaxResults(1);

		$result = $query->executeQuery();
		$row = $result->fetch();
		$result->closeCursor();

		if ($row === false || !is_string($row['history'])) {
			return [];
		}
		$decoded = json_decode($row['history'], true);
		if (!is_array($decoded)) {
			return [];
		}

		$history = [];
		foreach ($decoded as $turn) {
			if (is_array($turn) && isset($turn['role'], $turn['text']) && is_string($turn['text'])) {
				$history[] = [
					'role' => $turn['role'] === 'assistant' ? 'assistant' : 'user',
					'text' => $turn['text'],
				];
			}
		}
		return $this->trim($history);
	}

	/** Append one exchange, keeping only the most recent turns. */
	public function appendTurn(string $token, string $userId, string $question, string $answer): void {
		// Two answers finishing together must not each write back the history they read,
		// or one exchange is lost (review T15).
		$this->locked($token, $userId, function () use ($token, $userId, $question, $answer): void {
			$history = $this->getHistory($token, $userId);
			$history[] = ['role' => 'user', 'text' => $question];
			$history[] = ['role' => 'assistant', 'text' => $answer];
			$this->store($token, $userId, $this->trim($history));
		});
	}

	/**
	 * Run $fn while holding this conversation's history lock (waits up to 10 seconds)
	 * and return what it returns. The lock holds a value of its own, and only the
	 * holder removes it: one that gave up waiting used to remove the lock of the
	 * request still writing, letting a third one in beside it.
	 */
	private function locked(string $token, string $userId, callable $fn): mixed {
		$cache = $this->cacheFactory->isAvailable() ? $this->cacheFactory->createDistributed('ktec_talkbot') : null;
		if (!$cache instanceof IMemcache) {
			return $fn();
		}
		$key = 'histlock_' . hash('sha256', $token . "\0" . $userId);
		$mine = bin2hex(random_bytes(8));
		$until = microtime(true) + 10;
		$held = true;
		while (!$cache->add($key, $mine, 30)) {
			if (microtime(true) > $until) {
				$held = false; // a crashed holder: its lock expires in 30 s, better to write than to lose it
				break;
			}
			usleep(50000);
		}
		try {
			return $fn();
		} finally {
			if ($held) {
				$cache->cad($key, $mine);
			}
		}
	}

	/** @return list<array{0: string, 1: string}> [token, user id] of every conversation $userId has here */
	public function conversationsOfUser(string $userId): array {
		$q = $this->db->getQueryBuilder();
		$q->select('token', 'user_id')->from(self::TABLE)->where($q->expr()->eq('user_id', $q->createNamedParameter($userId)));
		return $this->pairs($q);
	}

	/** @return list<array{0: string, 1: string}> [token, user id] of every conversation held in room $token */
	public function conversationsInRoom(string $token): array {
		$q = $this->db->getQueryBuilder();
		$q->select('token', 'user_id')->from(self::TABLE)->where($q->expr()->eq('token', $q->createNamedParameter($token)));
		return $this->pairs($q);
	}

	/** @return list<array{0: string, 1: string}> [token, user id] of conversations nobody wrote in since $before */
	public function conversationsOlderThan(int $before): array {
		$q = $this->db->getQueryBuilder();
		$q->select('token', 'user_id')->from(self::TABLE)->where($q->expr()->lt('updated_at', $q->createNamedParameter($before, IQueryBuilder::PARAM_INT)));
		return $this->pairs($q);
	}

	/** @return list<array{0: string, 1: string}> */
	private function pairs(IQueryBuilder $q): array {
		$result = $q->executeQuery();
		$pairs = [];
		while ($row = $result->fetch()) {
			$pairs[] = [(string)$row['token'], (string)$row['user_id']];
		}
		$result->closeCursor();
		return $pairs;
	}

	/** Forget everything remembered for a user (their account was deleted). */
	public function deleteForUser(string $userId): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)->where($q->expr()->eq('user_id', $q->createNamedParameter($userId)))->executeStatement();
	}

	/** Forget everything remembered in a conversation (it was deleted). */
	public function deleteForRoom(string $token): void {
		$q = $this->db->getQueryBuilder();
		$q->delete(self::TABLE)->where($q->expr()->eq('token', $q->createNamedParameter($token)))->executeStatement();
	}

	/** Forget conversations nobody has written in since $before (a unix time). @return int rows removed */
	public function deleteOlderThan(int $before): int {
		$q = $this->db->getQueryBuilder();
		return $q->delete(self::TABLE)->where($q->expr()->lt('updated_at', $q->createNamedParameter($before, IQueryBuilder::PARAM_INT)))->executeStatement();
	}

	/**
	 * Drop the most recent user+assistant exchange and return the user's question
	 * from it, or null if there is nothing to drop. Used by retry and undo.
	 */
	public function dropLastExchange(string $token, string $userId): ?string {
		// Under the same lock as appendTurn: an answer saved meanwhile would otherwise be
		// overwritten by the history read before it, or bring back the dropped exchange.
		return $this->locked($token, $userId, function () use ($token, $userId): ?string {
			$history = $this->getHistory($token, $userId);
			// Find the last assistant turn and the user turn right before it.
			for ($i = count($history) - 1; $i >= 1; $i--) {
				if ($history[$i]['role'] === 'assistant' && $history[$i - 1]['role'] === 'user') {
					$question = $history[$i - 1]['text'];
					array_splice($history, $i - 1, 2);
					$this->store($token, $userId, array_values($history));
					return $question;
				}
			}
			return null;
		});
	}

	public function reset(string $token, string $userId): void {
		$query = $this->db->getQueryBuilder();
		$query->delete(self::TABLE)
			->where($query->expr()->eq('token', $query->createNamedParameter($token)))
			->andWhere($query->expr()->eq('user_id', $query->createNamedParameter($userId)));
		$query->executeStatement();
	}

	public function countTurns(string $token, string $userId): int {
		return (int)floor(count($this->getHistory($token, $userId)) / 2);
	}

	/** @param list<array{role: string, text: string}> $history */
	private function store(string $token, string $userId, array $history): void {
		$now = $this->timeFactory->getTime();
		$encoded = json_encode($history, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
		if ($encoded === false) {
			return;
		}

		$update = $this->db->getQueryBuilder();
		$update->update(self::TABLE)
			->set('history', $update->createNamedParameter($encoded))
			->set('updated_at', $update->createNamedParameter($now, IQueryBuilder::PARAM_INT))
			->where($update->expr()->eq('token', $update->createNamedParameter($token)))
			->andWhere($update->expr()->eq('user_id', $update->createNamedParameter($userId)));

		if ($update->executeStatement() > 0) {
			return;
		}

		$insert = $this->db->getQueryBuilder();
		$insert->insert(self::TABLE)
			->values([
				'token' => $insert->createNamedParameter($token),
				'user_id' => $insert->createNamedParameter($userId),
				'history' => $insert->createNamedParameter($encoded),
				'updated_at' => $insert->createNamedParameter($now, IQueryBuilder::PARAM_INT),
			]);
		try {
			$insert->executeStatement();
		} catch (\Throwable) {
			// A concurrent turn inserted the row first; its content is equally valid.
		}
	}

	/**
	 * @param list<array{role: string, text: string}> $history
	 * @return list<array{role: string, text: string}>
	 */
	private function trim(array $history): array {
		$max = $this->config->getMaxHistoryTurns() * 2;
		if ($max <= 0 || count($history) <= $max) {
			return array_values($history);
		}
		return array_values(array_slice($history, -$max));
	}
}
