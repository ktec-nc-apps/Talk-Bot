<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TalkBot\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\DB\Exception as DBException;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\ICacheFactory;
use OCP\IDBConnection;
use OCP\IMemcache;
use Psr\Log\LoggerInterface;

/**
 * Lets a thing happen once: the first claim of a key wins, every later one loses.
 *
 * With a shared cache this is the cache's atomic add(), as before. Without one,
 * Nextcloud hands out a cache that forgets everything, so the claim is a row in
 * talkbot_once instead, whose unique index makes the database the referee. Rows
 * are swept by HistoryExpiry once they are past any window they guard.
 */
class OnceGuard {

	public const TABLE = 'talkbot_once';

	/** Rows older than this are of no further use (the longest window is an hour). */
	public const KEEP = 86400;

	public function __construct(
		private ICacheFactory $cacheFactory,
		private IDBConnection $db,
		private ITimeFactory $timeFactory,
		private LoggerInterface $logger,
	) {
	}

	/** True the first time $key is claimed within $ttl seconds, false after that. */
	public function claim(string $key, int $ttl): bool {
		if ($this->cacheFactory->isAvailable()) {
			$cache = $this->cacheFactory->createDistributed('ktec_talkbot');
			if ($cache instanceof IMemcache) {
				return $cache->add($key, 1, $ttl);
			}
		}
		$insert = $this->db->getQueryBuilder();
		$insert->insert(self::TABLE)->values([
			'once_key' => $insert->createNamedParameter(hash('sha256', $key)),
			'created_at' => $insert->createNamedParameter($this->timeFactory->getTime(), IQueryBuilder::PARAM_INT),
		]);
		try {
			$insert->executeStatement();
			return true;
		} catch (DBException $e) {
			if ($e->getReason() === DBException::REASON_UNIQUE_CONSTRAINT_VIOLATION) {
				return false;
			}
			// The table is missing until the app's migration ran (it runs on an app update).
			// Answering as before this guard existed beats not answering at all.
			$this->logger->error('Talk-Bot: could not record a one-time key: ' . $e->getMessage());
			return true;
		}
	}

	/** Drop claims made before $before (a unix time). @return int rows removed */
	public function sweep(int $before): int {
		$q = $this->db->getQueryBuilder();
		return $q->delete(self::TABLE)
			->where($q->expr()->lt('created_at', $q->createNamedParameter($before, IQueryBuilder::PARAM_INT)))
			->executeStatement();
	}
}
