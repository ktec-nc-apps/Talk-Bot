<?php
/**
 * 6. A message parked for the fallback job must not land in the app config,
 * where "occ config:list" prints it and every request loads it; the job must
 * still get it back, once.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

attempt('a parked message stays out of the app config', function () {
	$configWrites = [];
	$config = stub(OCP\IConfig::class, [
		'setAppValue' => function ($app, $key, $value) use (&$configWrites) { $configWrites[$key] = $value; },
		'getAppValue' => function ($app, $key, $default = '') use (&$configWrites) { return $configWrites[$key] ?? $default; },
		'deleteAppValue' => function ($app, $key) use (&$configWrites) { unset($configWrites[$key]); },
	]);
	$appConfigWrites = [];
	$appConfig = stub(OCP\IAppConfig::class, [
		'setValueString' => function ($app, $key, $value, $lazy = false, $sensitive = false) use (&$appConfigWrites) { $appConfigWrites[$key] = $value; return true; },
	]);
	// the app's data folder, in memory
	$files = [];
	$file = static function (string $name) use (&$files): object {
		return stub(OCP\Files\SimpleFS\ISimpleFile::class, [
			'getName' => static fn () => $name,
			'getContent' => function () use (&$files, $name) { return $files[$name]; },
			'delete' => function () use (&$files, $name) { unset($files[$name]); },
		]);
	};
	$folder = stub(OCP\Files\SimpleFS\ISimpleFolder::class, [
		'newFile' => function ($n, $c = null) use (&$files, $file) { $files[$n] = (string)$c; return $file($n); },
		'getFile' => function ($n) use (&$files, $file) {
			if (!isset($files[$n])) {
				throw new OCP\Files\NotFoundException($n);
			}
			return $file($n);
		},
		'getDirectoryListing' => function () use (&$files, $file) { return array_map($file, array_keys($files)); },
	]);
	$time = stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1_800_000_000]);
	$random = stub(OCP\Security\ISecureRandom::class, ['generate' => static fn ($l, $c = '') => str_repeat('a', $l)]);
	$pending = !class_exists(OCA\TalkBot\Service\PendingStore::class) ? null : build(OCA\TalkBot\Service\PendingStore::class, [
		'appData' => stub(OCP\Files\IAppData::class, ['getFolder' => static fn ($n) => $folder]),
		'timeFactory' => $time, 'random' => $random, 'config' => $config,
	]);
	$store = [];
	$factory = cacheFactory(memcache($store));
	server([OCP\IConfig::class => $config, OCP\IAppConfig::class => $appConfig, OCP\ICacheFactory::class => $factory]);
	$client = stub(OCP\Http\Client\IClient::class, ['post' => static function ($u, $o = []) {
		throw new RuntimeException('Failed to connect to localhost port 443: Connection refused');
	}]);
	$jobs = [];
	$async = build(OCA\TalkBot\Service\AsyncService::class, [
		'config' => config(),
		'clientService' => stub(OCP\Http\Client\IClientService::class, ['newClient' => static fn () => $client]),
		'urlGenerator' => stub(OCP\IURLGenerator::class, ['getAbsoluteURL' => static fn ($u) => 'https://localhost' . $u]),
		'random' => $random, 'timeFactory' => $time,
		'jobList' => stub(OCP\BackgroundJob\IJobList::class, ['add' => function ($job, $arg = null) use (&$jobs) { $jobs[] = $arg; }]),
		'logger' => logger(), 'cacheFactory' => $factory, 'pending' => $pending,
	]);
	$text = str_repeat('秘密の相談です。', 100);
	$async->dispatch('tok', 'alice', 1, $text);

	$inConfig = array_filter(array_merge($configWrites, $appConfigWrites), static fn ($v) => $v === $text);
	check('a parked message stays out of the app config', count($jobs) === 1 && $inConfig === [], implode(',', array_keys($inConfig)));

	// the job gets it back, and only once
	$got = [];
	$reply = new class($got) extends OCA\TalkBot\Service\ReplyService {
		public function __construct(private array &$got) {
		}
		public function process(string $token, string $userId, int $messageId, string $text): void {
			$this->got[] = $text;
		}
	};
	$job = build(OCA\TalkBot\BackgroundJob\ReplyJob::class, ['replyService' => $reply, 'pending' => $pending]);
	$run = new ReflectionMethod($job, 'run');
	$run->invoke($job, $jobs[0]);
	$run->invoke($job, $jobs[0]);
	check('the job gets the message back, once', $got === [$text], count($got) . ' times');
});

finish();
