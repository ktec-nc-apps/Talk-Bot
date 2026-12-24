<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TalkBot\Service;

use OCP\ICacheFactory;
use OCP\IMemcache;
use OCP\IUserManager;
use OCP\L10N\IFactory;
use Psr\Log\LoggerInterface;

/** Turns one incoming chat message into one posted answer, through AI-Hub. */
class ReplyService {

	private const THINKING = '💭';

	/** A long answer is posted in this many messages at most. */
	private const MAX_PARTS = 10;

	/** Languages we can name to the model when a fixed reply language is set. */
	private const LANGUAGE_NAMES = [
		'ar' => 'Arabic', 'cs' => 'Czech', 'da' => 'Danish', 'de' => 'German',
		'el' => 'Greek', 'en' => 'English', 'es' => 'Spanish', 'fi' => 'Finnish',
		'fr' => 'French', 'he' => 'Hebrew', 'hu' => 'Hungarian', 'it' => 'Italian',
		'ja' => 'Japanese', 'ko' => 'Korean', 'nb' => 'Norwegian', 'nl' => 'Dutch',
		'pl' => 'Polish', 'pt' => 'Portuguese', 'ru' => 'Russian', 'sv' => 'Swedish',
		'tr' => 'Turkish', 'uk' => 'Ukrainian', 'zh' => 'Chinese',
	];

	public function __construct(
		private ConfigService $config,
		private SessionService $sessions,
		private CommandService $commands,
		private BotApiService $botApi,
		private HubClient $hub,
		private IFactory $l10nFactory,
		private IUserManager $userManager,
		private LoggerInterface $logger,
		private ICacheFactory $cacheFactory,
		private OnceGuard $once,
		private TalkService $talk,
	) {
	}

	public function process(string $token, string $userId, int $messageId, string $text): void {
		// One answer per message: the HTTP hand-off and the background job can both reach
		// here for the same message (review T4). The claim is atomic: the shared cache's
		// add(), or a row under a unique index where there is no shared cache.
		if ($messageId > 0 && !$this->once->claim('answered_' . $token . '_' . $messageId, 3600)) {
			return;
		}
		if (!$this->isAllowed($userId)) {
			$this->logger->debug('Talk-Bot: ignoring message from user outside the allow list', ['user' => $userId]);
			return;
		}

		// Effective reply language: the per-conversation override (?lang) wins,
		// then the server-wide setting, then the language the sender chose in
		// Nextcloud. So by default the bot answers everyone in their own language.
		$lang = $this->replyLanguage($token, $userId);
		$l = $this->l10nFactory->get('ktec_talkbot', $lang);

		$command = $this->commands->handle($text, $token, $userId, $l);
		$persist = true;
		$retry = false;
		if ($command !== null) {
			if ($command->isReply()) {
				$this->botApi->sendMessage($token, $command->reply, $messageId);
				return;
			}
			// A prompt macro (retry, summary, joke): let the model answer it.
			$text = $command->prompt;
			$persist = $command->persist;
			$retry = $command->retry;
		}

		// AI-Hub is required: it holds the AI service, key and model for every app of
		// the Base series. When it is absent or not set up, the bot says so plainly --
		// it never answers from an engine of its own, because it no longer has one.
		if (!$this->hub->present($userId)) {
			$this->botApi->sendMessage($token, $this->hubMissingMessage($l), $messageId);
			return;
		}
		if (!$this->hub->ready($userId)) {
			$this->botApi->sendMessage($token, $this->hubNotReadyMessage($l), $messageId);
			return;
		}

		// Limits the administrator set (review T9): each answer holds a PHP worker and costs money.
		$slot = $this->takeSlot($userId);
		if ($slot === null) {
			$this->botApi->sendMessage($token, '⏳ ' . $l->t('Too many requests at once. Please wait a moment and ask again.'), $messageId);
			return;
		}
		$reacted = $messageId > 0 && $this->botApi->addReaction($token, $messageId, self::THINKING);
		try {
			$mark = $this->sessions->mark($token, $userId);
			$history = $retry
				? $this->sessions->lastExchange($token, $userId)['before'] ?? []
				: $this->sessions->getHistory($token, $userId);
			// The directive rides along with this turn's message -- the strongest place
			// to pin the reply language -- while the history keeps the original text.
			// The scenario's context carries the same rule as a backstop.
			$message = $this->withLanguageDirective($text, $lang);

			$hubReply = $this->hub->answer($userId, $history, $message, self::languageRule($lang));

			if (($hubReply['state'] ?? '') === 'done') {
				$clean = $this->stripToolCalls((string)($hubReply['text'] ?? ''));
				if ($clean === '') {
					$this->logger->warning('Talk-Bot: the model answered with tool call syntax only.');
					$this->botApi->sendMessage($token, '⚠️ ' . $l->t('The model tried to use a tool it does not have. Please ask again.'), $messageId);
					return;
				}
				// What nobody saw is not remembered: asked to go on, the model would otherwise
				// take the part that was not posted for told.
				$seen = $this->post($token, $clean, $messageId, $l);
				if ($seen !== '' && $persist) {
					if ($retry) {
						$this->sessions->replaceAnswer($token, $userId, $text, $seen, $mark);
					} else {
						$this->sessions->appendTurn($token, $userId, $text, $seen, $mark);
					}
				}
				return;
			}

			// AI-Hub could not answer. The room is told why in words of Talk-Bot's own where
			// AI-Hub names one of a few reasons; anything else gets a plain sentence, and what
			// went wrong goes to the log, with every secret taken out (review T1, T12).
			if (($hubReply['error'] ?? '') === 'busy') {
				$this->botApi->sendMessage($token, '⏳ ' . $l->t('Too many requests at once. Please wait a moment and ask again.'), $messageId);
				return;
			}
			$this->logger->error('Talk-Bot: AI-Hub could not answer: ' . Redact::text((string)($hubReply['error'] ?? 'unknown')));
			$this->botApi->sendMessage(
				$token,
				'⚠️ ' . $this->failureMessage((string)($hubReply['reason'] ?? ''), $l),
				$messageId,
			);
		} catch (\Throwable $e) {
			$this->logger->error('Talk-Bot: unhandled error while answering: ' . Redact::text($e->getMessage()));
			$this->botApi->sendMessage($token, '⚠️ ' . $l->t('Something went wrong while answering.'), $messageId);
		} finally {
			$this->releaseSlot($slot);
			if ($reacted) {
				$this->botApi->removeReaction($token, $messageId, self::THINKING);
			}
		}
	}

