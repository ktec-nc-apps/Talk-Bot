<?php
/**
 * Messages that arrive while an answer is being made: no exchange is lost, what the model is
 * told matches what Talk-Bot remembers, and ?reset and ?undo hold.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

/** A room with the real SessionService; $say() handles one message as the bot does. */
function room(array &$row, bool $sharedCache = true): object {
	$store = [];
	$sessions = sessionService($row, $sharedCache ? memcache($store) : null);
	$aihub = new OCA\AIHub\Service\HubService();
	$bot = botApi();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'sessions' => $sessions, 'botApi' => $bot]);
	return new class($reply, $aihub, $bot, $sessions) {
		private int $id = 100;
		public function __construct(private object $reply, public object $aihub, public object $bot, public object $sessions) {
		}
		public function say(string $text, string $user = 'alice'): void {
			$this->reply->process('tok', $user, $this->id++, $text);
		}
		public function history(): string {
			return implode(' ', array_column($this->sessions->getHistory('tok', 'alice'), 'text'));
		}
	};
}

foreach (['with a shared cache' => true, 'without one' => false] as $how => $shared) {
	attempt("two messages at once, $how", function () use ($how, $shared) {
		$row = [];
		$room = room($row, $shared);
		$room->aihub->replies = ['a0', function () use ($room) {
			$room->aihub->replies = ['a2'];
			$room->say('q2'); // arrives, and is answered, while q1 is being answered
			return 'a1';
		}];
		$room->say('q0');
		$room->say('q1');
		check("two messages at once, $how: both exchanges are kept", $room->history() === 'q0 a0 q2 a2 q1 a1', $room->history());
		$room->aihub->replies = ['a3'];
		$room->say('q3');
		$told = array_column(end($room->aihub->asked)['messages'], 'text');
		array_pop($told);
		check('...and the next question is asked with both, from the one memory there is', implode(' ', $told) === 'q0 a0 q2 a2 q1 a1' && !isset(end($room->aihub->asked)['options']['conversation']), json_encode(end($room->aihub->asked)));
	});

	attempt("?reset during an answer, $how", function () use ($how, $shared) {
		foreach (['an earlier conversation' => 'q0', 'the very first message' => null] as $what => $before) {
			$row = [];
			$room = room($row, $shared);
			if ($before !== null) {
				$room->say($before);
			}
			$room->aihub->replies = [function () use ($room) {
				$room->say('?reset');
				return 'late';
			}];
			$room->say('q1');
			check("?reset during an answer, $how, $what: it stays forgotten", $room->history() === '', $room->history());
			$room->say('q2');
			check('...and the next message begins a new conversation', count(end($room->aihub->asked)['messages']) === 1 && $room->history() === 'q2 the answer', $room->history());
		}
	});
}

attempt('?reset, then a new conversation, during an answer', function () {
	$row = [];
	$room = room($row);
	$room->say('q0');
	$room->aihub->replies = [function () use ($room) {
		$room->say('?reset');
		$room->say('new');
		return 'late';
	}];
	$room->say('q1');
	check('?reset and a new conversation during an answer: only the new one is there', $room->history() === 'new the answer', $room->history());
	$room->say('?undo');
	$room->say('?reset');
	check('?undo and ?reset leave nothing of the words behind', !str_contains($row['history'], 'new') && $room->history() === '', $row['history']);
});

attempt('?undo during an answer', function () {
	$row = [];
	$room = room($row);
	$room->say('q0');
	$room->aihub->replies = [function () use ($room) {
		$room->say('?undo');
		return 'a1';
	}];
	$room->say('q1');
	check('?undo during an answer: the one before is gone, the new one is kept', $room->history() === 'q1 a1', $room->history());
});

attempt('two people in one room', function () {
	$rows = ['alice' => [], 'bob' => []];
	$a = sessionService($rows['alice'], null);
	$b = sessionService($rows['bob'], null);
	$both = new class($a, $b) extends OCA\TalkBot\Service\SessionService {
		public function __construct(private object $a, private object $b) {
		}
		private function of(string $u): object {
			return $u === 'alice' ? $this->a : $this->b;
		}
		public function getHistory(string $t, string $u): array { return $this->of($u)->getHistory($t, $u); }
		public function mark(string $t, string $u): string { return $this->of($u)->mark($t, $u); }
		public function appendTurn(string $t, string $u, string $q, string $w, ?string $m = null): void { $this->of($u)->appendTurn($t, $u, $q, $w, $m); }
		public function reset(string $t, string $u): void { $this->of($u)->reset($t, $u); }
	};
	$aihub = new OCA\AIHub\Service\HubService();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'sessions' => $both]);
	$aihub->replies = [function () use ($reply, $aihub) {
		$aihub->replies = ['for bob'];
		$reply->process('tok', 'bob', 2, 'bob asks');
		$reply->process('tok', 'bob', 3, '?reset');
		return 'for alice';
	}];
	$reply->process('tok', 'alice', 1, 'alice asks');
	check('two people in one room at once: each has their own, and ?reset is one\'s own', array_column($a->getHistory('tok', 'alice'), 'text') === ['alice asks', 'for alice'] && $b->getHistory('tok', 'bob') === [], json_encode($rows));
});

attempt('eight processes at once without a shared cache', function () {
	$file = TB_TMP . '/row';
	file_put_contents($file, '[]');
	$pids = [];
	for ($i = 0; $i < 8; $i++) {
		if (($pid = pcntl_fork()) === 0) {
			$row = [];
			$s = sessionService($row, null);
			poke($s, 'db', fileDb($file));
			$s->appendTurn('tok', 'alice', "q$i", "a$i");
			posix_kill(getmypid(), SIGKILL);
		}
		$pids[] = $pid;
	}
	foreach ($pids as $pid) {
		pcntl_waitpid($pid, $status);
	}
	$row = [];
	$s = sessionService($row, null);
	poke($s, 'db', fileDb($file));
	$n = count($s->getHistory('tok', 'alice'));
	check('eight processes at once without a shared cache: all eight exchanges are kept', $n === 16, "$n of 16 lines");
});

attempt('a history written by the version before', function () {
	$row = ['history' => '[{"role":"user","text":"old q"},{"role":"assistant","text":"old a"}]'];
	$room = room($row);
	$room->say('q1');
	check('a history written by the version before goes on', $room->history() === 'old q old a q1 the answer', $room->history());
});

/** db() with its row in a file, so that several processes share it; reading takes a while. */
function fileDb(string $file): object {
	return stub(OCP\IDBConnection::class, ['getQueryBuilder' => static function () use ($file) {
		$row = json_decode((string)file_get_contents($file), true) ?: [];
		$qb = db($row)->getQueryBuilder();
		$write = $qb->__o['executeStatement'];
		$read = $qb->__o['executeQuery'];
		$qb->__o['executeStatement'] = function ($c = null) use ($write, &$row, $file) {
			$row = json_decode((string)file_get_contents($file), true) ?: [];
			$n = $write($c);
			file_put_contents($file, json_encode($row));
			return $n;
		};
		$qb->__o['executeQuery'] = function ($c = null) use ($read, &$row, $file) {
			$row = json_decode((string)file_get_contents($file), true) ?: [];
			usleep(30000);
			return $read($c);
		};
		return $qb;
	}]);
}
finish();
