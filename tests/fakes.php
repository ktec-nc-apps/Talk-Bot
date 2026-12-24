<?php
/**
 * Stand-ins for the apps Talk-Bot talks to (AI-Hub, Talk) and a ReplyService put
 * together from them, for the tests here. Nothing leaves the process.
 */
declare(strict_types=1);

namespace OCA\AIHub\Service {
	/** AI-Hub's HubService as Talk-Bot uses it; records what it is asked. */
	class HubService {
		public array $asked = [];
		public array $forgotten = [];
		/** What to answer, one after another: words, a whole result, or a closure making one. */
		public array $replies = [];
		public function status(?string $app = null): array {
			return ['ready' => true, 'reason' => '', 'provider' => 'test', 'mode' => 'api', 'model' => 'm', 'search' => false];
		}
		public function hasScenario(string $app, string $name): bool {
			return true;
		}
		public function registerScenario(string $app, string $name, array $spec): void {
		}
		public function askNow(string $userId, string $app, string $scenario, array $messages, array $options = []): array {
			$this->asked[] = ['user' => $userId, 'messages' => $messages, 'options' => $options];
			$reply = $this->replies === [] ? 'the answer' : array_shift($this->replies);
			$reply = $reply instanceof \Closure ? $reply() : $reply;
			return is_array($reply) ? $reply : ['state' => 'done', 'text' => $reply];
		}
		public function forgetConversation(string $userId, string $app, string $conversationId): void {
			$this->forgotten[] = [$userId, $conversationId];
		}
	}
}

namespace OCA\Talk\Events {
	class RoomDeletedEvent extends \OCP\EventDispatcher\Event {
		public function __construct(private object $room) {
		}
		public function getRoom(): object {
			return $this->room;
		}
	}
}

namespace {
	use OCA\TalkBot\Service\BotApiService;
	use OCA\TalkBot\Service\SessionService;

	/** BotApiService that records instead of posting; $deliver = false makes every post fail. */
	/** @param bool|int $deliver whether Talk takes the messages, or how many of them it takes before it fails */
	function botApi(bool|int $deliver = true): BotApiService {
		return new class($deliver) extends BotApiService {
			public array $sent = [];
			/** @var list<array{0: int, 1: bool, 2: int}> [reply to, silent, thread] of each message */
			public array $placed = [];
			public function __construct(private bool|int $deliver) {
			}
			public function sendMessage(string $token, string $message, int $replyTo = 0, bool $silent = false, int $threadId = 0): bool {
				if (is_int($this->deliver) && count($this->sent) >= $this->deliver) {
					return false;
				}
				$this->sent[] = $message;
				$this->placed[] = [$replyTo, $silent, $threadId];
				return $this->deliver !== false;
			}
			public function addReaction(string $token, int $messageId, string $reaction): bool {
				return true;
			}
			public function removeReaction(string $token, int $messageId, string $reaction): bool {
				return true;
			}
		};
	}

	/** SessionService kept in memory; $pairs is what the listing methods return. */
	function sessions(array $pairs = []): SessionService {
		return new class($pairs) extends SessionService {
			public array $history = [];
			public array $deleted = [];
			public function __construct(private array $pairs) {
			}
			public function getHistory(string $token, string $userId): array {
				return $this->history;
			}
			public function mark(string $token, string $userId): string {
				return 'row';
			}
			public function appendTurn(string $token, string $userId, string $question, string $answer, ?string $mark = null): void {
				$this->history[] = ['role' => 'user', 'text' => $question];
				$this->history[] = ['role' => 'assistant', 'text' => $answer];
			}
			public function countTurns(string $token, string $userId): int {
				return intdiv(count($this->history), 2);
			}
			public function conversationsOfUser(string $userId): array {
				return $this->pairs;
			}
			public function conversationsInRoom(string $token): array {
				return $this->pairs;
			}
			public function conversationsOlderThan(int $before): array {
				return $this->pairs;
			}
			public function deleteForUser(string $userId): void {
				$this->deleted[] = $userId;
			}
			public function deleteForRoom(string $token): void {
				$this->deleted[] = $token;
			}
			public function deleteOlderThan(int $before): int {
				$this->deleted[] = $before;
				return 1;
			}
		};
	}

	/** Talk-Bot's settings with $ints / $strings / $bools in place of the stored values. */
	function config(array $ints = [], array $strings = [], array $bools = []): OCA\TalkBot\Service\ConfigService {
		$app = stub(OCP\IAppConfig::class, [
			'getValueString' => static fn ($a, $k, $d = '', $lazy = false) => $strings[$k] ?? ($k === 'bot_secret' ? str_repeat('s', 64) : $d),
			'getValueInt' => static fn ($a, $k, $d = 0, $lazy = false) => $ints[$k] ?? $d,
			'getValueBool' => static fn ($a, $k, $d = false, $lazy = false) => $bools[$k] ?? $d,
		]);
		return build(OCA\TalkBot\Service\ConfigService::class, ['appConfig' => $app]);
	}

	/**
	 * AI-Hub switched on for the members of one group only: those in $members.
	 * isEnabledForUser behaves as Nextcloud's does: no user, no answer.
	 */
	function appManager(array $members): object {
		return stub(OCP\App\IAppManager::class, [
			'isEnabledForUser' => static function ($app, $user = null) use ($members) {
				// ['*']: switched on for everyone, as most servers have it
				return $members === ['*'] || ($user !== null && in_array($user->getUID(), $members, true));
			},
			'isEnabledForAnyone' => static fn ($app) => true,
			'isInstalled' => static fn ($app) => true,
			'getAppVersion' => static fn ($app, $useCache = true) => '0',
		]);
	}

