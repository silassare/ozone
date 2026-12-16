<?php

/**
 * Copyright (c) 2017-present, Emile Silas Sare
 *
 * This file is part of OZone package.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

declare(strict_types=1);

namespace OZONE\Tests\Integration\REST;

use Override;
use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * A table's grants over HTTP, on a real server and every configured database: boards kept to their
 * owners (an administrator reading them all), the owner forced on create and never written after,
 * cards kept to the boards of their reader through a relation, a card refused on a board its
 * reader may not read, and a collection kept to the reader's rows unless it opts out.
 *
 * @internal
 */
#[CoversNothing]
final class RESTRowRulesTest extends TestCase
{
	private const string PASSWORD = 'Row_Rules_Pass_42';

	/** @var array<string, OZTestProject> */
	private static array $projects = [];

	/** @var array<string, array{0: Process, 1: string, 2: int}> */
	private static array $servers = [];

	/** @var array<string, null|string> */
	private static array $dbFiles = [];

	/** @var array<string, array<string, list<string>>> the session headers, by database and user */
	private static array $sessions = [];

	/** @var array<string, array<string, int|string>> the boards made in the setup, by database and owner */
	private static array $boards = [];

	#[Override]
	public static function tearDownAfterClass(): void
	{
		foreach (self::$servers as [$server]) {
			$server->stop();
		}

		foreach (self::$projects as $proj) {
			$proj->destroy();
		}

		foreach (self::$dbFiles as $file) {
			if (null !== $file && \is_file($file)) {
				\unlink($file);
			}
		}

		self::$servers  = [];
		self::$projects = [];
		self::$dbFiles  = [];
		self::$sessions = [];
		self::$boards   = [];

		parent::tearDownAfterClass();
	}

	#[DataProvider('provideDbConfig')]
	public function testSetup(DbTestConfig $config): void
	{
		$rdbms = $config->rdbms;
		$proj  = OZTestProject::create('rest-row-rules-' . $rdbms, shared: true, fresh: true);
		$ns    = $proj->getNamespace();
		$id    = ['type' => 'bigint', 'auto_increment' => true, 'unsigned' => true];

		self::$projects[$rdbms] = $proj;
		self::$dbFiles[$rdbms]  = $config->isSQLite() ? $config->host : null;

		$proj->useDatabase($config);
		$proj->setSetting('oz.db.schema', 'boards', [
			'plural_name'   => 'boards',
			'singular_name' => 'board',
			'column_prefix' => 'board',
			'columns'       => [
				'id'       => $id,
				'title'    => ['type' => 'string', 'max' => 60],
				'owner_id' => ['type' => 'ref:oz_users.id', 'nullable' => true],
				// Filled by the project's own listener: required, and never asked of a client.
				'stamp'    => ['type' => 'string', 'max' => 20, 'meta' => ['server_filled' => true]],
			],
			'constraints'   => [
				['type' => 'primary_key', 'columns' => ['id']],
				['type' => 'foreign_key', 'reference' => 'oz_users', 'columns' => ['owner_id' => 'id']],
			],
		]);
		$proj->setSetting('oz.db.schema', 'cards', [
			'plural_name'   => 'cards',
			'singular_name' => 'card',
			'column_prefix' => 'card',
			'columns'       => [
				'id'       => $id,
				'label'    => ['type' => 'string', 'max' => 60],
				'board_id' => 'ref:boards.id',
			],
			'constraints' => [
				['type' => 'primary_key', 'columns' => ['id']],
				['type' => 'foreign_key', 'reference' => 'boards', 'columns' => ['board_id' => 'id']],
			],
			'relations' => [
				'board' => ['type' => 'many-to-one', 'target' => 'boards'],
			],
		]);

		foreach (['boards' => 'Boards', 'cards' => 'Cards'] as $table => $sub) {
			$proj->writeFileFromStub('TableRESTService', "app/{$sub}/TableRESTService.php", [
				'namespace' => "{$ns}\\{$sub}",
				'table'     => $table,
			]);
			$proj->setSetting('oz.routes.api', "{$ns}\\{$sub}\\TableRESTService", true);
		}

		$proj->writeFileFromStub('RowRulesCrudHandler', 'app/RowRulesCrudHandler.php', ['namespace' => $ns]);
		$proj->setSetting('oz.gobl.crud', "{$ns}\\RowRulesCrudHandler", true);
		$proj->writeFileFromStub('BoardsCollections', 'app/BoardsCollections.php', ['namespace' => $ns]);
		$proj->setSetting('oz.gobl.collections', "{$ns}\\BoardsCollections", true);

		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$proj->cleanDb();
		$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$proj->oz('migrations', 'run', '--skip-backup')->mustRun();
		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		// The countries a user needs.
		$proj->oz('db', 'seed')->mustRun();

		self::$servers[$rdbms] = $proj->startServer('api');

		foreach (['alice' => null, 'bob' => null, 'admin' => 'admin', 'super' => 'super-admin', 'carol' => 'editor'] as $name => $role) {
			$email = $name . '@example.com';

			$proj->oz(
				'auth-users',
				'add',
				'--civility=Mx',
				'--display_name=' . $name,
				'--first_name=Row',
				'--last_name=Rules',
				'--email=' . $email,
				'--gender=None',
				'--birth_date=1990-05-17',
				'--pass=' . self::PASSWORD,
				'--cc2=BJ',
			)->mustRun();

			if (null !== $role) {
				$proj->oz('auth-users', 'grant', '--user=' . $email, '--role=' . $role)->mustRun();
			}

			self::$sessions[$rdbms][$name] = self::signIn($config, $email);
		}

		foreach (['alice', 'bob'] as $name) {
			[$status, $json] = self::send($config, 'POST', '/boards', ['title' => $name . ' board'], $name);

			self::assertSame(201, $status, \json_encode($json));

			self::$boards[$rdbms][$name] = $json['data']['item']['board_id'];
		}
	}

