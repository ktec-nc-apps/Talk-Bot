<?php
/**
 * 2. A turn Talk-Bot does not keep (?joke, ?summary), or an answer nobody saw,
 * must not stay in AI-Hub's memory either.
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

attempt('an ordinary turn keeps its conversation token', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub]);
	$reply->process('tok', 'alice', 9, 'hello');
	$opts = $aihub->asked[0]['options'] ?? [];
	check('an ordinary turn keeps its conversation token', ($opts['conversation'] ?? '') !== '');
});

attempt('an answer Talk refused is forgotten at AI-Hub', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'botApi' => botApi(false)]);
	$reply->process('tok', 'alice', 10, 'hello');
	check('an answer Talk refused is forgotten at AI-Hub', count($aihub->forgotten) === 1, json_encode($aihub->forgotten));
});

finish();
