<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TalkBot\BackgroundJob;

use OCA\TalkBot\Service\ConfigService;
use OCA\TalkBot\Service\HubClient;
use OCA\TalkBot\Service\OnceGuard;
use OCA\TalkBot\Service\PendingStore;
use OCA\TalkBot\Service\SessionService;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\BackgroundJob\TimedJob;

/** Drops conversation histories older than the administrator's limit, once a day (review T15). */
class HistoryExpiry extends TimedJob {
	public function __construct(
		ITimeFactory $time,
		private ConfigService $config,
		private SessionService $sessions,
		private PendingStore $pending,
		private HubClient $hub,
		private OnceGuard $once,
	) {
		parent::__construct($time);
		$this->setInterval(24 * 3600);
		$this->setTimeSensitivity(self::TIME_INSENSITIVE);
	}

	protected function run($argument): void {
		$days = $this->config->getHistoryDays();
		if ($days > 0) {
			$before = $this->time->getTime() - $days * 86400;
			// AI-Hub's memory of these conversations goes with them.
			foreach ($this->sessions->conversationsOlderThan($before) as [$token, $userId]) {
				try {
					$this->hub->forget($userId, $this->hub->conversationId($token, $userId));
				} catch (\Throwable) {
					// AI-Hub's own memory lapses by itself; the history here is removed regardless
				}
			}
			$this->sessions->deleteOlderThan($before);
		}
		// Messages parked for the fallback job (AsyncService) that nobody came for: the
		// name carries the time they were parked, and a day is far past any cron run.
		$this->pending->sweep($this->time->getTime() - 86400);
		// One-time keys (OnceGuard) long past the windows they guard.
		$this->once->sweep($this->time->getTime() - OnceGuard::KEEP);
	}
}
