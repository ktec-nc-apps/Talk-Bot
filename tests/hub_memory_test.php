<?php
/**
 * 2. Talk-Bot's history is the only memory of a conversation: AI-Hub is asked to keep none,
 * so there is nothing there of a turn Talk-Bot does not keep (?joke, ?summary, an answer
 * nobody saw), and nothing that could differ after ?undo or ?reset.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

attempt('?joke is asked without a conversation token', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub]);
	$reply->process('tok', 'alice', 8, '?joke');
	$opts = $aihub->asked[0]['options'] ?? null;
	check('?joke is asked without a conversation token', is_array($opts) && !isset($opts['conversation']), json_encode($opts));
});

attempt('an ordinary turn is asked without one too, with Talk-Bot\'s history', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$sessions = sessions();
	$sessions->history = [['role' => 'user', 'text' => 'q0'], ['role' => 'assistant', 'text' => 'a0']];
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'sessions' => $sessions]);
	$reply->process('tok', 'alice', 9, 'hello');
	$asked = $aihub->asked[0] ?? [];
	check('an ordinary turn is asked without one too', isset($asked['options']) && !isset($asked['options']['conversation']), json_encode($asked['options'] ?? null));
	check('...with Talk-Bot\'s own history before it', array_slice(array_column($asked['messages'] ?? [], 'text'), 0, 2) === ['q0', 'a0'], json_encode($asked['messages'] ?? null));
});

attempt('an answer Talk refused is remembered nowhere', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$sessions = sessions();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'botApi' => botApi(false), 'sessions' => $sessions]);
	$reply->process('tok', 'alice', 10, 'hello');
	check('an answer Talk refused is remembered nowhere', $sessions->history === [] && !isset($aihub->asked[0]['options']['conversation']), json_encode($sessions->history));
});

finish();