	function userManager(): object {
		return stub(OCP\IUserManager::class, ['get' => static fn ($uid) => user($uid)]);
	}

	function hubClient(array $members, ?OCA\TalkBot\Service\ConfigService $config = null): OCA\TalkBot\Service\HubClient {
		return build(OCA\TalkBot\Service\HubClient::class, [
			'config' => $config ?? config(),
			'apps' => appManager($members),
			'users' => userManager(),
		]);
	}

	function l10nFactory(): object {
		$l = stub(OCP\IL10N::class, [
			't' => static fn ($text, $p = []) => vsprintf($text, (array)$p),
			'n' => static fn ($s, $pl, $c, $p = []) => str_replace('%n', (string)$c, $pl),
		]);
		return stub(OCP\L10N\IFactory::class, [
			'get' => static fn ($app, $lang = null, $locale = null) => $l,
			'getUserLanguage' => static fn ($user = null) => 'en',
		]);
	}

	/**
	 * A database holding talkbot_once, enforcing its unique index as a real one
	 * does: a second insert of the same key throws a unique-constraint error.
	 */
	function onceDb(array &$rows): object {
		$make = function () use (&$rows): object {
			$st = ['op' => '', 'values' => []];
			$self = null;
			$chain = function (string $op = '') use (&$self, &$st) {
				return function (...$a) use (&$self, &$st, $op) {
					if ($op !== '') {
						$st['op'] = $op;
					}
					return $self;
				};
			};
			$self = stub(OCP\DB\QueryBuilder\IQueryBuilder::class, [
				'insert' => $chain('insert'), 'delete' => $chain('delete'), 'where' => $chain(),
				'values' => function (array $v) use (&$self, &$st) { $st['values'] = $v; return $self; },
				'expr' => static fn () => stub(OCP\DB\QueryBuilder\IExpressionBuilder::class, ['lt' => static fn (...$a) => '1=1']),
				'createNamedParameter' => static fn ($v, $t = null, $p = null) => $v,
				'executeStatement' => function ($c = null) use (&$rows, &$st) {
					if ($st['op'] === 'delete') {
						$n = count($rows);
						$rows = [];
						return $n;
					}
					$key = $st['values']['once_key'];
					if (isset($rows[$key])) {
						throw new class('Duplicate entry') extends OCP\DB\Exception {
							public function getReason(): ?int {
								return OCP\DB\Exception::REASON_UNIQUE_CONSTRAINT_VIOLATION;
							}
						};
					}
					$rows[$key] = $st['values']['created_at'];
					return 1;
				},
			]);
			return $self;
		};
		return stub(OCP\IDBConnection::class, ['getQueryBuilder' => $make]);
	}

	/** OnceGuard over $factory, with the table kept in $rows. */
	function onceGuard(object $factory, array &$rows): ?object {
		if (!class_exists(OCA\TalkBot\Service\OnceGuard::class)) {
			return null; // the code before the change has none
		}
		return build(OCA\TalkBot\Service\OnceGuard::class, [
			'cacheFactory' => $factory,
			'db' => onceDb($rows),
			'timeFactory' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1_800_000_000]),
			'logger' => logger(),
		]);
	}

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
					if ($state['op'] === 'delete') {
						$row = [];
					}
					return 1;
				},
			]);
			return $self;
		};
		return stub(OCP\IDBConnection::class, ['getQueryBuilder' => $make]);
	}

	/** The real SessionService over that row; $cache null: a server without a shared cache. */
	function sessionService(array &$row, ?object $cache): OCA\TalkBot\Service\SessionService {
		$factory = $cache === null ? cacheFactory(nullCache(), false) : cacheFactory($cache);
		server([OCP\ICacheFactory::class => $factory]);
		return build(OCA\TalkBot\Service\SessionService::class, [
			'db' => db($row),
			'timeFactory' => stub(OCP\AppFramework\Utility\ITimeFactory::class, ['getTime' => static fn () => 1]),
			'config' => config(),
			'cacheFactory' => $factory,
		]);
	}

	/** A ReplyService made of the stand-ins above; also makes \OCP\Server::get() answer for the code before a change. */
	function replyService(array $parts): OCA\TalkBot\Service\ReplyService {
		$parts['onceRows'] ??= [];
		$config = $parts['config'] ?? config();
		$hub = $parts['hub'] ?? hubClient(['alice'], $config);
		$sessions = $parts['sessions'] ?? sessions();
		$commands = build(OCA\TalkBot\Service\CommandService::class, [
			'sessions' => $sessions, 'config' => $config, 'hub' => $hub,
			'appManager' => appManager([]), 'random' => stub(OCP\Security\ISecureRandom::class),
		]);
		$store = [];
		$factory = $parts['cacheFactory'] ?? cacheFactory(memcache($store));
		server([
			OCP\ICacheFactory::class => $factory,
			OCA\AIHub\Service\HubService::class => $parts['aihub'] ?? new OCA\AIHub\Service\HubService(),
		]);
		return build(OCA\TalkBot\Service\ReplyService::class, [
			'config' => $config,
			'sessions' => $sessions,
			'commands' => $commands,
			'botApi' => $parts['botApi'] ?? botApi(),
			'hub' => $hub,
			'l10nFactory' => l10nFactory(),
			'userManager' => userManager(),
			'logger' => logger(),
			'cacheFactory' => $factory,
			'once' => onceGuard($factory, $parts['onceRows']),
			'talk' => new class($parts['thread'] ?? 0) extends OCA\TalkBot\Service\TalkService {
				public function __construct(private int $thread) {
				}
				public function threadOf(string $token, int $messageId): int {
					return $this->thread;
				}
			},
		]);
	}
}