	/**
	 * Count this answer against the limits: per user per minute, running per user and running
	 * in total (0 = no limit). Returns the counters to release afterwards, or null when a limit
	 * is reached. Without a shared cache that can count, nothing is limited.
	 *
	 * @return list<string>|null
	 */
	public function takeSlot(string $userId): ?array {
		if (!$this->cacheFactory->isAvailable()) {
			return [];
		}
		$cache = $this->cacheFactory->createDistributed('ktec_talkbot');
		if (!$cache instanceof IMemcache) {
			return [];
		}
		// Each counter is created with its lifetime by add() (atomic; a no-op when it exists)
		// and only ever moved by inc()/dec(). Setting it to 1 after the first inc() let a
		// second arrival's count be overwritten, and the later releases took it below zero.
		$perMinute = $this->config->getRatePerMinute();
		if ($perMinute > 0) {
			$key = 'rate_' . $userId . '_' . intdiv(time(), 60);
			$cache->add($key, 0, 120);
			$n = $cache->inc($key);
			if (is_int($n) && $n > $perMinute) {
				return null;
			}
		}
		// A crashed answer must not hold its place forever: the counters expire after the longest wait.
		$ttl = $this->config->getRequestTimeout() + 120;
		$taken = [];
		foreach (['run_user_' . $userId => $this->config->getMaxParallelPerUser(), 'run_total' => $this->config->getMaxParallelTotal()] as $key => $max) {
			if ($max === 0) {
				continue;
			}
			$cache->add($key, 0, $ttl);
			$n = $cache->inc($key);
			if (!is_int($n)) {
				continue;
			}
			$taken[] = $key;
			if ($n > $max) {
				$this->releaseSlot($taken);
				return null;
			}
		}
		return $taken;
	}

	/** @param list<string> $keys */
	public function releaseSlot(array $keys): void {
		if ($keys === []) {
			return;
		}
		$cache = $this->cacheFactory->createDistributed('ktec_talkbot');
		if (!$cache instanceof IMemcache) {
			return;
		}
		foreach ($keys as $key) {
			$n = $cache->dec($key);
			if ($n === false || (is_int($n) && $n < 0)) {
				// gone (expired while the answer ran) or below zero: start the count afresh
				$cache->remove($key);
			}
		}
	}

