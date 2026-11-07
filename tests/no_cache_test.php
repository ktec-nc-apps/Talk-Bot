<?php
/**
 * 5. A server without memcache: Nextcloud hands out a cache that forgets
 * everything. The hand-off must still go over HTTP at once (answers in real
 * time), the same signed hand-off sent again must be refused, and one message
 * must be answered once -- the database (talkbot_once) keeps the keys.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

/** php://input serving $GLOBALS['tb_body'], as a web request would. */
final class InputStream {
	public $context;
	private int $pos = 0;
	public function stream_open($path, $mode, $options, &$opened): bool {
		if (strtolower($path) !== 'php://input') {
			return false;
		}
		return true;
	}
	public function stream_read(int $n): string|false {
		$chunk = substr($GLOBALS['tb_body'], $this->pos, $n);
		$this->pos += strlen($chunk);
		return $chunk;
	}
	public function stream_eof(): bool {
		return $this->pos >= strlen($GLOBALS['tb_body']);
	}
	public function stream_stat(): array {
		return [];
	}
}

function sendTwice(object $factory): int {
	$config = config();
	$noCache = $factory;
	$rows = [];
	server([OCP\ICacheFactory::class => $noCache]);
	$async = build(OCA\TalkBot\Service\AsyncService::class, ['config' => $config]);
	$calls = 0;
	$reply = new class($calls) extends OCA\TalkBot\Service\ReplyService {
		public function __construct(private int &$n) {
		}
		public function process(string $token, string $userId, int $messageId, string $text): void {
			$this->n++;
		}
	};
	$body = json_encode(['token' => 'tok', 'userId' => 'alice', 'messageId' => 1, 'text' => 'hi', 'time' => 1_800_000_000, 'nonce' => 'n1']);
	$request = stub(OCP\IRequest::class, ['getHeader' => static fn ($h) => $async->sign($body)]);
	$controller = build(OCA\TalkBot\Controller\ProcessController::class, [
		'async' => $async, 'replyService' => $reply, 'once' => onceGuard($noCache, $rows),
		'timeFactory' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1_800_000_000]),
	]);
	poke($controller, 'request', $request);
	$GLOBALS['tb_body'] = $body;
	stream_wrapper_unregister('php');
	stream_wrapper_register('php', InputStream::class);
	try {
		$controller->process();
		$controller->process();
	} finally {
		stream_wrapper_restore('php');
	}
	return $calls;
}

attempt('a hand-off sent twice is answered exactly once', function () {
	$n = sendTwice(cacheFactory(nullCache(), false));
	check('without memcache, a hand-off sent twice is answered exactly once', $n === 1, "answered $n times");
	$store = [];
	$n = sendTwice(cacheFactory(memcache($store)));
	check('with memcache, a hand-off sent twice is answered exactly once', $n === 1, "answered $n times");
});

attempt('without a shared cache the hand-off still goes over HTTP at once', function () {
	$noCache = cacheFactory(nullCache(), false);
	$posted = 0;
	$client = stub(OCP\Http\Client\IClient::class, ['post' => function ($url, $o = []) use (&$posted) {
		$posted++;
		throw new RuntimeException('Operation timed out after 2000 milliseconds');
	}]);
	$jobs = [];
	$folder = stub(OCP\Files\SimpleFS\ISimpleFolder::class, ['newFile' => static fn ($n, $c = null) => stub(OCP\Files\SimpleFS\ISimpleFile::class)]);
	$pending = !class_exists(OCA\TalkBot\Service\PendingStore::class) ? null : build(OCA\TalkBot\Service\PendingStore::class, [
		'appData' => stub(OCP\Files\IAppData::class, ['getFolder' => static fn ($n) => $folder]),
		'timeFactory' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1]),
		'random' => stub(OCP\Security\ISecureRandom::class, ['generate' => static fn ($l, $c = '') => str_repeat('a', $l)]),
	]);
	server([OCP\ICacheFactory::class => $noCache]);
	$async = build(OCA\TalkBot\Service\AsyncService::class, [
		'config' => config(),
		'clientService' => stub(OCP\Http\Client\IClientService::class, ['newClient' => static fn () => $client]),
		'urlGenerator' => stub(OCP\IURLGenerator::class, ['getAbsoluteURL' => static fn ($u) => 'http://localhost' . $u]),
		'random' => stub(OCP\Security\ISecureRandom::class, ['generate' => static fn ($l, $c = '') => str_repeat('a', $l)]),
		'timeFactory' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1]),
		'jobList' => stub(OCP\BackgroundJob\IJobList::class, ['add' => function ($job, $arg = null) use (&$jobs) { $jobs[] = $arg; }]),
		'logger' => logger(),
		'cacheFactory' => $noCache,
		'pending' => $pending,
	]);
	$async->dispatch('tok', 'alice', 1, 'hi');
	check('without a shared cache the hand-off still goes over HTTP at once', $posted === 1 && count($jobs) === 0, "posted $posted, jobs " . count($jobs));
});

attempt('without a shared cache one message is answered once', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$reply = replyService(['hub' => hubClient(['*']), 'aihub' => $aihub, 'cacheFactory' => cacheFactory(nullCache(), false)]);
	// the HTTP hand-off and the background job both reach here for message 11
	$reply->process('tok', 'alice', 11, 'hello');
	$reply->process('tok', 'alice', 11, 'hello');
	check('without a shared cache one message is answered once', count($aihub->asked) === 1, 'asked ' . count($aihub->asked) . ' times');
});

finish();