	/**
	 * The owner is the reader's, whatever the form said.
	 */
	#[DataProvider('provideDbConfig')]
	public function testTheOwnerIsForcedOnCreate(DbTestConfig $config): void
	{
		$alice = self::owner($config, 'alice');
		$bob   = self::owner($config, 'bob');

		self::assertNotSame($alice, $bob);

		[$status, $json] = self::send($config, 'POST', '/boards', ['title' => 'claimed', 'owner_id' => $bob], 'alice');

		self::assertSame(201, $status, \json_encode($json));
		self::assertSame($alice, (string) $json['data']['item']['board_owner_id']);
		self::assertSame('server', $json['data']['item']['board_stamp'] ?? null, \json_encode($json));
	}

	/**
	 * A reader lists their own rows; an administrator, through a grant without rows, every one.
	 */
	#[DataProvider('provideDbConfig')]
	public function testAListIsKeptToTheRowsAGrantOpens(DbTestConfig $config): void
	{
		$titles = static fn (string $as): array => \array_column(self::send($config, 'GET', '/boards', [], $as)[1]['data']['items'] ?? [], 'board_title');

		self::assertNotContains('bob board', $titles('alice'));
		self::assertContains('alice board', $titles('alice'));
		self::assertSame(['bob board'], $titles('bob'));
		self::assertContains('alice board', $titles('admin'));
		self::assertContains('bob board', $titles('admin'));
	}

	/**
	 * A row outside what a grant opens is not found, read, changed or deleted.
	 */
	#[DataProvider('provideDbConfig')]
	public function testARowOutsideIsNotFound(DbTestConfig $config): void
	{
		$alices = self::$boards[$config->rdbms]['alice'];

		self::assertSame(404, self::send($config, 'GET', "/boards/{$alices}", [], 'bob')[0]);
		self::assertSame(404, self::send($config, 'PATCH', "/boards/{$alices}", ['title' => 'taken'], 'bob')[0]);
		self::assertSame(404, self::send($config, 'DELETE', "/boards/{$alices}", [], 'bob')[0]);

		[$status, $json] = self::send($config, 'GET', "/boards/{$alices}", [], 'alice');

		self::assertSame(200, $status, \json_encode($json));
		self::assertSame('alice board', $json['data']['item']['board_title']);
	}

