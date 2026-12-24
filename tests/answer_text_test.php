<?php
/**
 * What is posted: examples of code whole, a long answer in several messages instead of cut
 * off, and a failure in words that say what to do.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

use OCA\TalkBot\Service\ReplyService;

$post = static function (string|array $reply, array $cfg = [], string $say = 'hello', bool|int $deliver = true): object {
	$aihub = new OCA\AIHub\Service\HubService();
	$aihub->replies = [$reply];
	$bot = botApi($deliver);
	$sessions = sessions();
	replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'botApi' => $bot, 'sessions' => $sessions, 'config' => config($cfg)])->process('tok', 'alice', 7, $say);
	return (object)['sent' => $bot->sent, 'history' => $sessions->history];
};

attempt('code', function () use ($post) {
	$xml = "An example:\n\n```xml\n<config>\n  <parameter name=\"a\">1</parameter>\n  <invoke method=\"b\"/>\n</config>\n```\nThat is all.";
	check('lines of an example in a code block stay', $post($xml)->sent === [$xml], json_encode($post($xml)->sent));
	$list = "1. First:\n   ```\n   <parameter name=\"a\">\n   ```\n2. Then:\n~~~~\n```\n<invoke>\n~~~~";
	check('...in a list, and in a block of tildes around another', $post($list)->sent === [$list], json_encode($post($list)->sent));
	$raw = "Let me look.\n<function_calls>\n<invoke name=\"Bash\">\n</invoke>\n</function_calls>\nDone.";
	check('tool call syntax in plain text is still taken out', $post($raw)->sent === ["Let me look.\nDone."], json_encode($post($raw)->sent));
	$after = "```\ncode\n```\n<invoke name=\"x\">\nend";
	check('...also after a code block', $post($after)->sent === ["```\ncode\n```\nend"], json_encode($post($after)->sent));
	$inline = "Write ```<parameter>``` there.\n<invoke name=\"x\">\nend";
	check('...and after ``` within a line', $post($inline)->sent === ["Write ```<parameter>``` there.\nend"], json_encode($post($inline)->sent));
});

attempt('long answers', function () use ($post) {
	$lines = array_map(static fn ($i) => "Line $i " . str_repeat('あ', 90), range(1, 100));
	$long = implode("\n", $lines);
	$r = $post($long);
	check('a long answer is posted whole, in several messages', count($r->sent) > 1 && implode("\n", $r->sent) === $long, count($r->sent) . ' messages, ' . mb_strlen(implode("\n", $r->sent)) . ' of ' . mb_strlen($long) . ' characters');
	check('...none longer than the limit', max(array_map('mb_strlen', $r->sent)) <= 3500, (string)max(array_map('mb_strlen', $r->sent)));
	check('...and remembered whole, once', count($r->history) === 2 && $r->history[1]['text'] === $long);
	$one = str_repeat('x', 8000);
	check('a single line longer than the limit', implode('', $post($one)->sent) === $one, json_encode(array_map('strlen', $post($one)->sent)));
	$code = "Here:\n```php\n" . implode("\n", array_map(static fn ($i) => "echo $i; // " . str_repeat('c', 60), range(1, 100))) . "\n```\nEnd.";
	$sent = $post($code)->sent;
	$ok = count($sent) > 1;
	foreach ($sent as $p) {
		$ok = $ok && preg_match_all('/^```/m', $p) % 2 === 0;
	}
	check('a code block cut in two is a code block in both', $ok && str_starts_with($sent[1] ?? '', "```php\n"), json_encode(array_map(static fn ($p) => [mb_substr($p, 0, 20), mb_substr($p, -20)], $sent)));
	$got = implode("\n", $sent);
	check('...with every line of it', preg_match_all('/^echo \d+;/m', $got) === 100);
	$r = $post(implode("\n", array_fill(0, 200, str_repeat('y', 90))), ['max_response_length' => 500]);
	check('a flood is stopped, and says so', count($r->sent) === 11 && str_contains($r->sent[10], 'stops here'), (string)count($r->sent));
	$told = $r->history[1]['text'] ?? '';
	check('...and only what was posted is remembered, so that "go on" goes on from there', $told === implode("\n", $r->sent), mb_strlen($told) . ' characters remembered, ' . mb_strlen(implode("\n", $r->sent)) . ' posted');
	$r = $post($long, [], 'hello', 2);
	check('Talk stops taking it after the second message: only those two are remembered', count($r->sent) === 2 && ($r->history[1]['text'] ?? '') === implode("\n", $r->sent), count($r->sent) . ' posted, ' . mb_strlen($r->history[1]['text'] ?? '') . ' characters remembered');
	check('...and nothing when Talk takes none of it', $post($long, [], 'hello', 0)->history === []);
	check('exactly at the limit: one message', count($post(str_repeat('z', 3500))->sent) === 1);
});

attempt('Japanese', function () use ($post) {
	// 内 共 全 先 入 公 have the byte 0x85 in them, which \R takes for a line break when a pattern has no "u"
	$text = "社内で共有する全員の予定は、先に入力してください。\r\n公開は明日です。\n終わり";
	$r = $post($text);
	check('every character arrives whole', $r->sent === [str_replace("\r\n", "\n", $text)], json_encode($r->sent, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
	check('...and the exchange can be stored', json_encode($r->history) !== false && ($r->history[1]['text'] ?? '') === str_replace("\r\n", "\n", $text), json_last_error_msg());
	$long = implode("\n", array_map(static fn ($i) => "$i 内容を共有し、先に全部入れて公開 " . str_repeat('光', 90), range(1, 100)));
	$sent = $post($long)->sent;
	check('...also in a long answer', count($sent) > 1 && implode("\n", $sent) === $long, count($sent) . ' messages');
});

attempt('threads', function () {
	foreach ([0, 42] as $thread) {
		$aihub = new OCA\AIHub\Service\HubService();
		$aihub->replies = [implode("\n", array_fill(0, 100, str_repeat('y', 90)))];
		$bot = botApi();
		replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'botApi' => $bot, 'thread' => $thread])->process('tok', 'alice', 7, 'hello');
		check($thread === 0 ? 'in the conversation itself: the first message answers, the rest follow it silently' : 'asked in a thread: the whole answer stays in it', $bot->placed === [[7, false, 0], [0, true, $thread], [0, true, $thread]], json_encode($bot->placed));
	}
});

attempt('failures', function () use ($post) {
	foreach (['sign-in' => 'sign in again', 'overloaded' => 'busy', 'timeout' => 'in time', 'refusal' => 'declined', 'cut-off' => 'too long'] as $reason => $words) {
		$sent = $post(['state' => 'error', 'error' => 'SECRET detail', 'reason' => $reason])->sent;
		check("$reason: the person is told so, without the details", count($sent) === 1 && str_contains($sent[0], $words) && !str_contains($sent[0], 'SECRET'), json_encode($sent));
	}
	$sent = $post(['state' => 'error', 'error' => 'SECRET detail'])->sent;
	check('no reason given (AI-Hub 0.1.8): the plain sentence, as before', count($sent) === 1 && str_contains($sent[0], 'Nextcloud log') && !str_contains($sent[0], 'SECRET'), json_encode($sent));
});
finish();
