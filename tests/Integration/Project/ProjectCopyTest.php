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

namespace OZONE\Tests\Integration\Project;

use Override;
use OZONE\Core\FS\Drivers\MinioStorage;
use OZONE\Core\Testing\DbTestConfig;
use OZONE\Core\Testing\OZTestProject;
use OZONE\Core\Utils\Env;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * `oz project export` and `oz project import` in real projects, on every configured engine: the
 * state copied whole, across engines as rows, anonymised, sealed, and from and into a deploy root.
 *
 * @internal
 */
#[CoversNothing]
final class ProjectCopyTest extends TestCase
{
	private const string EMAIL = 'ada@copy.test';

	/** A key of the length a copy's secrets need. */
	private const string KEY = 'a-key-long-enough-to-seal-a-copy-0123456789';

	/** @var list<string> */
	private array $trash = [];

	#[Override]
	protected function tearDown(): void
	{
		foreach ($this->trash as $path) {
			new Process(['rm', '-rf', $path])->run();
		}

		parent::tearDown();
	}

	/**
	 * Into the engine it came from, the copy is the engine's own dump; anonymised, it is written row
	 * by row, the personal columns replaced and the others kept; and a database holding rows is
	 * written over only when asked.
	 */
	#[DataProvider('provideEngineCases')]
	public function testACopyComesBackWholeIntoItsOwnEngine(DbTestConfig $config): void
	{
		[$proj, $config] = $this->project('copy-own-' . $config->rdbms, $config);

		try {
			self::seed($proj);
			$users = self::users($proj);
			$data  = $proj->getPath() . '/data';

			@\mkdir($data, 0o775, true);
			\file_put_contents($data . '/copy-test.txt', 'kept');

			// The engine's own dump alone by default, which an anonymised import cannot rewrite.
			$native   = $this->archive();
			$manifest = self::mustAnswer($proj, ['project', 'export', '--db', '--out=' . $native]);

			self::assertNotNull($manifest['manifest']['db']['native']);
			self::assertFalse($manifest['manifest']['db']['portable'], 'native is the default');

			[$code, $answer] = self::answer($proj, ['project', 'import', '--file=' . $native, '--replace']);

			self::assertNotSame(0, $code);
			self::assertStringContainsString('--format=portable', (string) ($answer['msg'] ?? ''));

			$archive  = $this->archive();
			$manifest = self::mustAnswer(
				$proj,
				['project', 'export', '--db', '--files', '--format=auto', '--out=' . $archive]
			);

			self::assertSame($config->rdbms, $manifest['manifest']['db']['engine']);
			self::assertNotNull($manifest['manifest']['db']['native']);
			self::assertTrue($manifest['manifest']['db']['portable'], 'auto writes both forms');

			$this->emptyDatabase($proj, $config);
			\unlink($data . '/copy-test.txt');

			self::assertSame([], self::users($proj));

			$done = self::mustAnswer($proj, ['project', 'import', '--file=' . $archive, '--anonymise=no']);

			self::assertSame('native', $done['db']);
			self::assertSame($users, self::users($proj));
			self::assertStringEqualsFile($data . '/copy-test.txt', 'kept');

			[$code, $answer] = self::answer($proj, ['project', 'import', '--file=' . $archive, '--db']);

			self::assertNotSame(0, $code);
			self::assertStringContainsString('--replace', (string) ($answer['msg'] ?? ''));

			$done = self::mustAnswer($proj, ['project', 'import', '--file=' . $archive, '--db', '--replace']);

			self::assertSame('portable', $done['db'], 'anonymised is row by row, and a local copy is anonymised');
			self::assertTrue($done['anonymised']);

			$after = self::users($proj);

			self::assertCount(1, $after);
			self::assertSame($users[0]['id'], $after[0]['id']);
			self::assertNotSame(self::EMAIL, $after[0]['email']);
			self::assertStringEndsWith('@example.com', $after[0]['email']);
			self::assertNotSame($users[0]['first_name'], $after[0]['first_name']);
			self::assertNotSame($users[0]['birth_date'], $after[0]['birth_date']);
			self::assertSame(
				self::year($users[0]['birth_date']),
				self::year($after[0]['birth_date']),
				'a birth date is replaced by another day of its year'
			);
			self::assertSame('BJ', $after[0]['cc2']);
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * A copy crosses engines as rows, both ways; the engine's own dump does not, and says so.
	 */
	public function testRowsCrossFromSqliteToMysqlAndBack(): void
	{
		$mysql = DbTestConfig::mysql();

		if (null === $mysql) {
			self::markTestSkipped('No MySQL server configured for the tests.');
		}

		$sqlite          = DbTestConfig::sqlite(\sys_get_temp_dir() . '/oz_copy_cross_' . \getmypid() . '.db');
		[$proj, $config] = $this->project('copy-cross', $sqlite);

		try {
			self::seed($proj);
			$users = self::users($proj);

			$from_sqlite = $this->archive();
			self::mustAnswer($proj, ['project', 'export', '--db', '--format=portable', '--out=' . $from_sqlite]);

			$mysql = $proj->useDatabase($mysql);
			$this->emptyDatabase($proj, $mysql);

			$done = self::mustAnswer($proj, ['project', 'import', '--file=' . $from_sqlite, '--anonymise=no']);

			self::assertSame('portable', $done['db']);
			self::assertSame($users, self::users($proj));

			$from_mysql = $this->archive();
			$native     = $this->archive();
			self::mustAnswer($proj, ['project', 'export', '--db', '--format=portable', '--out=' . $from_mysql]);
			self::mustAnswer($proj, ['project', 'export', '--db', '--format=native', '--out=' . $native]);

			$back = DbTestConfig::sqlite(\sys_get_temp_dir() . '/oz_copy_back_' . \getmypid() . '.db');
			$this->trash[] = $config->host;
			$this->trash[] = $back->host;
			$proj->useDatabase($back);
			$this->emptyDatabase($proj, $back);

			[$code, $answer] = self::answer($proj, ['project', 'import', '--file=' . $native, '--anonymise=no']);

			self::assertNotSame(0, $code);
			self::assertStringContainsString('mysql dump only', (string) ($answer['msg'] ?? ''));
			self::assertStringContainsString('--format=portable', (string) ($answer['msg'] ?? ''));

			self::mustAnswer($proj, ['project', 'import', '--file=' . $from_mysql, '--anonymise=no']);

			self::assertSame($users, self::users($proj));
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * The `.env` travels sealed under the operator's key, read on the standard input; it is opened
	 * with that key only, and its database and object storage settings never replace the target's.
	 */
	public function testTheSecretsAreSealedAndOpenedWithTheKeyOnly(): void
	{
		$sqlite        = DbTestConfig::sqlite(\sys_get_temp_dir() . '/oz_copy_secrets_' . \getmypid() . '.db');
		[$proj]        = $this->project('copy-secrets', $sqlite);
		$this->trash[] = $sqlite->host;

		try {
			$proj->writeEnv(['OZ_COPY_MARK' => 'source', 'OZ_DB_COPY_MARK' => 'source']);

			[$code, $answer] = self::answer($proj, ['project', 'export', '--secrets', '--out=' . $this->archive()]);

			self::assertNotSame(0, $code);
			self::assertStringContainsString('32 characters', (string) ($answer['msg'] ?? ''));

			$archive = $this->archive();
			self::mustAnswer($proj, ['project', 'export', '--db', '--secrets', '--out=' . $archive], self::KEY);

			self::assertStringNotContainsString('OZ_COPY_MARK', (string) \gzdecode((string) \file_get_contents($archive)));

			$proj->writeEnv(['OZ_COPY_MARK' => 'target', 'OZ_DB_COPY_MARK' => 'target']);

			[$code, $answer] = self::answer(
				$proj,
				['project', 'import', '--file=' . $archive, '--secrets'],
				'another-key-long-enough-to-be-tried-0123456789'
			);

			self::assertNotSame(0, $code);
			self::assertStringContainsString('not the one', (string) ($answer['msg'] ?? ''));
			self::assertSame('target', self::env($proj, 'OZ_COPY_MARK'));

			[$code, $answer] = self::answer($proj, ['project', 'import', '--file=' . $archive, '--jobs']);

			self::assertNotSame(0, $code);
			self::assertStringContainsString('does not carry jobs', (string) ($answer['msg'] ?? ''));

			$done = self::mustAnswer($proj, ['project', 'import', '--file=' . $archive, '--secrets'], self::KEY);

			self::assertTrue($done['secrets']);
			self::assertSame('source', self::env($proj, 'OZ_COPY_MARK'));
			self::assertSame('target', self::env($proj, 'OZ_DB_COPY_MARK'), 'the database settings are the target\'s');

			self::mustAnswer(
				$proj,
				['project', 'import', '--file=' . $archive, '--secrets', '--take-connections'],
				self::KEY
			);

			self::assertSame('source', self::env($proj, 'OZ_DB_COPY_MARK'), 'asked, the source\'s are taken');
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * A deploy root's live release is copied from and into through its host, here this machine: the
	 * archive comes back, the root's `.env` is sealed here, and a copy into a root keeps the
	 * personal columns, where one into this machine replaces them.
	 */
	public function testACopyIsTakenFromAndWrittenIntoADeployRoot(): void
	{
		$sqlite        = DbTestConfig::sqlite(\sys_get_temp_dir() . '/oz_copy_root_' . \getmypid() . '.db');
		[$proj]        = $this->project('copy-root', $sqlite);
		$root          = \dirname($proj->getPath()) . '/copy-root-' . \getmypid();
		$this->trash[] = $sqlite->host;
		$this->trash[] = $root;

		try {
			self::seed($proj);
			$users = self::users($proj);

			// The project is the root's live release, and the root keeps the `.env`, as a deploy has it.
			\mkdir($root . '/releases', 0o775, true);
			\symlink($proj->getPath(), $root . '/releases/v1');
			\symlink($root . '/releases/v1', $root . '/current');
			\copy($proj->getPath() . '/.env', $root . '/.env');
			new Env($root . '/.env')->patch(['OZ_COPY_MARK' => 'server']);

			$archive  = $this->archive();
			$manifest = self::mustAnswer(
				$proj,
				['project', 'export', '--root=' . $root, '--db', '--secrets', '--format=auto', '--out=' . $archive],
				self::KEY
			);

			self::assertSame(['db', 'secrets'], $manifest['manifest']['parts']);

			$done = self::mustAnswer(
				$proj,
				['project', 'import', '--file=' . $archive, '--db', '--secrets', '--replace'],
				self::KEY
			);

			self::assertTrue($done['anonymised'], 'a copy into this machine is anonymised');
			self::assertSame('server', self::env($proj, 'OZ_COPY_MARK'));
			self::assertNotSame(self::EMAIL, self::users($proj)[0]['email']);

			new Env($root . '/.env')->patch(['OZ_COPY_MARK' => 'replaced']);

			$done = self::mustAnswer(
				$proj,
				['project', 'import', '--root=' . $root, '--file=' . $archive, '--db', '--secrets', '--replace'],
				self::KEY
			);

			self::assertFalse($done['anonymised'], 'a copy into a deploy root keeps the personal columns');
			self::assertSame($users, self::users($proj));
			self::assertSame('server', new Env($root . '/.env')->get('OZ_COPY_MARK'));
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * A file a storage keeps on S3 (MinIO here) is carried by the copy, read through its storage,
	 * and written back through it: its object, removed after the export, is there again after the
	 * import.
	 */
	public function testAFileKeptOnS3IsCopiedThroughItsStorage(): void
	{
		$endpoint = (string) \getenv('OZ_MINIO_ENDPOINT');

		if ('' === $endpoint) {
			if (\getenv('OZ_TEST_MINIO_REQUIRED')) {
				self::fail('No S3 service: OZ_MINIO_ENDPOINT is not set (OZ_TEST_MINIO_REQUIRED is set).');
			}

			self::markTestSkipped('No S3 service: OZ_MINIO_ENDPOINT is not set.');
		}

		$sqlite        = DbTestConfig::sqlite(\sys_get_temp_dir() . '/oz_copy_s3_' . \getmypid() . '.db');
		[$proj]        = $this->project('copy-s3', $sqlite);
		$this->trash[] = $sqlite->host;

		try {
			$proj->writeEnv([
				'OZ_MINIO_ENDPOINT'   => $endpoint,
				'OZ_MINIO_ACCESS_KEY' => (string) \getenv('OZ_MINIO_ACCESS_KEY'),
				'OZ_MINIO_SECRET_KEY' => (string) \getenv('OZ_MINIO_SECRET_KEY'),
				'OZ_MINIO_BUCKET'     => (string) \getenv('OZ_MINIO_BUCKET'),
			]);
			$proj->setSetting('oz.files.storages', 'private', MinioStorage::class);
			$proj->writeFileFromStub('StoredFile', 'stored_file.php', []);

			$id = \trim(self::stored($proj, 'put'));

			self::assertSame('kept on s3', self::stored($proj, 'read', $id));

			$archive  = $this->archive();
			$manifest = self::mustAnswer($proj, ['project', 'export', '--db', '--files', '--format=auto', '--out=' . $archive]);
			$stored   = $manifest['manifest']['files']['stored'];

			self::assertSame([$id], \array_column($stored, 'id'));
			self::assertSame(['private'], \array_column($stored, 'storage'));

			self::stored($proj, 'drop', $id);
			self::assertSame('missing', self::stored($proj, 'read', $id));

			$done = self::mustAnswer($proj, ['project', 'import', '--file=' . $archive, '--files']);

			self::assertGreaterThanOrEqual(1, $done['files']);
			self::assertSame('kept on s3', self::stored($proj, 'read', $id));
		} finally {
			$proj->destroy();
		}
	}

	/**
	 * @return array<string, array{DbTestConfig}>
	 */
	public static function provideEngineCases(): iterable
	{
		return DbTestConfig::allConfigured('copy');
	}

	/**
	 * A project on a database of its own, migrated, with the stubs that write and read its users.
	 *
	 * @return array{0: OZTestProject, 1: DbTestConfig}
	 */
	private function project(string $name, DbTestConfig $config): array
	{
		$proj   = OZTestProject::create($name, shared: true, fresh: true);
		$config = $proj->useDatabase($config);

		if ($config->isSQLite()) {
			$this->trash[] = $config->host;
		}

		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$this->emptyDatabase($proj, $config);

		$proj->writeFileFromStub('SeedUser', 'seed_user.php', ['email' => self::EMAIL]);
		$proj->writeFileFromStub('CopyReadUsers', 'read_users.php', []);

		return [$proj, $config];
	}

	/**
	 * The project's database, migrated and holding no row.
	 */
	private function emptyDatabase(OZTestProject $proj, DbTestConfig $config): void
	{
		if ($config->isSQLite()) {
			foreach (['', '-wal', '-shm', '-journal'] as $suffix) {
				@\unlink($config->host . $suffix);
			}
		} else {
			$proj->cleanDb();
		}

		$proj->oz('migrations', 'run', '--skip-backup')->mustRun();
	}

	private function archive(): string
	{
		$file          = \sys_get_temp_dir() . '/oz_copy_' . \bin2hex(\random_bytes(6)) . '.tar.gz';
		$this->trash[] = $file;

		return $file;
	}

	/**
	 * Runs the stored file stub, and answers what it printed.
	 */
	private static function stored(OZTestProject $proj, string ...$args): string
	{
		$proc = new Process([\PHP_BINARY, 'stored_file.php', ...$args], $proj->getPath());
		$proc->mustRun();

		return $proc->getOutput();
	}

	private static function seed(OZTestProject $proj): void
	{
		new Process([\PHP_BINARY, 'seed_user.php'], $proj->getPath())->mustRun();
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private static function users(OZTestProject $proj): array
	{
		$proc = new Process([\PHP_BINARY, 'read_users.php'], $proj->getPath());
		$proc->mustRun();

		/** @var list<array<string, mixed>> */
		return \json_decode($proc->getOutput(), true, 512, \JSON_THROW_ON_ERROR);
	}

	/**
	 * The year of a date as the ORM gives it: a Unix time, or text starting with the year.
	 */
	private static function year(mixed $date): string
	{
		$date = (string) $date;

		return \ctype_digit($date) ? \gmdate('Y', (int) $date) : \substr($date, 0, 4);
	}

	private static function env(OZTestProject $proj, string $name): mixed
	{
		return new Env($proj->getPath() . '/.env')->get($name);
	}

	/**
	 * Runs an `oz` command in JSON mode, `$stdin` on its standard input.
	 *
	 * @param list<string> $args
	 *
	 * @return array{0: int, 1: array<string, mixed>} the exit code and the answer
	 */
	private static function answer(OZTestProject $proj, array $args, ?string $stdin = null): array
	{
		$proc = $proj->oz(...[...$args, '--json']);

		if (null !== $stdin) {
			$proc->setInput($stdin . "\n");
		}

		$proc->run();

		$output = $proc->getOutput();
		$start  = \strpos($output, '{');
		$answer = false === $start ? null : \json_decode(\substr($output, $start), true);

		return [(int) $proc->getExitCode(), \is_array($answer) ? $answer : ['msg' => $output . $proc->getErrorOutput()]];
	}

	/**
	 * The `data` of a command that must succeed.
	 *
	 * @param list<string> $args
	 *
	 * @return array<string, mixed>
	 */
	private static function mustAnswer(OZTestProject $proj, array $args, ?string $stdin = null): array
	{
		[$code, $answer] = self::answer($proj, $args, $stdin);

		self::assertSame(0, $code, \json_encode($answer, \JSON_UNESCAPED_SLASHES) ?: '');
		self::assertSame(0, $answer['error'] ?? null, (string) ($answer['msg'] ?? ''));

		/** @var array<string, mixed> */
		return $answer['data'] ?? [];
	}
}