	/**
	 * A denied column is never written, by the owner either; the rest of the row is.
	 */
	#[DataProvider('provideDbConfig')]
	public function testADeniedColumnIsRefused(DbTestConfig $config): void
	{
		$alices = self::$boards[$config->rdbms]['alice'];

		[$status, $json] = self::send($config, 'PATCH', "/boards/{$alices}", ['owner_id' => self::owner($config, 'bob')], 'alice');

		self::assertSame(403, $status, \json_encode($json));
		self::assertSame('OZ_ACCESS_COLUMN_WRITE_DENIED', $json['msg'] ?? null, \json_encode($json));

		[$status, $json] = self::send($config, 'PATCH', "/boards/{$alices}", ['title' => 'alice board'], 'alice');

		self::assertSame(200, $status, \json_encode($json));
	}

	/**
	 * A card names a board its reader may read, and is read through the board it is on.
	 */
	#[DataProvider('provideDbConfig')]
	public function testACardFollowsItsBoardsRules(DbTestConfig $config): void
	{
		$alices = self::$boards[$config->rdbms]['alice'];
		$bobs   = self::$boards[$config->rdbms]['bob'];

		[$status, $json] = self::send($config, 'POST', '/cards', ['label' => 'on mine', 'board_id' => $alices], 'alice');

		self::assertSame(201, $status, \json_encode($json));

		[$status, $json] = self::send($config, 'POST', '/cards', ['label' => 'on his', 'board_id' => $bobs], 'alice');

		self::assertSame(403, $status, \json_encode($json));
		self::assertSame('OZ_ACCESS_REFERENCE_NOT_READABLE', $json['msg'] ?? null, \json_encode($json));

		$labels = static fn (string $as): array => \array_column(self::send($config, 'GET', '/cards', [], $as)[1]['data']['items'] ?? [], 'card_label');

		self::assertContains('on mine', $labels('alice'));
		self::assertNotContains('on his', $labels('alice'));
		self::assertSame([], $labels('bob'));
	}

	/**
	 * A collection answers the rows its table's read rules open, unless it opts out with a reason.
	 */
	#[DataProvider('provideDbConfig')]
	public function testACollectionRunsItsTablesReadRules(DbTestConfig $config): void
	{
		$titles = static fn (string $collection): array => \array_column(
			self::send($config, 'GET', '/boards?collection=' . $collection, [], 'bob')[1]['data']['items'] ?? [],
			'board_title'
		);

		self::assertSame(['bob board'], $titles('everything'));
		self::assertContains('alice board', $titles('listing'));
	}

	/**
	 * The more specific wins, both ways: with `{boards}.*` denied and `{boards}.read` allowed to her
	 * role, a reader reads every board, the rows of her grant overridden, and creates none, though a
	 * grant lets every signed-in reader create.
	 */
	#[DataProvider('provideDbConfig')]
	public function testARightDecidesBeforeTheGrants(DbTestConfig $config): void
	{
		$bobs = self::$boards[$config->rdbms]['bob'];

		// Before: the grants decide, her own rows only and creating allowed.
		self::assertSame(404, self::send($config, 'GET', "/boards/{$bobs}", [], 'carol')[0]);

		[$status, $matrix] = self::send($config, 'GET', '/access-rights/roles', [], 'super');

		self::assertSame(200, $status, \json_encode($matrix));

		$read = null;

		foreach ($matrix['data']['actions'] ?? [] as $action) {
			$name = (string) ($action['action'] ?? '');

			if (\str_starts_with($name, 'board') && \str_ends_with($name, '.read')) {
				$read = $name;
			}
		}

		self::assertNotNull($read, \json_encode($matrix));

		$all = \substr($read, 0, -\strlen('read')) . '*';

		[$status, $json] = self::send($config, 'POST', '/access-rights/roles', [
			'role'          => 'editor',
			'allow_actions' => [$read],
			'deny_actions'  => [$all],
		], 'super');

		self::assertSame(200, $status, \json_encode($json));

		[$status, $json] = self::send($config, 'GET', "/boards/{$bobs}", [], 'carol');

		self::assertSame(200, $status, \json_encode($json));

		[$status, $json] = self::send($config, 'POST', '/boards', ['title' => 'refused'], 'carol');

		self::assertSame(403, $status, \json_encode($json));
	}

