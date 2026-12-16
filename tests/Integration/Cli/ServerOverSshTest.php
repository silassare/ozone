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

namespace OZONE\Tests\Integration\Cli;

use Override;
use OZONE\Core\Cli\Process as OZProcess;
use OZONE\Core\Cli\Copy\ProjectState;
use OZONE\Core\Cli\Server\HostFacts;
use OZONE\Core\Cli\Server\SshHost;
use OZONE\Core\Exceptions\RuntimeException;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

/**
 * `oz server` and `oz deploy` acting on a server over SSH, for real: throwaway containers that run
 * nothing but sshd (no PHP, no OZone), reached from this machine with a throwaway key. What the host
 * answers, the package manager detected, the provision applied and recorded, and the deploy root read
 * and rolled back, are all the container's.
 *
 * Runs on the host, as ServerProvisionTest does: it drives Docker and the system `ssh` client
 * (`make test-provision`). The client's known hosts are kept apart through `OZ_SSH_COMMAND`.
 *
 * @internal
 */
#[CoversNothing]
#[Group('provision')]
final class ServerOverSshTest extends TestCase
{
	private const array PLATFORMS = [
		'debian' => [
			'image'     => 'debian:13-slim',
			'manager'   => 'apt',
			'bootstrap' => 'apt-get update -qq'
				. ' && DEBIAN_FRONTEND=noninteractive apt-get install -y -qq --no-install-recommends'
				. ' openssh-server sudo'
				. ' && mkdir -p /run/sshd'
				. ' && useradd -m -s /bin/sh ops && useradd -m -s /bin/sh asker',
		],
		'alpine' => [
			'image'     => 'alpine:3',
			'manager'   => 'apk',
			'bootstrap' => 'apk add --no-cache openssh sudo && ssh-keygen -A'
				. ' && adduser -D -s /bin/sh ops && adduser -D -s /bin/sh asker',
		],
	];

	/**
	 * The users besides root: one whose sudo asks no password, one whose sudo asks for one. Their
	 * accounts have no password, and are not locked, so sshd lets them in with the key.
	 */
	private const string SUDOERS = 'echo \'ops ALL=(ALL) NOPASSWD: ALL\' > /etc/sudoers.d/ops'
		. ' && echo \'asker ALL=(ALL) ALL\' > /etc/sudoers.d/asker && chmod 440 /etc/sudoers.d/ops /etc/sudoers.d/asker'
		. ' && sed -i -e \'s/^ops:[^:]*:/ops:*:/\' -e \'s/^asker:[^:]*:/asker:*:/\' /etc/shadow';

	private static string $dir = '';

	/** @var array<string, int> the SSH port of each started platform */
	private static array $ports = [];

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		foreach (['docker', 'ssh', 'ssh-keygen'] as $tool) {
			if (!self::available($tool)) {
				if (\getenv('OZ_TEST_PROVISION_REQUIRED')) {
					self::fail($tool . ' is unavailable (OZ_TEST_PROVISION_REQUIRED is set).');
				}

				self::markTestSkipped($tool . ' is unavailable.');
			}
		}

		self::$dir = \sys_get_temp_dir() . '/oz_ssh_' . \bin2hex(\random_bytes(4));

		\mkdir(self::$dir, 0o700, true);

		new Process(['ssh-keygen', '-q', '-t', 'ed25519', '-N', '', '-f', self::$dir . '/id'])->mustRun();

		\putenv('OZ_SSH_COMMAND=' . self::sshCommand());
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		foreach (\array_keys(self::$ports) as $platform) {
			self::docker(['rm', '-f', self::container((string) $platform)]);
		}

		self::$ports = [];

		\putenv('OZ_SSH_COMMAND');
		new Process(['rm', '-rf', self::$dir])->run();

