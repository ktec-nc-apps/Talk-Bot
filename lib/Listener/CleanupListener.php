<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TalkBot\Listener;

use OCA\TalkBot\Service\ConfigService;
use OCA\TalkBot\Service\HubClient;
use OCA\TalkBot\Service\SessionService;
use OCP\EventDispatcher\Event;
use OCP\EventDispatcher\IEventListener;
use OCP\User\Events\UserDeletedEvent;

/**
 * What the bot remembers goes when the account or the conversation goes (review T15):
 * the conversation history, and a conversation's reply-language setting.
 *
 * @template-implements IEventListener<Event>
 */
class CleanupListener implements IEventListener {
	public function __construct(
		private SessionService $sessions,
		private ConfigService $config,
		private HubClient $hub,
	) {
	}

	public function handle(Event $event): void {
		if ($event instanceof UserDeletedEvent) {
			$uid = $event->getUser()->getUID();
			$this->forgetAtHub($this->sessions->conversationsOfUser($uid));
			$this->sessions->deleteForUser($uid);
			return;
		}
		// Talk's RoomDeletedEvent; named by string so this works without Talk installed
		if (is_a($event, 'OCA\Talk\Events\RoomDeletedEvent') && method_exists($event, 'getRoom')) {
			$token = (string)$event->getRoom()->getToken();
			$this->forgetAtHub($this->sessions->conversationsInRoom($token));
			$this->sessions->deleteForRoom($token);
			$this->config->setRoomLanguage($token, '');
		}
	}

	/**
	 * Drop AI-Hub's memory of these conversations as well; it is kept apart from
	 * Talk-Bot's own and would otherwise outlive the user or room.
	 *
	 * @param list<array{0: string, 1: string}> $conversations [token, user id] pairs
	 */
	private function forgetAtHub(array $conversations): void {
		foreach ($conversations as [$token, $userId]) {
			try {
				$this->hub->forget($userId, $this->hub->conversationId($token, $userId));
			} catch (\Throwable) {
				// cleaning up must never stop the deletion it follows
			}
		}
	}
}