	/**
	 * What a reader may do on each table, as the grants and rights decide it, from
	 * `/access-rights/me`: all, some (row-scoped) or no rows per action, and the writable and forced
	 * columns per write.
	 */
	#[DataProvider('provideDbConfig')]
	public function testTheReaderIsToldWhatTheyMayDo(DbTestConfig $config): void
	{
		[$status, $json] = self::send($config, 'GET', '/access-rights/me', [], 'alice');

		self::assertSame(200, $status, \json_encode($json));

		$boards = $json['data']['tables']['boards'] ?? null;
		$cards  = $json['data']['tables']['cards'] ?? null;

		self::assertIsArray($boards, \json_encode($json));
		self::assertIsArray($cards, \json_encode($json));
		self::assertSame('some', $boards['actions']['get_all']);
		self::assertSame('some', $boards['actions']['delete_one']);
		self::assertSame('all', $boards['actions']['create_one']);
		self::assertSame('none', $boards['actions']['update_all']);
		self::assertArrayNotHasKey('get_relation', $boards['actions']);

		// The owner is forced on create, to the reader, and never written on an update.
		self::assertSame(['owner_id' => self::owner($config, 'alice')], \array_map('strval', $boards['writes']['create_one']['forced']));
		self::assertNotContains('owner_id', $boards['writes']['create_one']['writable']);
		self::assertNotContains('stamp', $boards['writes']['create_one']['writable']);
		self::assertContains('title', $boards['writes']['update_one']['writable']);
		self::assertNotContains('owner_id', $boards['writes']['update_one']['writable']);
		self::assertArrayNotHasKey('update_all', $boards['writes']);

		self::assertSame('some', $cards['actions']['get_all']);
		self::assertSame('none', $cards['actions']['delete_one']);

		[, $admin] = self::send($config, 'GET', '/access-rights/me', [], 'admin');

		self::assertSame('all', $admin['data']['tables']['boards']['actions']['get_all'] ?? null, \json_encode($admin));
		self::assertContains('owner_id', $admin['data']['tables']['boards']['writes']['update_one']['writable'] ?? []);
	}

	/**
	 * A write route declares its form for the reader asking: the columns their grant forces or
	 * denies left out.
	 */
	#[DataProvider('provideDbConfig')]
	public function testAWriteRouteDeclaresTheReadersForm(DbTestConfig $config): void
	{
		$alices = self::$boards[$config->rdbms]['alice'];

		foreach ([['POST', '/boards'], ['PATCH', "/boards/{$alices}"]] as [$method, $path]) {
			[$status, $json] = self::send($config, $method, $path, [], 'alice', ['X-OZONE-Form-Discovery: ?1']);

			self::assertSame(200, $status, \json_encode($json));
			self::assertIsArray($json['form'] ?? null, \json_encode($json));

			$form = (string) \json_encode($json['form']);

			self::assertStringContainsString('title', $form);
			self::assertStringNotContainsString('owner_id', $form);

			// The server's to fill on create: never asked of the client there.
			if ('POST' === $method) {
				self::assertStringNotContainsString('stamp', $form);
			}
		}
	}

	/**
	 * An anonymous reader is answered too: no rights, no table their grants open nothing of, and
	 * an answer no cache keeps.
	 */
	#[DataProvider('provideDbConfig')]
	public function testAnAnonymousReaderIsToldWhatTheyMayDo(DbTestConfig $config): void
	{
		[$status, $json, $headers] = self::raw($config, 'GET', '/access-rights/me', null, []);

		self::assertSame(200, $status, \json_encode($json));
		self::assertSame([], $json['data']['list'] ?? null, \json_encode($json));
		// Every grant of the boards and the cards is for a signed-in reader.
		self::assertSame([], $json['data']['tables'] ?? null, \json_encode($json));

		$cache = '';

		foreach ($headers as $header) {
			if (\preg_match('~^Cache-Control:\s*(.+)$~i', $header, $m)) {
				$cache = \trim($m[1]);
			}
		}

		self::assertStringContainsString('no-store', $cache);
		self::assertStringContainsString('private', $cache);
	}

