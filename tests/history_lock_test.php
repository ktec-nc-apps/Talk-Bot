<?php
/**
 * 7. The history lock: a request that gave up waiting must not remove the lock
 * another request still holds, and ?undo/?retry must take the lock as saving does.
 * Takes about 10 seconds: the first check waits out the lock as the code does.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

/** A database holding one conversation's history row, as SessionService reads and writes it. */
function db(array &$row): object {
	$qb = null;
	$make = function () use (&$row, &$qb): object {
		$state = ['op' => 'select', 'set' => []];
		$self = null;
		$chain = function (string $op = '') use (&$self, &$state) {
			return function (...$a) use (&$self, &$state, $op) {
				if ($op !== '') {
					$state['op'] = $op;
				}
				return $self;
			};
		};
		$self = stub(OCP\DB\QueryBuilder\IQueryBuilder::class, [
			'select' => $chain('select'), 'from' => $chain(), 'where' => $chain(), 'andWhere' => $chain(),
			'setMaxResults' => $chain(), 'update' => $chain('update'), 'insert' => $chain('insert'), 'delete' => $chain('delete'),
			'set' => function ($k, $v) use (&$self, &$state) { $state['set'][$k] = $v; return $self; },
			'values' => function (array $v) use (&$self, &$state) { $state['set'] = $v; return $self; },
			'expr' => static fn () => stub(OCP\DB\QueryBuilder\IExpressionBuilder::class, [
				'eq' => static fn (...$a) => '1=1', 'lt' => static fn (...$a) => '1=1',
			]),
			'createNamedParameter' => static fn ($v, $t = null, $p = null) => $v,
			'executeQuery' => function ($c = null) use (&$row) {
				$rows = $row === [] ? [] : [$row];
				return stub(OCP\DB\IResult::class, ['fetch' => function ($m = null) use (&$rows) { return array_shift($rows) ?? false; }]);
			},
			'executeStatement' => function ($c = null) use (&$row, &$state) {
				if ($state['op'] === 'update') {
					if ($row === []) {
						return 0;
					}
					$row['history'] = $state['set']['history'];
					return 1;
				}
				if ($state['op'] === 'insert') {
					$row = ['history' => $state['set']['history']];
				}
				return 1;
			},
		]);
		return $self;
	};
	return stub(OCP\IDBConnection::class, ['getQueryBuilder' => $make]);
}

function sessionService(array &$row, object $cache): OCA\TalkBot\Service\SessionService {
	$factory = cacheFactory($cache);
	server([OCP\ICacheFactory::class => $factory]);
	return build(OCA\TalkBot\Service\SessionService::class, [
		'db' => db($row),
		'timeFactory' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1]),
		'config' => config(),
		'cacheFactory' => $factory,
	]);
}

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
