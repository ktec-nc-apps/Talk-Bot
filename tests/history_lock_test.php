<?php
/**
 * 7. The history lock: a request that gave up waiting must not remove the lock
 * another request still holds, and ?undo/?retry must take the lock as saving does.
 * Takes about 10 seconds: the first check waits out the lock as the code does.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

$lockKey = 'histlock_' . hash('sha256', "tok\0alice");

attempt('a request that gave up waiting leaves the holder\'s lock alone', function () use ($lockKey) {
	$row = [];
	$store = [$lockKey => 'held-by-another-request'];
	$s = sessionService($row, memcache($store));
	$s->appendTurn('tok', 'alice', 'q', 'a');
	check('the answer is saved after the wait', str_contains($row['history'] ?? '', '"q"'));
	check('a request that gave up waiting leaves the holder\'s lock alone', ($store[$lockKey] ?? null) === 'held-by-another-request', 'lock now: ' . json_encode($store[$lockKey] ?? null));
});

attempt('?undo takes the history lock', function () use ($lockKey) {
	$row = ['history' => json_encode([['role' => 'user', 'text' => 'q'], ['role' => 'assistant', 'text' => 'a']])];
	$store = [];
	$added = [];
	$cache = memcache($store);
	$cache->__o['add'] = function ($k, $v, $ttl = 0) use (&$store, &$added) {
		$added[] = $k;
		if (isset($store[$k])) {
			return false;
		}
		$store[$k] = $v;
		return true;
	};
	$s = sessionService($row, $cache);
	$q = $s->dropLastExchange('tok', 'alice');
	check('?undo drops the last exchange', $q === 'q' && $row['history'] === '[]', (string)$row['history']);
	check('?undo takes the history lock', in_array($lockKey, $added, true));
	check('?undo releases the history lock', !isset($store[$lockKey]));
});

finish();