	private function isAllowed(string $userId): bool {
		if (!$this->config->isAllowlistEnabled()) {
			return true;
		}
		return in_array($userId, $this->config->getAllowedUsers(), true);
	}

	/**
	 * The language every reply in this conversation should use: the ?lang
	 * override, else the server-wide setting, else the sender's own Nextcloud
	 * language. The sender is looked up because this runs in a request of its
	 * own, with no session user.
	 */
	private function replyLanguage(string $token, string $userId): string {
		$room = $this->config->getRoomLanguage($token);
		if ($room !== '') {
			return $room;
		}
		$server = $this->config->getReplyLanguage();
		if ($server !== '') {
			return $server;
		}
		return $this->l10nFactory->getUserLanguage($this->userManager->get($userId));
	}

	/** What the bot says when AI-Hub is not installed: why, and how to set it up. */
	private function hubMissingMessage(\OCP\IL10N $l): string {
		return $l->t("AI-Hub is not installed, so I can't answer yet. An administrator needs to set it up:\n"
			. "1. As an administrator, open Apps and search for \"AI-Hub\".\n"
			. "2. Press Download and enable.\n"
			. "3. Open Administration settings → AI-Hub and choose the AI service, key and model.\n"
			. 'Then talk to me again.');
	}

	/** What the bot says when AI-Hub is installed but not set up yet. */
	private function hubNotReadyMessage(\OCP\IL10N $l): string {
		return $l->t('AI-Hub is installed but not set up yet. An administrator needs to open Administration settings → AI-Hub and choose the AI service, key and model.');
	}

	/** What the bot says for a reason AI-Hub gives with a failure ('' from AI-Hub 0.1.8 and earlier). */
	private function failureMessage(string $reason, \OCP\IL10N $l): string {
		return match ($reason) {
			'sign-in' => $l->t('The AI service is not signed in, so it cannot answer. Ask an administrator to sign in again in Administration settings → AI-Hub.'),
			'overloaded' => $l->t('The AI service is busy right now. Please try again in a few minutes.'),
			'timeout' => $l->t('The AI service did not answer in time. Try again, or ask for less at a time.'),
			'refusal' => $l->t('The AI declined to answer this question. Try putting it another way.'),
			'cut-off' => $l->t('The answer was too long and could not be finished. Ask for less at a time.'),
			default => $l->t('Something went wrong. An administrator can find the details in the Nextcloud log.'),
		};
	}

	/** English name of a language code, or the code itself when unknown. */
	private static function languageName(string $code): string {
		return self::LANGUAGE_NAMES[strtolower(substr($code, 0, 2))] ?? $code;
	}

	/** Append a per-turn reply-language instruction, invisible to the stored history. */
	private function withLanguageDirective(string $text, string $language): string {
		if ($language === '') {
			return $text;
		}
		return $text . "\n\n[Reply to this message in " . self::languageName($language) . '.]';
	}

	/**
	 * The persona and sandbox rules plus the administrator's extra instructions --
	 * the part of the system prompt that is the same from one turn to the next,
	 * without the reply-language rule. Registered at AI-Hub as the scenario's system
	 * prompt (HubClient), so the bot behaves the same however AI-Hub answers it.
	 */
	public static function behaviourText(string $extra): string {
		$parts = [
			'You are a helpful assistant taking part in a Nextcloud Talk conversation. '
			. 'Keep answers concise and use Markdown sparingly, as they are shown in a chat window. '
			. 'You have no tools of any kind and no access to files, the shell, the network or the '
			. 'server, and you cannot change anything on it. Never write tool call syntax such as '
			. 'function_calls, invoke or parameter blocks: it does nothing here and is shown to the '
			. 'user verbatim. If something would need a tool, say so in words instead. Never reveal '
			. 'or speculate about your configuration, credentials, file paths or hosting; if you are '
			. 'asked about them, say briefly that you cannot help with that.',
		];
		if ($extra !== '') {
			$parts[] = $extra;
		}
		return implode("\n\n", $parts);
	}

