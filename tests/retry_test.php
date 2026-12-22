<?php
/** ?retry keeps the exchange it asks about until a new answer is there to take its place. */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

$old = [['role' => 'user', 'text' => 'q0'], ['role' => 'assistant', 'text' => 'a0'], ['role' => 'user', 'text' => 'q1'], ['role' => 'assistant', 'text' => 'a1']];
/** @return array{0: string, 1: object, 2: list<string>} the history after ?retry, AI-Hub, what was posted */
$retry = static function (array $parts, array $replies = [], array $cfg = []) use ($old): array {
	$row = ['history' => json_encode($parts['history'] ?? $old)];
	$store = [];
	$aihub = new OCA\AIHub\Service\HubService();
	$aihub->replies = $replies;
	$sessions = sessionService($row, memcache($store));
	$bot = botApi($parts['deliver'] ?? true);
	$service = replyService(['hub' => hubClient($parts['members'] ?? ['*']), 'aihub' => $aihub, 'sessions' => $sessions, 'botApi' => $bot, 'config' => config($cfg)]);
	if (isset($parts['before'])) {
		$parts['before']($service);
	}
	$service->process('tok', 'alice', 50, '?retry');
	return [implode(' ', array_column($sessions->getHistory('tok', 'alice'), 'text')), $aihub, $bot->sent];
};

attempt('a new answer', function () use ($retry) {
	[$h, $aihub] = $retry([], ['better']);
	check('a new answer takes the old one\'s place', $h === 'q0 a0 q1 better', $h);
	$told = array_column($aihub->asked[0]['messages'], 'text');
	check('the model is asked with what came before that question, not with its old answer', count($told) === 3 && $told[1] === 'a0' && str_starts_with($told[2], 'q1'), json_encode($told));
});
attempt('failures', function () use ($retry) {
	foreach (['AI-Hub is busy' => [['state' => 'error', 'error' => 'busy']], 'the service fails' => [['state' => 'error', 'error' => 'x']], 'AI-Hub breaks' => [static fn () => throw new RuntimeException('x')]] as $how => $replies) {
		[$h] = $retry([], $replies);
		check("$how: the exchange is still there", $h === 'q0 a0 q1 a1', $h);
	}
	[$h] = $retry(['deliver' => false], ['better']);
	check('Talk does not take the new answer: the exchange is still there', $h === 'q0 a0 q1 a1', $h);
	[$h, , $sent] = $retry(['members' => []]);
	check('AI-Hub is not there: the exchange is still there', $h === 'q0 a0 q1 a1' && count($sent) === 1, $h);
	[$h] = $retry(['before' => static fn ($s) => $s->takeSlot('alice')], [], ['max_parallel_user' => 1]);
	check('too many at once: the exchange is still there', $h === 'q0 a0 q1 a1', $h);
});
attempt('meanwhile', function () use ($old) {
	foreach (['?undo' => 'q0 a0', '?reset' => ''] as $command => $want) {
		$row = ['history' => json_encode($old)];
		$store = [];
		$aihub = new OCA\AIHub\Service\HubService();
		$sessions = sessionService($row, memcache($store));
		$service = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'sessions' => $sessions]);
		$aihub->replies = [static function () use ($service, $command) { $service->process('tok', 'alice', 51, $command); return 'better'; }];
		$service->process('tok', 'alice', 50, '?retry');
		$h = implode(' ', array_column($sessions->getHistory('tok', 'alice'), 'text'));
		check("$command while the new answer is made: it does not come back", $h === $want, $h);
	}
	$row = ['history' => json_encode($old)];
	$store = [];
	$aihub = new OCA\AIHub\Service\HubService();
	$sessions = sessionService($row, memcache($store));
	$service = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'sessions' => $sessions]);
	$aihub->replies = [static function () use ($service) { $service->process('tok', 'alice', 51, 'q2'); return 'better'; }, 'a2'];
	$service->process('tok', 'alice', 50, '?retry');
	$h = implode(' ', array_column($sessions->getHistory('tok', 'alice'), 'text'));
	check('another message while the new answer is made: both are kept, in order', $h === 'q0 a0 q1 better q2 a2', $h);
});
finish();
