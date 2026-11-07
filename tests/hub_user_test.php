<?php
/**
 * 1. AI-Hub switched on for one group only: the bot must check the person who
 * wrote to it, not "nobody" (the answering request has no logged-in user).
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

attempt('present() for a group member', function () {
	server([]);
	$hub = hubClient(['alice']);
	check('present() for a group member', $hub->present('alice') === true);
	check('present() for someone outside the group', $hub->present('bob') === false);
});

attempt('a group member gets an answer', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$bot = botApi();
	$reply = replyService(['aihub' => $aihub, 'botApi' => $bot]);
	$reply->process('tok', 'alice', 7, 'hello');
	check('a group member gets an answer', count($aihub->asked) === 1 && $bot->sent === ['the answer'], json_encode($bot->sent));
});

finish();
