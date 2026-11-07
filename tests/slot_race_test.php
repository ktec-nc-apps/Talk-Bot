<?php
/**
 * 4. Two answers taking a slot at the same moment: the second one's count must
 * not be overwritten, and the counters must not go below zero once both release.
 * The "same moment" is staged: the second request runs right after the first's inc().
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

function staged(array $ints, string &$log): array {
	$store = [];
	$reply = null;
	$slots = [];
	$cache = memcache($store, ['inc' => function () use (&$reply, &$slots) {
		$slots['B'] = $reply->takeSlot('alice');
	}]);
	$reply = replyService(['config' => config($ints), 'cacheFactory' => cacheFactory($cache)]);
	$slots['A'] = $reply->takeSlot('alice');
	$taken = $store;
	$reply->releaseSlot($slots['A'] ?? []);
	$reply->releaseSlot($slots['B'] ?? []);
	return [$taken, $store];
}

attempt('the per-minute count keeps both questions', function () {
	$log = '';
	[$taken] = staged(['rate_per_minute' => 10, 'max_parallel_user' => 5, 'max_parallel_total' => 5], $log);
	$rate = array_values(array_filter($taken, static fn ($k) => str_starts_with($k, 'rate_'), ARRAY_FILTER_USE_KEY));
	check('the per-minute count keeps both questions', ($rate[0] ?? null) === 2, json_encode($taken));
});

attempt('the running counts come back to zero, not below', function () {
	$log = '';
	[$taken, $after] = staged(['rate_per_minute' => 0, 'max_parallel_user' => 5, 'max_parallel_total' => 5], $log);
	check('two answers running are counted as two', ($taken['run_user_alice'] ?? null) === 2, json_encode($taken));
	$left = (int)($after['run_user_alice'] ?? 0);
	check('the running counts come back to zero, not below', $left === 0, json_encode($after));
});

finish();
