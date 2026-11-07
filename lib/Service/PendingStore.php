<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 KTEC
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\TalkBot\Service;

use OCP\AppFramework\Utility\ITimeFactory;
use OCP\Files\IAppData;
use OCP\Files\NotFoundException;
use OCP\Files\SimpleFS\ISimpleFolder;
use OCP\IConfig;
use OCP\Security\ISecureRandom;

/**
 * Where a message waits for the fallback background job (AsyncService).
 *
 * It is a file in the app's data folder, one per message. It used to be an app
 * config value: those are loaded on every request and printed by
 * "occ config:list", which showed people's chat messages to whoever ran it.
 * The time is part of the name, so one the job never came for can be swept.
 */
class PendingStore {

	private const FOLDER = 'pending';

	/** The old place, still read and swept for messages parked before the change. */
	private const LEGACY_PREFIX = 'pending_';

	public function __construct(
		private IAppData $appData,
		private ITimeFactory $timeFactory,
		private ISecureRandom $random,
		private IConfig $config,
	) {
	}

	/** Park $text and return the reference the job fetches it by. */
	public function park(string $text): string {
		$ref = $this->timeFactory->getTime() . '_' . $this->random->generate(24, ISecureRandom::CHAR_ALPHANUMERIC);
		$this->folder()->newFile($ref, $text);
		return $ref;
	}

	/** The parked text, removed as it is handed over; '' when there is none. */
	public function take(string $ref): string {
		if (preg_match('/^[A-Za-z0-9_]+$/', $ref) !== 1) {
			return '';
		}
		try {
			$file = $this->folder()->getFile($ref);
			$text = $file->getContent();
			$file->delete();
			return $text;
		} catch (NotFoundException) {
		}
		$key = self::LEGACY_PREFIX . $ref;
		$text = $this->config->getAppValue('ktec_talkbot', $key, '');
		if ($text !== '') {
			$this->config->deleteAppValue('ktec_talkbot', $key);
		}
		return $text;
	}

	/** Drop what was parked before $before (a unix time). */
	public function sweep(int $before): void {
		foreach ($this->folder()->getDirectoryListing() as $file) {
			if (preg_match('/^(\d+)_/', $file->getName(), $m) === 1 && (int)$m[1] < $before) {
				$file->delete();
			}
		}
		foreach ($this->config->getAppKeys('ktec_talkbot') as $key) {
			if (preg_match('/^' . self::LEGACY_PREFIX . '(\d+)_/', $key, $m) === 1 && (int)$m[1] < $before) {
				$this->config->deleteAppValue('ktec_talkbot', $key);
			}
		}
	}

	private function folder(): ISimpleFolder {
		try {
			return $this->appData->getFolder(self::FOLDER);
		} catch (NotFoundException) {
			return $this->appData->newFolder(self::FOLDER);
		}
	}
}
