<?php
/**
 * 3. When a user or a room is deleted, or a conversation's history runs out,
 * AI-Hub's memory of it must go as well, not only Talk-Bot's table.
 */
declare(strict_types=1);
require __DIR__ . '/boot.php';
require __DIR__ . '/fakes.php';

function listener(object $sessions, object $aihub): OCA\TalkBot\Listener\CleanupListener {
	$config = config();
	server([OCA\AIHub\Service\HubService::class => $aihub]);
	return build(OCA\TalkBot\Listener\CleanupListener::class, [
		'sessions' => $sessions,
		'config' => $config,
		'hub' => hubClient(['*'], $config),
	]);
}

attempt('a deleted user is forgotten at AI-Hub', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$sessions = sessions([['tok', 'alice']]);
	listener($sessions, $aihub)->handle(new OCP\User\Events\UserDeletedEvent(user('alice')));
	check('a deleted user is forgotten at AI-Hub', ($aihub->forgotten[0][0] ?? '') === 'alice' && $sessions->deleted === ['alice'], json_encode($aihub->forgotten));
});

attempt('a deleted room is forgotten at AI-Hub', function () {
	$aihub = new OCA\AIHub\Service\HubService();
	$sessions = sessions([['tok', 'alice'], ['tok', 'bob']]);
	$room = new class {
		public function getToken(): string {
			return 'tok';
		}
	};
	$l = listener($sessions, $aihub);
	poke($l, 'config', build(OCA\TalkBot\Service\ConfigService::class, ['appConfig' => stub(OCP\IAppConfig::class)]));
	$l->handle(new OCA\Talk\Events\RoomDeletedEvent($room));
	check('a deleted room is forgotten at AI-Hub', count($aihub->forgotten) === 2, json_encode($aihub->forgotten));
});

attempt('expired history is forgotten at AI-Hub', function () {
	$rows = [];
	$aihub = new OCA\AIHub\Service\HubService();
	$sessions = sessions([['tok', 'alice']]);
	$config = config(['history_days' => 1]);
	$appConfig = stub(OCP\IConfig::class, ['getAppKeys' => static fn ($app) => []]);
	server([OCA\AIHub\Service\HubService::class => $aihub, OCP\IConfig::class => $appConfig]);
	$folder = stub(OCP\Files\SimpleFS\ISimpleFolder::class, ['getDirectoryListing' => static fn () => []]);
	$pending = !class_exists(OCA\TalkBot\Service\PendingStore::class) ? null : build(OCA\TalkBot\Service\PendingStore::class, [
		'appData' => stub(OCP\Files\IAppData::class, ['getFolder' => static fn ($n) => $folder]),
		'config' => $appConfig,
	]);
	$job = build(OCA\TalkBot\BackgroundJob\HistoryExpiry::class, [
		'config' => $config, 'sessions' => $sessions, 'pending' => $pending, 'hub' => hubClient(['*'], $config),
		'once' => onceGuard(cacheFactory(nullCache(), false), $rows),
		'time' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1_800_000_000]),
	]);
	(new ReflectionMethod($job, 'run'))->invoke($job, null);
	check('expired history is forgotten at AI-Hub', count($aihub->forgotten) === 1 && count($sessions->deleted) === 1, json_encode($aihub->forgotten));
});

finish();