	/**
	 * Nobody signed in, no grant is theirs.
	 */
	#[DataProvider('provideDbConfig')]
	public function testAnAnonymousReaderIsRefused(DbTestConfig $config): void
	{
		[$status] = self::send($config, 'GET', '/boards');

		self::assertContains($status, [401, 403]);
	}

	public static function provideDbConfig(): iterable
	{
		return DbTestConfig::allConfigured('rest-row-rules');
	}

	/**
	 * The owner id of the board a user made in the setup.
	 */
	private static function owner(DbTestConfig $config, string $name): string
	{
		$board = self::$boards[$config->rdbms][$name];

		[$status, $json] = self::send($config, 'GET', "/boards/{$board}", [], $name);

		self::assertSame(200, $status, \json_encode($json));

		return (string) $json['data']['item']['board_owner_id'];
	}

	/**
	 * Signs a user in: the headers of their session.
	 *
	 * @return list<string>
	 */
	private static function signIn(DbTestConfig $config, string $email): array
	{
		[$status, $json, $headers] = self::raw($config, 'POST', '/login', \http_build_query([
			'auth_user_type'             => 'user',
			'auth_user_identifier_type'  => 'email',
			'auth_user_identifier_value' => $email,
			'auth_user_password'         => self::PASSWORD,
		]), ['Content-Type: application/x-www-form-urlencoded']);

		self::assertSame(200, $status, \json_encode($json));

		$cookies = [];

		foreach ($headers as $header) {
			if (\preg_match('~^Set-Cookie:\s*([^=;]+)=([^;]*)~i', $header, $m)) {
				$cookies[\urldecode($m[1])] = \urldecode($m[2]);
			}
		}

		return [
			'Cookie: OZONE_SID=' . ($cookies['OZONE_SID'] ?? ''),
			'X-XSRF-TOKEN: ' . ($cookies['XSRF-TOKEN'] ?? ''),
		];
	}

	/**
	 * A request, as a signed-in user when one is named, its body as JSON.
	 *
	 * @param array<string, mixed> $body
	 * @param list<string>         $extra_headers
	 *
	 * @return array{0: int, 1: array<string, mixed>}
	 */
	private static function send(
		DbTestConfig $config,
		string $method,
		string $path,
		array $body = [],
		?string $as = null,
		array $extra_headers = []
	): array {
		$headers = [...(null === $as ? [] : self::$sessions[$config->rdbms][$as]), ...$extra_headers];

		[$status, $json] = self::raw(
			$config,
			$method,
			$path,
			[] === $body ? null : \json_encode($body, \JSON_THROW_ON_ERROR),
			[...$headers, 'Content-Type: application/json']
		);

		return [$status, $json];
	}

	/**
	 * @param list<string> $headers
	 *
	 * @return array{0: int, 1: array<string, mixed>, 2: list<string>}
	 */
	private static function raw(DbTestConfig $config, string $method, string $path, ?string $content, array $headers): array
	{
		if (!isset(self::$servers[$config->rdbms])) {
			self::fail(\sprintf('Project for %s not initialized. Did testSetup pass?', $config->rdbms));
		}

		[, $host, $port] = self::$servers[$config->rdbms];

		$opts = [
			'method'        => $method,
			'timeout'       => 30,
			'ignore_errors' => true,
			'header'        => "Accept: application/json\r\n"
				. \implode('', \array_map(static fn (string $h): string => $h . "\r\n", $headers)),
		];

		if (null !== $content) {
			$opts['content'] = $content;
		}

		$body   = @\file_get_contents("http://{$host}:{$port}{$path}", false, \stream_context_create(['http' => $opts]));
		$lines  = \http_get_last_response_headers() ?? [];
		$status = isset($lines[0]) && \preg_match('~HTTP/\d+(?:\.\d+)? (\d+)~', $lines[0], $m) ? (int) $m[1] : 0;

		return [$status, (array) \json_decode(false === $body ? '' : $body, true), $lines];
	}
}