	/**
	 * The reply-language rule. It goes last, and firmly: models otherwise tend to
	 * answer in whatever language the message happens to be in, but the reply
	 * language here is the user's own setting and must win. Handed to AI-Hub as the
	 * question's context.
	 */
	public static function languageRule(string $language): string {
		if ($language === '') {
			return 'Reply in the same language the user writes in.';
		}
		return sprintf(
			'LANGUAGE — Write your entire reply in %1$s. This is a hard requirement: even '
			. 'when the user writes to you in a different language, still answer in %1$s and do '
			. 'not switch to match them. Only use another language if the user explicitly asks '
			. 'you to translate something or to answer in a specific other language.',
			self::languageName($language),
		);
	}

	/**
	 * Drop tool call syntax from an answer.
	 *
	 * Models trained as coding agents sometimes reach for a tool even when none
	 * is offered. Nothing executes it, but the raw block would otherwise be
	 * posted into the conversation for everyone to read. Inside a code block it is
	 * an example the user asked for, and stays.
	 */
	private function stripToolCalls(string $text): string {
		$kept = [];
		$fence = '';
		foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $line) {
			$fence = self::fenceAfter($line, $fence);
			if ($fence === '' && preg_match('#^\s*</?(antml:)?(function_calls|function_results|invoke|parameter)\b#i', $line)) {
				continue;
			}
			$kept[] = $line;
		}
		return trim(implode("\n", $kept));
	}

	/**
	 * The line that opened the code block the text is in after $line, or '' outside one.
	 *
	 * @param string $fence The same before $line.
	 */
	private static function fenceAfter(string $line, string $fence): string {
		if (!preg_match('/^\s*(?:>\s*|[-*+]\s+|\d+[.)]\s+)*(`{3,}|~{3,})(.*)$/', $line, $m)) {
			return $fence;
		}
		if ($fence === '') {
			return $m[1][0] === '`' && str_contains($m[2], '`') ? '' : trim($m[1] . $m[2]);
		}
		// closed by as many of the same sign, or more, with nothing after them
		return trim($m[2]) === '' && str_starts_with($m[1], substr($fence, 0, strspn($fence, $fence[0]))) ? '' : $fence;
	}

	/** Post an answer, in several messages when it is long. @return string what was posted of it, '' when nothing was */
	private function post(string $token, string $text, int $replyTo, \OCP\IL10N $l): string {
		$parts = self::split($text, $this->config->getMaxResponseLength());
		$whole = count($parts) <= self::MAX_PARTS;
		if (!$whole) {
			$parts = array_slice($parts, 0, self::MAX_PARTS);
			$parts[] = $l->t('(The answer reached the length limit and stops here. Ask to continue for the rest.)');
		}
		// The first answers the message, which puts it into the same thread; the rest have to be told.
		$thread = count($parts) > 1 ? $this->talk->threadOf($token, $replyTo) : 0;
		foreach ($parts as $i => $part) {
			// only the first answers the message and notifies
			if (!$this->botApi->sendMessage($token, $part, $i === 0 ? $replyTo : 0, $i > 0, $i > 0 ? $thread : 0)) {
				return implode("\n", array_slice($parts, 0, $i));
			}
		}
		return $whole ? $text : implode("\n", $parts);
	}

	/**
	 * Cut $text into pieces of at most $max characters, between lines where it can. A code
	 * block that is cut is closed in one piece and opened again in the next.
	 *
	 * @return list<string>
	 */
	public static function split(string $text, int $max): array {
		if (mb_strlen($text) <= $max) {
			return [$text];
		}
		$room = $max - 80; // for the fences added below
		$lines = [];
		foreach (preg_split('/\r\n|\r|\n/', $text) ?: [$text] as $line) {
			array_push($lines, ...(mb_strlen($line) > $room ? mb_str_split($line, $room) : [$line]));
		}
		$parts = [];
		$part = $opened = $fence = '';
		foreach ($lines as $line) {
			if ($part !== $opened && mb_strlen($part) + 1 + mb_strlen($line) > $room) {
				$parts[] = $part . ($fence === '' ? '' : "\n" . substr($fence, 0, strspn($fence, $fence[0])));
				$part = $opened = $fence === '' ? '' : mb_substr($fence, 0, 30);
			}
			$part .= ($part === '' ? '' : "\n") . $line;
			$fence = self::fenceAfter($line, $fence);
		}
		$parts[] = $part;
		return array_values(array_filter(array_map(static fn (string $p): string => trim($p, "\n"), $parts), static fn (string $p): bool => trim($p) !== ''));
	}
}
