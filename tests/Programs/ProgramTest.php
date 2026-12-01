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

namespace OZONE\Tests\Programs;

use OZONE\Core\App\Settings;
use OZONE\Core\Cli\Process;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Programs\Enums\ProgramMode;
use OZONE\Core\Programs\Program;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A program PHP hands a request to, spawned and long-lived: one exchange in both, a real process on
 * the other side of it.
 *
 * @internal
 */
#[CoversClass(Program::class)]
final class ProgramTest extends TestCase
{
	private const string SCRIPT = 'tests/Support/answer_program.php';

	private string $dir = '';

	private ?Process $service = null;

	#[Override]
	protected function setUp(): void
	{
		parent::setUp();

		$this->dir = \sys_get_temp_dir() . '/oz-programs-' . \bin2hex(\random_bytes(4));

		\mkdir($this->dir);
	}

	#[Override]
	protected function tearDown(): void
	{
		$this->service?->stop(1);
		$this->service = null;

		\exec('rm -rf ' . \escapeshellarg($this->dir));

		parent::tearDown();
	}

	public function testASpawnedProgramAnswersItsRequestAsObjects(): void
	{
		$answer = $this->program(ProgramMode::SPAWN)->call('{"do":"echo","n":1}');

		self::assertEquals((object) ['do' => 'echo', 'n' => 1], $answer->answer->echoed);
		// An empty object stays one: handed on as JSON, it must not come back a list.
		self::assertSame('{}', \json_encode($answer->answer->empty));
		self::assertSame([], $answer->said);
	}

	public function testASpawnedProgramThatFailsIsAFailureWithWhatItSaid(): void
	{
		$caught = $this->failureOf(fn () => $this->program(ProgramMode::SPAWN)->call('{"do":"fail"}'));

		self::assertStringContainsString('ended with 3', $caught->getMessage());
		self::assertStringContainsString('refused on purpose', (string) ($caught->getData()['said'] ?? ''));
	}

	public function testASpawnedProgramPastItsDeadlineFails(): void
	{
		$caught = $this->failureOf(
			fn () => $this->program(ProgramMode::SPAWN, 0.5)->call('{"do":"sleep","seconds":3}')
		);

		self::assertStringContainsString('did not answer within 0.5 seconds', $caught->getMessage());
	}

	public function testAnAnswerThatIsNoJsonObjectIsRefused(): void
	{
		$caught = $this->failureOf(fn () => $this->program(ProgramMode::SPAWN)->call('{"do":"garbage"}'));

		self::assertStringContainsString('answered no JSON object', $caught->getMessage());
	}

	public function testALongLivedProgramAnswersEveryConnectionFromOneProcess(): void
	{
		$program = $this->program(ProgramMode::SERVICE);

		$this->startService($program);

		$first  = $program->call('{"do":"echo","n":1}');
		$second = $program->call('{"do":"echo","n":2}');

		self::assertSame(2, $second->answer->echoed->n);
		self::assertSame('{}', \json_encode($first->answer->empty));
		// One process served both: what makes it long-lived.
		self::assertSame($first->answer->pid, $second->answer->pid);
		self::assertSame($this->service?->getPid(), $first->answer->pid);
	}

	public function testALongLivedProgramThatAnswersNothingIsAFailure(): void
	{
		$program = $this->program(ProgramMode::SERVICE);

		$this->startService($program);

		$caught = $this->failureOf(static fn () => $program->call('{"do":"fail"}'));

		self::assertStringContainsString('closed the connection without an answer', $caught->getMessage());

		// And it is still there for the next call.
		self::assertSame(1, $program->call('{"n":1}')->answer->echoed->n);
	}

	public function testALongLivedProgramPastItsDeadlineFails(): void
	{
		$program = $this->program(ProgramMode::SERVICE, 0.5);

		$this->startService($program);

		$started = \microtime(true);
		$caught  = $this->failureOf(static fn () => $program->call('{"do":"sleep","seconds":3}'));

		self::assertStringContainsString('did not answer within 0.5 seconds', $caught->getMessage());
		self::assertLessThan(2.0, \microtime(true) - $started);
	}