		parent::tearDownAfterClass();
	}

	#[DataProvider('providePlatforms')]
	public function testTheHostAnswersOverSsh(string $platform): void
	{
		$host = $this->host($platform);

		self::assertFalse($host->isLocal());
		self::assertTrue($host->isRoot());
		self::assertTrue($host->hasBinary('sh'));
		self::assertFalse($host->hasBinary('oz-no-such-binary'));

		$output = '';

		self::assertSame(0, $host->run('mkdir -p /srv/probe/releases/r1 /srv/probe/releases/r2 /srv/probe/empty'
			. ' && ln -s /srv/probe/releases/r2 /srv/probe/current && echo made', $output));
		self::assertStringContainsString('made', $output);
		self::assertSame(3, $host->run('exit 3'));

		self::assertTrue($host->exists('/srv/probe/current'));
		self::assertTrue($host->isDir('/srv/probe/current'));
		self::assertTrue($host->isLink('/srv/probe/current'));
		self::assertFalse($host->isLink('/srv/probe/releases'));
		self::assertFalse($host->exists('/srv/probe/nope'));
		self::assertSame('/srv/probe/releases/r2', $host->readLink('/srv/probe/current'));
		self::assertNull($host->readLink('/srv/probe/releases'));
		self::assertSame(['r1', 'r2'], $host->listDirs('/srv/probe/releases'));
		self::assertSame([], $host->listDirs('/srv/probe/empty'));
		self::assertSame([], $host->listDirs('/srv/probe/nope'));

		// Bytes a shell would mangle, through the connection's standard input.
		$content = "line one\n\0binary \xff 'quoted' \$HOME\n";

		self::assertTrue($host->writeFile('/srv/probe/deep/dir/file.bin', $content));
		self::assertSame($content, $host->readFile('/srv/probe/deep/dir/file.bin'));
		self::assertNull($host->readFile('/srv/probe/missing'));

		$local = self::$dir . '/upload.bin';

		\file_put_contents($local, \random_bytes(256 * 1024));

		self::assertTrue($host->upload($local, '/srv/probe/uploads/upload.bin'));
		self::assertSame(\md5_file($local), \md5((string) $host->readFile('/srv/probe/uploads/upload.bin')));
	}

	/**
	 * The machine's id is the server's, read from systemd's file, else from the one D-Bus keeps; an
	 * id that is not one, as an image ships it, is no id.
	 */
	#[DataProvider('providePlatforms')]
	public function testTheMachineIdIsTheServersOwn(string $platform): void
	{
		$host = $this->host($platform);
		$id   = \bin2hex(\random_bytes(16));
		$dbus = \bin2hex(\random_bytes(16));

		self::assertSame(0, self::exec($platform, 'mkdir -p /var/lib/dbus && printf \'%s\\n\' ' . $dbus
			. ' > /var/lib/dbus/machine-id && : > /etc/machine-id')['code']);
		self::assertSame($dbus, HostFacts::of($host)->machine_id, 'an empty systemd file is passed over');

		self::assertSame(0, self::exec($platform, 'printf \'%s\\n\' ' . $id . ' > /etc/machine-id')['code']);
		self::assertSame($id, HostFacts::of($host)->machine_id);

		self::assertSame(0, self::exec($platform, 'rm -f /etc/machine-id /var/lib/dbus/machine-id')['code']);
		self::assertNull(HostFacts::of($host)->machine_id);
	}

	/**
	 * A database is read off its server, never its client: a machine with PostgreSQL's client alone
	 * has no PostgreSQL, and one with its server has it, at the version the server prints.
	 */
	#[DataProvider('providePlatforms')]
	public function testADatabaseIsReadOffItsServerNotItsClient(string $platform): void
	{
		$host    = $this->host($platform);
		$apt     = 'debian' === $platform;
		$install = static fn (string $deb, string $apk): array => self::exec(
			$platform,
			$apt ? 'DEBIAN_FRONTEND=noninteractive apt-get install -y -qq ' . $deb : 'apk add -q ' . $apk
		);

		try {
			if ($apt) {
				self::assertSame(0, self::exec($platform, 'apt-get update -qq')['code']);
			}

			$client = $install('postgresql-client', 'postgresql-client');

			self::assertSame(0, $client['code'], $client['output']);
			self::assertSame(0, self::exec($platform, 'command -v psql')['code']);
			self::assertArrayNotHasKey('postgresql', HostFacts::of($host)->versions, 'the client is no database');

			$server = $install('postgresql', 'postgresql');

			self::assertSame(0, $server['code'], $server['output']);

			$printed = self::exec(
				$platform,
				'postgres --version 2>/dev/null || "$(ls -d /usr/lib/postgresql/*/bin/postgres | sort -V | tail -n 1)" --version'
			)['output'];

			self::assertStringStartsWith('PostgreSQL ', (string) HostFacts::version('postgresql', $printed));
			self::assertSame(HostFacts::version('postgresql', $printed), HostFacts::of($host)->versions['postgresql'] ?? null);
		} finally {
			self::exec(
				$platform,
				$apt
					? 'DEBIAN_FRONTEND=noninteractive apt-get purge -y -qq \'postgresql*\' && apt-get autoremove -y -qq'
					: 'apk del -q postgresql postgresql-client'
			);
		}
	}

	/**
	 * A user whose sudo asks no password acts as root through it, files included; one whose sudo
	 * asks for a password does not, and provisioning as that user is refused, saying why.
	 */
	#[DataProvider('providePlatforms')]
	public function testAUserReachesRootThroughSudoThatAsksNoPassword(string $platform): void
	{
		$ops = $this->host($platform, 'ops');

		self::assertFalse($ops->isRoot());
		self::assertFalse($ops->writeFile('/root/oz-sudo/probe', 'denied'));

		$root = $ops->asRoot();

		self::assertNotNull($root);
		self::assertTrue($root->isRoot());
		self::assertTrue($root->writeFile('/root/oz-sudo/probe', "as 'root' \$HOME\n"));
		self::assertSame("as 'root' \$HOME\n", $root->readFile('/root/oz-sudo/probe'));
		self::assertSame('root', \trim(self::exec($platform, 'stat -c %U /root/oz-sudo/probe')['output']));

		// Root signs in as root: the host is itself.
		$host = $this->host($platform);

		self::assertSame($host, $host->asRoot());

		$asker = $this->host($platform, 'asker');

		self::assertNull($asker->asRoot());

		$refused = $this->oz($platform, ['server', 'provision', '--yes', '--web-server=none', '--db=none'], 'asker');

		// The CLI wraps its words to the terminal: compared on one line.
		self::assertStringContainsString(
			'sign in as root, or as a user whose sudo asks no password',
			(string) \preg_replace('~\s+~', ' ', $refused['output'])
		);
		self::assertNotSame(0, self::exec($platform, 'test -f /etc/ozone/provision.json')['code'], 'nothing was run');
	}

	/**
	 * The PHP a deploy runs `oz` with is the server's, asked of the server: the first executable
	 * file of this version's names on its PATH, the directories in order -- a directory, or a file
	 * that cannot be run, never an answer. Run before the provisioning installs a real PHP, the
	 * server has none, which is an error naming what was looked for.
	 */
	#[DataProvider('providePlatforms')]
	public function testThePhpOfTheServerIsAskedOfTheServer(string $platform): void
	{
		$host = $this->host($platform);

		[$versioned, $short, $plain] = OZProcess::phpNames(\PHP_MAJOR_VERSION . '.' . \PHP_MINOR_VERSION);

		try {
			OZProcess::hostPhpBinary($host);
			self::fail('A PHP was answered on a server that has none.');
		} catch (RuntimeException $e) {
			self::assertStringContainsString(
				\sprintf('%s has none of %s, %s, %s on its PATH', $host->describe(), $versioned, $short, $plain),
				$e->getMessage()
			);
		}

		// Three directories of the server's PATH, each the first entry that reaches its directory: an
		// entry that is a link to an earlier one's (a merged /usr) is the same place.
		$listed = '';

		self::assertSame(0, $host->run(
			'IFS=:; for d in $PATH; do [ -d "$d" ] && printf \'%s\t%s\n\' "$d" "$(readlink -f "$d")"; done; true',
			$listed
		));

		$dirs = [];

		foreach (\explode("\n", \trim($listed)) as $line) {
			[$dir, $real] = \explode("\t", $line) + ['', ''];

			if ('' !== $real && !isset($dirs[$real])) {
				$dirs[$real] = $dir;
			}
		}

		self::assertGreaterThanOrEqual(3, \count($dirs), $listed);

		[$first, $second, $third] = \array_values($dirs);

		$made = [$first . '/' . $plain, $first . '/' . $short, $second . '/' . $plain, $third . '/' . $versioned];

		try {
			self::assertSame(0, $host->run(\sprintf(
				'mkdir %1$s && echo "exit 99" > %2$s && chmod 644 %2$s'
					. ' && echo "exit 99" > %3$s && chmod 755 %3$s && echo "exit 99" > %4$s && chmod 755 %4$s',
				...\array_map(\escapeshellarg(...), $made)
			)));

			// The second directory's plain name before the third's versioned one: a name is preferred
			// over another within a directory only. The first's are a directory and a file that
			// cannot be run.
			self::assertSame($second . '/' . $plain, $host->findExecutable([$versioned, $short, $plain]));
			self::assertSame($second . '/' . $plain, OZProcess::hostPhpBinary($host));
			self::assertSame($third . '/' . $versioned, $host->findExecutable([$versioned]));
			self::assertNull($host->findExecutable([$short]));
			self::assertTrue($host->hasBinary($plain));
			self::assertFalse($host->hasBinary($short));

			self::assertTrue($host->isExecutableFile($third . '/' . $versioned));
			self::assertFalse($host->isExecutableFile($first . '/' . $plain));
			self::assertFalse($host->isExecutableFile($first . '/' . $short));

			// Given (`--php`): used as it is, when it is an executable file there.
			self::assertSame($third . '/' . $versioned, OZProcess::hostPhpBinary($host, $third . '/' . $versioned));

			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessageIsOrContains(\sprintf(
				'--php is "%s", which is not the absolute path of an executable file on %s.',
				$first . '/' . $short,
				$host->describe()
			));

			OZProcess::hostPhpBinary($host, $first . '/' . $short);
		} finally {
			// The provisioning that follows installs a real PHP: nothing of this may stand in its way.
			$host->run('rm -rf ' . \implode(' ', \array_map(\escapeshellarg(...), $made)));
		}
	}

	/**
	 * A port only the server's own loopback reaches, here its sshd, answers on this machine through
	 * the tunnel, and stops answering once it is closed. Alpine's sshd refuses every forward
	 * (`AllowTcpForwarding no`): a connection there reads nothing, and the tunnel says why.
	 */
	#[DataProvider('providePlatforms')]
	public function testATunnelReachesWhatListensOnTheServersOwnLoopback(string $platform): void
	{
		$tunnel = $this->host($platform)->tunnel(22);

		try {
			self::assertTrue($tunnel->isOpen());

			$socket = \fsockopen('127.0.0.1', $tunnel->port, $errno, $error, 5.0);

			self::assertNotFalse($socket, $error);

			\stream_set_timeout($socket, 5);

			$banner = (string) \fgets($socket);

			\fclose($socket);

			if ('alpine' === $platform) {
				self::assertSame('', $banner);
				self::assertStringContainsString('administratively prohibited', (string) $tunnel->refusal());
			} else {
				self::assertStringStartsWith('SSH-2.0-', $banner);
				self::assertNull($tunnel->refusal());
			}
		} finally {
			$tunnel->close();
		}

		self::assertFalse($tunnel->isOpen());
		self::assertFalse(@\fsockopen('127.0.0.1', $tunnel->port, $errno, $error, 1.0));
	}

	#[DataProvider('providePlatforms')]
	public function testThePackageManagerOfTheServerIsDetected(string $platform): void
	{
		$result = $this->oz($platform, ['server', 'provision', '--dry-run']);

		self::assertSame(0, $result['code'], $result['output']);
		self::assertStringContainsString('Host: ' . $this->host($platform)->describe(), $result['output']);
		// Alpine answers apk although this machine may well have apt: the server was asked.
		self::assertStringContainsString('Package manager: ' . self::PLATFORMS[$platform]['manager'], $result['output']);
		self::assertNotSame(0, self::exec($platform, 'test -f /etc/ozone/provision.json')['code'], 'a dry run writes nothing');
	}

	#[DataProvider('providePlatforms')]
	public function testTheServerIsProvisionedOverSsh(string $platform): void
	{
		// As a user whose sudo asks no password: every step runs as root through it.
		$args   = ['server', 'provision', '--yes', '--web-server=nginx', '--db=none', '--ssh-port=22'];
		$result = $this->oz($platform, $args, 'ops');

		self::assertSame(0, $result['code'], $result['output']);

		// On the server, not here: the packages, the firewall and the manifest.
		self::assertSame(0, self::exec($platform, 'command -v nginx')['code'], 'nginx was not installed');
		self::assertStringContainsString('22/tcp', self::exec($platform, 'ufw status')['output']);

		$manifest = \json_decode(self::exec($platform, 'cat /etc/ozone/provision.json')['output'], true);

		self::assertIsArray($manifest, 'the manifest is written on the server');
		self::assertArrayHasKey('web:nginx', $manifest['steps']);

		// The firewall kept SSH open: the server is still reachable, and reports what was done.
		$status = $this->oz($platform, ['server', 'status', '--json']);
		$json   = \json_decode($status['output'], true);

		self::assertIsArray($json, $status['output']);
		self::assertSame(0, $json['error']);
		self::assertTrue($json['data']['provisioned']);
		self::assertContains('web:nginx', \array_column($json['data']['steps'], 'step'));

		// And what the server is, read there: its system, its size, its PHP; no Node was asked for.
		$facts = $json['data']['facts'];

		self::assertSame(
			HostFacts::system(self::exec($platform, 'cat /etc/os-release')['output']),
			$facts['system']
		);
		self::assertSame(\trim(self::exec($platform, 'php -r \'echo PHP_VERSION;\'')['output']), $facts['php']);
		self::assertGreaterThan(0, $facts['cpus']);
		self::assertGreaterThan(0, $facts['memory']);
		self::assertNull($facts['node']);

		// The web server it installed, at the version nginx itself prints; no database was asked for.
		$printed = self::exec($platform, 'PATH="$PATH:/usr/sbin:/sbin"; nginx -v 2>&1');

		self::assertSame(HostFacts::version('nginx', $printed['output']), $facts['versions']['nginx'] ?? null);
		self::assertStringStartsWith('nginx 1.', $facts['versions']['nginx']);
		self::assertArrayNotHasKey('mysql', $facts['versions']);

		$again = $this->oz($platform, $args, 'ops');

		self::assertSame(0, $again['code'], $again['output']);
		self::assertStringContainsString('0 step(s) applied', $again['output']);
	}

	#[DataProvider('providePlatforms')]
	public function testADeployRootIsReadAndRolledBackOverSsh(string $platform): void
	{
		$host = $this->host($platform);

		$host->run('rm -rf /srv/app && mkdir -p /srv/app/releases/20260101000000 /srv/app/releases/20260102000000'
			. ' && touch /srv/app/.env && ln -s /srv/app/releases/20260102000000 /srv/app/current');

		$releases = \json_decode($this->oz($platform, ['deploy', 'releases', '--root=/srv/app', '--json'])['output'], true);

		self::assertIsArray($releases);
		self::assertTrue($releases['data']['deployed']);
		self::assertSame('20260102000000', $releases['data']['current']);
		self::assertSame(['20260101000000', '20260102000000'], $releases['data']['releases']);

		$rollback = $this->oz($platform, ['deploy', 'rollback', '--root=/srv/app']);

		self::assertSame(0, $rollback['code'], $rollback['output']);
		self::assertSame('/srv/app/releases/20260101000000', $host->readLink('/srv/app/current'));
	}

	/**
	 * An archive of this machine is copied to the server for the run, and the copy goes once the
	 * run is over, whatever the run did: here a file that is no archive, so the release fails at
	 * its extraction, after the copy was made.
	 */
	#[DataProvider('providePlatforms')]
	public function testTheArchiveUploadedForADeployIsRemovedAfterTheRun(string $platform): void
	{
		$host    = $this->host($platform);
		$archive = self::$dir . '/not-an-archive.tar.gz';

		\file_put_contents($archive, 'not gzip');
		$host->run('rm -rf /srv/drop && mkdir -p /srv/drop && touch /srv/drop/.env');

		$run = $this->oz($platform, ['deploy', 'run', '--root=/srv/drop', '--archive=' . $archive, '--php=/bin/true']);

		self::assertNotSame(0, $run['code'], $run['output']);
		self::assertStringContainsString('Deploy step', $run['output']);

		$left = '';

		self::assertSame(0, $host->run('ls -A /srv/drop/uploads', $left));
		self::assertSame('', \trim($left));
	}

	/**
	 * A copy of a deploy root's live release is made there and brought back over SSH, the root's
	 * `.env` read there and sealed here, and nothing of it is left on the server. The server has no
	 * PHP: `--php` names a script standing in for the release's `oz project export`, which writes a
	 * copy with the server's own `tar` where it is told to, so the archive brought back is one the
	 * server made.
	 */
	#[DataProvider('providePlatforms')]
	public function testACopyOfALiveReleaseIsBroughtBackOverSsh(string $platform): void
	{
		$host = $this->host($platform);
		$key  = 'a-key-long-enough-to-seal-a-copy-0123456789';
		$out  = self::$dir . '/copy-' . $platform . '.tar.gz';

		$exporter = '#!/bin/sh' . "\n"
			. 'for a in "$@"; do case "$a" in --out=*) out="${a#--out=}";; esac; done' . "\n"
			. 'd=$(mktemp -d)' . "\n"
			. \sprintf('printf \'{"format":%d,"parts":["db"],"made_on":"server"}\' > "$d/manifest.json"', ProjectState::FORMAT) . "\n"
			. 'tar -czf "$out" -C "$d" manifest.json && rm -rf "$d"' . "\n"
			. 'echo \'{"error":0,"msg":"OK","data":{}}\'' . "\n";

		self::assertSame(0, $host->run('mkdir -p /srv/bin'));
		self::assertTrue($host->writeFile('/srv/bin/oz-export', $exporter));
		self::assertSame(0, $host->run('chmod 755 /srv/bin/oz-export && rm -rf /srv/copy'
			. ' && mkdir -p /srv/copy/releases/r1 && ln -s /srv/copy/releases/r1 /srv/copy/current'
			. ' && printf \'OZ_COPY_MARK=server\\n\' > /srv/copy/.env'));

		@\unlink($out);

		$run = $this->oz(
			$platform,
			['project', 'export', '--root=/srv/copy', '--db', '--secrets', '--php=/srv/bin/oz-export', '--out=' . $out, '--json'],
			'root',
			$key
		);

		self::assertSame(0, $run['code'], $run['output']);
		self::assertFileExists($out);

		$manifest = ProjectState::readManifest($out);

		self::assertSame('server', $manifest['made_on'] ?? null);
		self::assertContains('db', $manifest['parts']);
		self::assertContains('secrets', $manifest['parts']);
		self::assertStringContainsString('OZ_COPY_MARK=server', ProjectState::openSecrets($out, $key));

		// The server's temporary copy is gone.
		$left = '';

		self::assertSame(0, $host->run('find /tmp -name state.tar.gz', $left));
		self::assertSame('', \trim($left));
	}

	/**
	 * @return iterable<string, array{string}>
	 */
	public static function providePlatforms(): iterable
	{
		foreach (\array_keys(self::PLATFORMS) as $platform) {
			yield $platform => [$platform];
		}
	}

	/**
	 * The SSH host of a platform as one of its users, its container started on first use.
	 */
	private function host(string $platform, string $user = 'root'): SshHost
	{
		if (!isset(self::$ports[$platform])) {
			$this->start($platform);
		}

		return SshHost::fromTarget($user . '@127.0.0.1:' . self::$ports[$platform], self::$dir . '/id');
	}

	private function start(string $platform): void
	{
		$config = self::PLATFORMS[$platform];
		$name   = self::container($platform);

		self::docker(['rm', '-f', $name]);

		// NET_ADMIN so ufw can really load its rules. Port 22 published on a free local port.
		$run = self::docker(['run', '-d', '--name', $name, '--cap-add=NET_ADMIN', '-p', '127.0.0.1::22', $config['image'], 'sleep', '3600']);

		if (0 !== $run['code']) {
			self::fail('Unable to start the ' . $platform . ' container: ' . $run['output']);
		}

		$key = \trim((string) \file_get_contents(self::$dir . '/id.pub'));

		// systemd does not run in a container: systemctl is a stub recording its calls, as in
		// ServerProvisionTest.
		$prepare = self::exec($platform, $config['bootstrap']
			. ' && mkdir -p /root/.ssh && chmod 700 /root/.ssh'
			. ' && echo ' . \escapeshellarg($key) . ' > /root/.ssh/authorized_keys && chmod 600 /root/.ssh/authorized_keys'
			. ' && ' . self::SUDOERS
			. ' && for u in ops asker; do mkdir -p /home/$u/.ssh && echo ' . \escapeshellarg($key) . ' > /home/$u/.ssh/authorized_keys'
			. ' && chmod 700 /home/$u/.ssh && chmod 600 /home/$u/.ssh/authorized_keys && chown -R $u:$u /home/$u/.ssh; done'
			. ' && printf \'#!/bin/sh\necho "systemctl $*" >> /var/log/oz-systemctl.log\n\' > /usr/local/bin/systemctl'
			. ' && chmod +x /usr/local/bin/systemctl');

		if (0 !== $prepare['code']) {
			self::fail('Unable to prepare the ' . $platform . ' container: ' . $prepare['output']);
		}

		self::docker(['exec', '-d', $name, '/usr/sbin/sshd', '-D', '-e']);

		$port = self::docker(['port', $name, '22/tcp']);

		$matched = \preg_match('~:(\d+)\s*$~m', \trim(\explode("\n", $port['output'])[0]), $m);

		if (0 !== $port['code'] || 1 !== $matched) {
			self::fail('No published SSH port for ' . $platform . ': ' . $port['output']);
		}

		self::$ports[$platform] = (int) $m[1];

		$host     = $this->host($platform);
		$deadline = \microtime(true) + 60;

		while (0 !== $host->run('true')) {
			if (\microtime(true) > $deadline) {
				self::fail('sshd of ' . $platform . ' did not accept the key within 60 seconds.');
			}

			\usleep(500_000);
		}
	}

	/**
	 * Runs this machine's `oz` against a platform's server, from a directory that is not a project.
	 *
	 * @param list<string> $args
	 *
	 * @return array{code: int, output: string}
	 */
	private function oz(string $platform, array $args, string $user = 'root', ?string $stdin = null): array
	{
		// starts the container on first use
		$target = $this->host($platform, $user)->describe();

		$process = new Process(
			[\PHP_BINARY, \dirname(__DIR__, 3) . '/bin/oz', ...$args, '--host=' . $target, '--identity=' . self::$dir . '/id'],
			self::$dir,
			['OZ_SSH_COMMAND' => self::sshCommand()],
			null === $stdin ? null : $stdin . "\n",
			1800.0
		);

		$process->run();

		return ['code' => (int) $process->getExitCode(), 'output' => $process->getOutput() . $process->getErrorOutput()];
	}

	private static function sshCommand(): string
	{
		return 'ssh -o UserKnownHostsFile=' . self::$dir . '/known_hosts -o LogLevel=ERROR';
	}

	private static function container(string $platform): string
	{
		return 'oz-test-ssh-' . $platform;
	}

	/**
	 * @return array{code: int, output: string}
	 */
	private static function exec(string $platform, string $command): array
	{
		return self::docker(['exec', self::container($platform), 'sh', '-c', $command]);
	}

	/**
	 * @param list<string> $args
	 *
	 * @return array{code: int, output: string}
	 */
	private static function docker(array $args): array
	{
		$process = new Process(['docker', ...$args], null, null, null, 1800.0);

		$process->run();

		return ['code' => (int) $process->getExitCode(), 'output' => $process->getOutput() . $process->getErrorOutput()];
	}

	private static function available(string $tool): bool
	{
		return 0 === new Process(['sh', '-c', 'command -v ' . \escapeshellarg($tool)])->run();
	}
}