	public function testALongLivedProgramThatIsNotRunningFails(): void
	{
		$caught = $this->failureOf(fn () => $this->program(ProgramMode::SERVICE)->call('{}'));

		self::assertStringContainsString('nothing answers on', $caught->getMessage());
		self::assertStringContainsString('is its service running?', $caught->getMessage());
	}

	public function testASocketPathLongerThanASocketsIsRefused(): void
	{
		$program = new Program('answer', [\PHP_BINARY], ProgramMode::SERVICE, 1, '/' . \str_repeat('d', 100));

		$caught = $this->failureOf(static fn () => $program->socketPath());

		self::assertStringContainsString('a socket path holds 107 at most', $caught->getMessage());
	}

	public function testProgramsAreReadFromTheirSettings(): void
	{
		$answer = Program::get('answer');

		self::assertSame(ProgramMode::SPAWN, $answer->mode);
		self::assertSame(5.0, $answer->timeout);
		self::assertSame(\PHP_BINARY, $answer->command[0]);
		self::assertStringEndsWith(self::SCRIPT, $answer->command[1]);
		self::assertSame(1, $answer->call('{"n":1}')->answer->echoed->n);

		// What an entry leaves out is the group's.
		$long = Program::fromEntry('long-lived', ['command' => [\PHP_BINARY], 'mode' => 'service']);

		self::assertSame(ProgramMode::SERVICE, $long->mode);
		self::assertSame(60.0, $long->timeout);
		self::assertSame(ProgramMode::SPAWN, Program::fromEntry('short', ['command' => [\PHP_BINARY]])->mode);
		self::assertSame(['answer'], \array_map(static fn (Program $p): string => $p->name, Program::all()));

		self::assertNull(Program::find('undeclared'));
		self::assertStringContainsString(
			'No program "undeclared" is declared',
			$this->failureOf(static fn () => Program::get('undeclared'))->getMessage()
		);
	}

	public function testAnEntryThatIsNoProgramIsAnError(): void
	{
		$entries = [
			'needs a `command`'             => ['no-command', ['mode' => 'spawn']],
			'neither `spawn` nor `service`' => ['odd-mode', ['command' => [\PHP_BINARY], 'mode' => 'forever']],
			'not a number of seconds'       => ['odd-timeout', ['command' => [\PHP_BINARY], 'timeout' => 'soon']],
			'not a non-empty string'        => ['odd-part', ['command' => [\PHP_BINARY, '']]],
			'is not an entry'               => ['odd-entry', 'php'],
			'must be a slug'                => ['Not_A_Slug', ['command' => [\PHP_BINARY]]],
		];

		foreach ($entries as $why => [$name, $entry]) {
			self::assertStringContainsString(
				$why,
				$this->failureOf(static fn () => Program::fromEntry($name, $entry))->getMessage()
			);
		}
	}

	public function testNoRequestCanEditThePrograms(): void
	{
		$caught = null;

		try {
			Settings::set('oz.programs', 'OZ_PROGRAMS', []);
		} catch (Throwable $t) {
			$caught = $t;
		}

		self::assertInstanceOf(RuntimeException::class, $caught);
		self::assertStringContainsString('Runtime settings edit is disabled for "oz.programs"', $caught->getMessage());
	}

	private function program(ProgramMode $mode, float $timeout = 5): Program
	{
		return new Program('answer', [\PHP_BINARY, \dirname(__DIR__, 2) . '/' . self::SCRIPT], $mode, $timeout, $this->dir);
	}

	/**
	 * Starts the program as its supervisor would, and waits for its socket.
	 */
	private function startService(Program $program): void
	{
		$socket        = $program->socketPath();

		@\mkdir(\dirname($socket), 0o755, true);

		$this->service = new Process($program->command, $program->dir, [Program::SOCKET_ENV => $socket]);

		$this->service->start();

		for ($i = 0; $i < 100 && !\file_exists($socket); ++$i) {
			\usleep(20_000);
		}

		self::assertFileExists($socket, $this->service->getErrorOutput());
	}

	/**
	 * @param callable(): mixed $call
	 */
	private function failureOf(callable $call): RuntimeException
	{
		try {
			$call();
		} catch (RuntimeException $e) {
			return $e;
		}

		self::fail('A RuntimeException was expected.');
	}
}
