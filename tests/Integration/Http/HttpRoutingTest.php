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

namespace OZONE\Tests\Integration\Http;

use Override;
use OZONE\Core\Services\QRCode;
use OZONE\Core\Services\QRCode\BuiltinQRCodeEncoder;
use OZONE\Core\Testing\OZTestProject;
use OZONE\Tests\Support\ImageBytes;
use PDO;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * Tests HTTP routing: custom routes, form validation, auth guards, and built-in
 * auth endpoints -- all exercised against a real served OZone project.
 *
 * A single shared project is created once (setUpBeforeClass) with:
 *  - A file-based SQLite DB so each server request shares persistent state.
 *  - DB schema installed (migrations run).
 *  - A custom TestRoutesProvider injected into oz.routes.api.
 *  - The PHP built-in server running for the 'api' scope.
 *
 * @internal
 */
#[CoversNothing]
final class HttpRoutingTest extends TestCase
{
	private static ?OZTestProject $proj = null;

	/** @var null|Process Background oz project serve process */
	private static ?Process $server = null;

	private static string $host = '127.0.0.1';
	private static int $port    = 0;

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		$proj = OZTestProject::create('http-routing', fresh: true);

		// File-based SQLite so the schema persists across separate PHP CLI processes.
		$db_path = $proj->getPath() . '/http_routing_test.sqlite';
		$proj->writeEnv([
			'OZ_DB_RDBMS' => 'sqlite',
			'OZ_DB_HOST'  => $db_path,
		]);

		// Inject the custom test route provider.
		$ns = $proj->getNamespace(); // 'HttpRouting'
		$proj->writeFileFromStub('TestRoutesProvider', 'app/TestRoutesProvider.php', [
			'namespace' => $ns,
		]);
		$proj->setSetting('oz.routes.api', "{$ns}\\TestRoutesProvider", true);
		// A chunk size of its own, small enough for a test to send one chunk over it.
		$proj->setSetting('oz.files', 'OZ_UPLOAD_CHUNK_MAX_SIZE', 8);
		// Every uploaded image (`asset`) carries a watermark: a white square, a quarter of its width.
		\file_put_contents($proj->getPath() . '/watermark.png', ImageBytes::filled(10, 10, 255, 255, 255));
		$proj->setSetting('oz.files', 'OZ_IMAGE_WATERMARKS', [
			'stamp' => ['path' => 'watermark.png', 'position' => 'bottom-right', 'opacity' => 1, 'width' => 25, 'margin' => 0],
		]);
		$proj->setSetting('oz.files', 'OZ_IMAGE_WATERMARK_POLICY', [['for_label' => 'asset', 'watermark' => 'stamp']]);

		// Build ORM classes and install the schema.
		$proj->oz('db', 'build', '--build-all', '--class-only')->mustRun();
		$proj->oz('migrations', 'create', '--force', '--label=initial')->mustRun();
		$proj->oz('migrations', 'run', '--skip-backup')->mustRun();

		try {
			[$server, $host, $port] = $proj->startServer('api', self::$host);
		} catch (RuntimeException $e) {
			$proj->destroy();
			self::fail($e->getMessage());
		}

		self::$proj   = $proj;
		self::$server = $server;
		self::$port   = $port;
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		if (null !== self::$server && self::$server->isRunning()) {
			self::$server->stop(3);
		}
		self::$proj?->destroy();
		parent::tearDownAfterClass();
	}

	// -------------------------------------------------------------------------
	// Custom route tests
	// -------------------------------------------------------------------------

	public function testCustomGetRouteReturnsSuccess(): void
	{
		[$status, $body] = $this->request('GET', '/test-ping');
		$data            = \json_decode($body, true);

		self::assertSame(200, $status);
		self::assertIsArray($data);
		self::assertSame(0, $data['error']);
		self::assertTrue($data['data']['pong'] ?? null);
	}

	public function testALanguageInThePathAnswersInItAndKeepsNoSession(): void
	{
		[$status, $body, $headers] = $this->request('GET', '/fr/test-lang');
		$data                      = \json_decode($body, true);

		self::assertSame(200, $status, $body);
		self::assertIsArray($data);

		// The path said which language, and that is what answered.
		self::assertSame('fr', $data['data']['answered_in'] ?? null, $body);

		// Nothing was kept: the session store is untouched, so the session is not kept. It used to
		// hold {"oz":{"polyglot":{"favorite":"fr"}}}, written by the route's own language.
		self::assertSame([], $data['data']['kept'] ?? null, $body);

		// And so no cookie is sent. This is the assertion the project that reported it said nobody
		// would think to write: a page carrying `Set-Cookie` is one no shared cache may store, and
		// a cache that stored it anyway would hand one visitor's session id and CSRF token to every
		// other visitor.
		self::assertSame([], self::cookies($headers), \implode(' | ', $headers));
	}

	public function testFormValidationRejectsEmptyBody(): void
	{
		[$status, $body] = $this->request('POST', '/test-echo');
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(1, $data['error'], 'Missing required field should yield error response.');
	}

	public function testFormValidationAcceptsValidInput(): void
	{
		[$status, $body] = $this->request('POST', '/test-echo', ['message' => 'hello world']);
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(0, $data['error']);
		self::assertSame('hello world', $data['data']['message'] ?? null);
	}

	public function testAuthGuardRejectsUnauthenticated(): void
	{
		[$status, $body] = $this->request('GET', '/test-protected');
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(1, $data['error'], 'Unauthenticated request to guarded route should fail.');
	}

	// -------------------------------------------------------------------------
	// Built-in routing behaviour
	// -------------------------------------------------------------------------

	public function testUnknownRouteReturnsNotFoundError(): void
	{
		[$status, $body] = $this->request('GET', '/this-route-does-not-exist-xyz');
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(1, $data['error']);
	}

	public function testWrongMethodReturnsError(): void
	{
		// /test-echo is POST-only; a GET should return a method-not-allowed error.
		[$status, $body] = $this->request('GET', '/test-echo');
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(1, $data['error']);
	}

	// -------------------------------------------------------------------------
	// Built-in auth endpoints
	// -------------------------------------------------------------------------

	public function testLogoutAlwaysSucceeds(): void
	{
		// POST /logout works even when no session exists.
		[$status, $body] = $this->request('POST', '/logout');
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(0, $data['error']);
	}

	public function testSessionPostNeedsTheCsrfTokenHandedInTheCookie(): void
	{
		// An anonymous request that uses no session gets none: no row, no cookie.
		[, , $headers] = $this->request('GET', '/test-ping');

		self::assertSame([], self::cookies($headers));

		// A request that uses the session starts one: the session cookie comes with the session's
		// CSRF token, in a cookie scripts can read.
		[, , $headers] = $this->request('GET', '/test-session');
		$cookies       = self::cookies($headers);

		self::assertArrayHasKey('OZONE_SID', $cookies);
		self::assertArrayHasKey('XSRF-TOKEN', $cookies);

		$session = 'Cookie: OZONE_SID=' . $cookies['OZONE_SID'];

		// An unsafe request riding the session cookie without the token is rejected.
		[$status, $body] = $this->request('POST', '/logout', [], [$session]);
		$data            = \json_decode($body, true);

		self::assertSame(403, $status, $body);
		self::assertSame(1, $data['error'] ?? null);

		// Sending the token back, as axios or Angular would, passes.
		[$status, $body] = $this->request('POST', '/logout', [], [
			$session,
			'X-XSRF-TOKEN: ' . $cookies['XSRF-TOKEN'],
		]);

		self::assertSame(200, $status, $body);
	}

	public function testLoginWithMissingFieldsFailsValidation(): void
	{
		// POST /login with no body: form validation fails before any DB lookup.
		[$status, $body] = $this->request('POST', '/login');
		$data            = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(1, $data['error']);
	}

	public function testLoginWithWrongCredentialsReturnsError(): void
	{
		// Provide all required form fields but with non-existent user.
		[$status, $body] = $this->request('POST', '/login', [
			'auth_user_type'             => 'user',
			'auth_user_identifier_value' => 'nobody@example.com',
			'auth_user_identifier_type'  => 'email',
			'auth_user_password'         => 'Wrong_Password1!',
		]);
		$data = \json_decode($body, true);

		self::assertIsArray($data);
		self::assertSame(1, $data['error'], 'Login with non-existent user should fail.');
		self::assertSame('OZ_AUTH_INVALID_CREDENTIALS', $data['msg'] ?? null, $body);
	}

	public function testLoginWithRightCredentialsOpensAnAuthenticatedSession(): void
	{
		self::seedCountry('BJ');

		self::proj()->oz(
			'auth-users',
			'add',
			'--civility=Mrs',
			'--display_name=Jane Doe',
			'--first_name=Jane',
			'--last_name=Doe',
			'--email=jane.doe@example.com',
			'--gender=Female',
			'--birth_date=1990-05-17',
			'--pass=Jane_Pass_42',
			'--cc2=BJ',
		)->mustRun();

		[$status, $body, $headers] = $this->request('POST', '/login', [
			'auth_user_type'             => 'user',
			'auth_user_identifier_type'  => 'email',
			'auth_user_identifier_value' => 'jane.doe@example.com',
			'auth_user_password'         => 'Jane_Pass_42',
		]);
		$data = \json_decode($body, true);

		self::assertSame(200, $status, $body);
		self::assertSame(0, $data['error'] ?? null, $body);
		self::assertSame('OZ_USER_SIGN_IN_DONE', $data['msg'] ?? null, $body);

		$cookies = self::cookies($headers);

		self::assertArrayHasKey('OZONE_SID', $cookies);

		// The session opened by the login reaches a route that requires a user.
		[$status, $body] = $this->request('GET', '/test-protected', [], [
			'Cookie: OZONE_SID=' . $cookies['OZONE_SID'],
		]);
		$data = \json_decode($body, true);

		self::assertSame(200, $status, $body);
		self::assertSame('ok', $data['data']['secret'] ?? null, $body);
	}

	/**
	 * `POST /upload` saves the files it was given and answers them.
	 *
	 * The service reads the validated files of the form, which are objects holding the id: a query and
	 * the state store want that value, and passing the objects made every upload answer a 500.
	 */
	public function testUploadSavesTheFilesAndAnswersThem(): void
	{
		self::seedCountry('BJ');

		self::proj()->oz(
			'auth-users',
			'add',
			'--civility=Mr',
			'--display_name=Up Loader',
			'--first_name=Up',
			'--last_name=Loader',
			'--email=up.loader@example.com',
			'--gender=Male',
			'--birth_date=1990-05-17',
			'--pass=Up_Pass_42',
			'--cc2=BJ',
		)->mustRun();

		[, , $headers] = $this->request('POST', '/login', [
			'auth_user_type'             => 'user',
			'auth_user_identifier_type'  => 'email',
			'auth_user_identifier_value' => 'up.loader@example.com',
			'auth_user_password'         => 'Up_Pass_42',
		]);

		$cookies = self::cookies($headers);
		$session = [
			'Cookie: OZONE_SID=' . $cookies['OZONE_SID'],
			'X-XSRF-TOKEN: ' . ($cookies['XSRF-TOKEN'] ?? ''),
		];

		// `files[]` is how PHP reads several files of one field.
		[$status, $body] = $this->multipart('/upload/', [
			['name' => 'files[]', 'filename' => 'one.txt', 'type' => 'text/plain', 'content' => 'first'],
			['name' => 'files[]', 'filename' => 'two.txt', 'type' => 'text/plain', 'content' => 'second'],
		], $session);

		$data = \json_decode($body, true);

		self::assertSame(200, $status, $body);
		self::assertSame(0, $data['error'] ?? null, $body);
		self::assertNotEmpty($data['data']['ref'] ?? null, $body);
		self::assertCount(2, $data['data']['files'] ?? [], $body);
	}

	/**
	 * An uploaded photo, served by its plain URL: without its location and camera, with the watermark
	 * the project forces; its untouched original only to its uploader.
	 */
	public function testAnUploadedPhotoIsServedWithoutItsMetadataAndItsOriginalOnlyToItsUploader(): void
	{
		self::seedCountry('TG');
		self::proj()->oz(
			'auth-users',
			'add',
			'--civility=Mr',
			'--display_name=Photo Grapher',
			'--first_name=Photo',
			'--last_name=Grapher',
			'--email=photo.grapher@example.com',
			'--gender=Male',
			'--birth_date=1990-05-17',
			'--pass=Photo_Pass_42',
			'--cc2=TG',
		)->mustRun();

		[, , $headers] = $this->request('POST', '/login', [
			'auth_user_type'             => 'user',
			'auth_user_identifier_type'  => 'email',
			'auth_user_identifier_value' => 'photo.grapher@example.com',
			'auth_user_password'         => 'Photo_Pass_42',
		]);

		$cookies = self::cookies($headers);
		$session = [
			'Cookie: OZONE_SID=' . $cookies['OZONE_SID'],
			'X-XSRF-TOKEN: ' . ($cookies['XSRF-TOKEN'] ?? ''),
		];
		$photo   = ImageBytes::withExif(ImageBytes::jpeg(200, 100), 1);

		[$status, $body] = $this->multipart('/upload/', [
			['name' => 'files[]', 'filename' => 'photo.jpg', 'type' => 'image/jpeg', 'content' => $photo],
		], $session);

		self::assertSame(200, $status, $body);

		$file = \json_decode($body, true)['data']['files'][0] ?? [];
		$base = \sprintf('/files/ozone-%s-%s', $file['file_id'] ?? '', $file['file_key'] ?? '');

		// Recorded as the one who uploaded it.
		self::assertNotNull($file['file_uploader_id'] ?? null, $body);

		// The image as it was taken: with what the camera wrote, the location among it.
		self::assertStringContainsString('OZoneCamera', $photo);

		[$status, $plain, $headers] = $this->request('GET', $base . '.jpg');

		self::assertSame(200, $status, $plain);
		self::assertNotEmpty(\preg_grep('~^content-type: image/jpeg$~i', $headers), \implode("\n", $headers));
		self::assertStringNotContainsString('OZoneCamera', $plain);
		self::assertStringNotContainsString("Exif\0\0", $plain);
		self::assertSame([200, 100], ImageBytes::size($plain));
		// The watermark, in the bottom right corner.
		self::assertGreaterThan(200, ImageBytes::rgbAt($plain, 190, 90)[0]);

		// Its original: refused to anyone, served whole to its uploader.
		[$status] = $this->request('GET', $base . '-original.jpg');

		self::assertSame(403, $status);

		[$status, $original] = $this->request('GET', $base . '-original.jpg', [], $session);

		self::assertSame(200, $status);
		self::assertSame($photo, $original);
	}

	/**
	 * The biggest chunk a chunked upload accepts is what the project's settings say.
	 */
	public function testTheChunkSizeComesFromTheSettings(): void
	{
		[$status, $body, $headers] = $this->request('POST', '/upload/chunk/start', [
			'name' => 'chunked.txt',
			'size' => 10,
			'type' => 'text/plain',
		]);
		$data = \json_decode($body, true);

		self::assertSame(200, $status, $body);

		$ref     = $data['data']['ref'] ?? '';
		$cookies = self::cookies($headers);

		self::assertNotEmpty($ref, $body);

		// The upload lives in the session that opened it, and an unsafe request riding that cookie
		// carries its CSRF token.
		$session = [
			'Cookie: OZONE_SID=' . ($cookies['OZONE_SID'] ?? ''),
			'X-XSRF-TOKEN: ' . ($cookies['XSRF-TOKEN'] ?? ''),
		];

		// Ten bytes, where the project allows eight: the form of `chunk/add` refuses it.
		[$status, $body] = $this->multipart(
			'/upload/chunk/add',
			[['name' => 'chunk', 'filename' => 'c0', 'type' => 'text/plain', 'content' => '0123456789']],
			$session,
			['ref' => $ref, 'chunk_index' => '0']
		);

		self::assertSame(1, \json_decode($body, true)['error'] ?? null, $body);

		// Eight bytes pass, and the upload goes on.
		[$status, $body] = $this->multipart(
			'/upload/chunk/add',
			[['name' => 'chunk', 'filename' => 'c0', 'type' => 'text/plain', 'content' => '01234567']],
			$session,
			['ref' => $ref, 'chunk_index' => '0']
		);

		self::assertSame(200, $status, $body);
		self::assertSame(0, \json_decode($body, true)['error'] ?? null, $body);
	}

	/**
	 * A ref `chunk/add` has no chunks for says which of four things happened: all four answered
	 * `Invalid ref.`, and only `OZ_UPLOAD_REF_LOST` is the server's fault.
	 */
	public function testAnUnusableRefSaysWhichCaseItIs(): void
	{
		$chunk = [['name' => 'chunk', 'filename' => 'c0', 'type' => 'text/plain', 'content' => '0123']];

		// A session with no upload of its own: nothing was ever here to lose.
		[$status, $body, $headers] = $this->request('POST', '/upload/chunk/start', [
			'name' => 'chunked.txt',
			'size' => 4,
			'type' => 'text/plain',
		]);

		self::assertSame(200, $status, $body);

		$issued  = \json_decode($body, true)['data']['ref'] ?? '';
		$cookies = self::cookies($headers);
		$session = [
			'Cookie: OZONE_SID=' . ($cookies['OZONE_SID'] ?? ''),
			'X-XSRF-TOKEN: ' . ($cookies['XSRF-TOKEN'] ?? ''),
		];

		self::assertNotEmpty($issued, $body);

		// Not the shape a ref is drawn in: this server never issued it.
		[, $body] = $this->multipart('/upload/chunk/add', $chunk, $session, [
			'ref'         => 'not-a-ref',
			'chunk_index' => '0',
		]);

		self::assertSame('OZ_UPLOAD_REF_UNKNOWN', \json_decode($body, true)['msg'] ?? null, $body);

		// A ref of the right shape, in a session that holds one: issued here, and gone.
		[, $body] = $this->multipart('/upload/chunk/add', $chunk, $session, [
			'ref'         => \str_repeat('a', \strlen($issued)),
			'chunk_index' => '0',
		]);

		self::assertSame('OZ_UPLOAD_REF_LOST', \json_decode($body, true)['msg'] ?? null, $body);

		// The same ref carried by a client with no session of this server's: the session is the
		// thing that is wrong, not the ref.
		[, $body] = $this->multipart('/upload/chunk/add', $chunk, [], [
			'ref'         => \str_repeat('a', \strlen($issued)),
			'chunk_index' => '0',
		]);

		self::assertSame('OZ_UPLOAD_REF_SESSION_CHANGED', \json_decode($body, true)['msg'] ?? null, $body);
	}

	/**
	 * A chunk sent under an upload that is over: the ref is still there, holding the ids of the
	 * files it produced rather than chunks. That reads as a client carrying on past the end, not as
	 * a ref the server lost.
	 */
	public function testAChunkSentUnderAFinishedUploadIsRefused(): void
	{
		[$status, $body, $headers] = $this->request('POST', '/upload/chunk/start', [
			'name' => 'done.txt',
			'size' => 4,
			'type' => 'text/plain',
		]);

		self::assertSame(200, $status, $body);

		$ref     = \json_decode($body, true)['data']['ref'] ?? '';
		$cookies = self::cookies($headers);
		$session = [
			'Cookie: OZONE_SID=' . ($cookies['OZONE_SID'] ?? ''),
			'X-XSRF-TOKEN: ' . ($cookies['XSRF-TOKEN'] ?? ''),
		];
		$chunk   = [['name' => 'chunk', 'filename' => 'c0', 'type' => 'text/plain', 'content' => '0123']];

		self::assertNotEmpty($ref, $body);

		// The whole file in one chunk: the upload is over and the ref holds the file it produced.
		[$status, $body] = $this->multipart('/upload/chunk/add', $chunk, $session, [
			'ref'         => $ref,
			'chunk_index' => '0',
		]);

		self::assertSame(200, $status, $body);
		self::assertSame(0, \json_decode($body, true)['error'] ?? null, $body);

		[$status, $body] = $this->multipart('/upload/chunk/add', $chunk, $session, [
			'ref'         => $ref,
			'chunk_index' => '1',
		]);

		self::assertSame(400, $status, $body);
		self::assertSame('OZ_UPLOAD_REF_DONE', \json_decode($body, true)['msg'] ?? null, $body);
	}

	/**
	 * The ref in the path of `DELETE /upload/chunk/<ref>` reaches a dot path too: a value php-utils
	 * will not read as one is refused, not answered with a 500.
	 */
	public function testDeletingAnUploadWithAnUnreadableRefIsRefused(): void
	{
		[$status, $body] = $this->request('DELETE', '/upload/chunk/not-a-ref');

		self::assertSame(400, $status, $body);
		self::assertSame('OZ_UPLOAD_REF_UNKNOWN', \json_decode($body, true)['msg'] ?? null, $body);
	}

	/**
	 * A page posts a value it computed and gets a link to its QR code: the image is drawn at the size
	 * and margin asked for, and only the session that asked loads it.
	 */
	public function testAQrCodeLinkIsDrawnAsAskedAndLoadsOnlyInTheSessionThatAskedForIt(): void
	{
		$data                      = 'https://example.com/tickets/8812?seat=B12';
		$fields                    = ['data' => $data, 'size' => '3', 'margin' => '4'];
		[$status, $body, $headers] = $this->request('POST', '/qrcode', $fields);
		$answer                    = \json_decode($body, true);

		self::assertSame(200, $status, $body);
		self::assertIsString($answer['data']['link'] ?? null, $body);

		$cookies = self::cookies($headers);

		self::assertArrayHasKey('OZONE_SID', $cookies);

		// the link's path, on this server whatever host the project's settings name
		$link = (string) \parse_url($answer['data']['link'], \PHP_URL_PATH);

		[$status, $png] = $this->request('GET', $link, [], ['Cookie: OZONE_SID=' . $cookies['OZONE_SID']]);

		self::assertSame(200, $status);
		self::assertSame(BuiltinQRCodeEncoder::instance()->encode($data, 3, 4), $png);

		// another visitor, or another site embedding the link, gets nothing
		[$status] = $this->request('GET', $link);

		self::assertSame(404, $status);
	}

	/**
	 * Without a size or a margin the encoder's own are used; out of bounds, or data no symbol
	 * holds, the form refuses before anything is kept.
	 */
	public function testAQrCodeLinkTakesTheEncodersDefaultsAndRefusesWhatItCannotDraw(): void
	{
		$data                      = 'WIFI:T:WPA;S:guests;;';
		[$status, $body, $headers] = $this->request('POST', '/qrcode', ['data' => $data]);
		$answer                    = \json_decode($body, true);
		$link                      = (string) \parse_url($answer['data']['link'] ?? '', \PHP_URL_PATH);

		self::assertSame(200, $status, $body);

		[, $png] = $this->request('GET', $link, [], ['Cookie: OZONE_SID=' . self::cookies($headers)['OZONE_SID']]);

		self::assertSame(BuiltinQRCodeEncoder::instance()->encode($data), $png);

		$refused = [
			['data' => $data, 'size' => (string) (QRCode::SIZE_MAX + 1)],
			['data' => $data, 'margin' => (string) (QRCode::MARGIN_MAX + 1)],
			['data' => \str_repeat('a', QRCode::DATA_MAX_BYTES + 1)],
			['size' => '3'],
		];

		foreach ($refused as $fields) {
			[$status, $body] = $this->request('POST', '/qrcode', $fields);

			$sent = \json_encode(\array_map(static fn (string $v): string => \substr($v, 0, 20), $fields));

			self::assertSame(400, $status, $sent . ' ' . $body);
		}
	}

	/**
	 * The project this class runs against, which its own setup created.
	 *
	 * Empty until that setup has run, and a test reaching it before then says so here
	 * rather than as a call on null several frames away.
	 */
	private static function proj(): OZTestProject
	{
		$project = self::$proj;

		self::assertNotNull($project, 'The test project was not created.');

		return $project;
	}

	// -------------------------------------------------------------------------
	// Helpers
	// -------------------------------------------------------------------------

	/**
	 * Makes an HTTP request to the running test server.
	 *
	 * @param string               $method  HTTP verb (GET, POST, ...)
	 * @param string               $path    URL path (e.g. '/test-ping')
	 * @param array<string, mixed> $fields  form fields for POST requests, as `http_build_query` takes them
	 * @param list<string>         $headers extra request headers ("Name: value")
	 *
	 * @return array{0: int, 1: string, 2: list<string>} [status_code, body, response_headers]
	 */
	private function request(string $method, string $path, array $fields = [], array $headers = []): array
	{
		$url = 'http://' . self::$host . ':' . self::$port . $path;

		$opts = [
			'method'          => $method,
			'timeout'         => 10,
			'ignore_errors'   => true,
			'follow_location' => false,
			'header'          => "Accept: application/json\r\n"
				. \implode('', \array_map(static fn (string $h): string => $h . "\r\n", $headers)),
		];

		if ([] !== $fields) {
			$opts['content'] = \http_build_query($fields);
			$opts['header'] .= "Content-Type: application/x-www-form-urlencoded\r\n";
		}

		$ctx  = \stream_context_create(['http' => $opts]);
		$body = @\file_get_contents($url, false, $ctx);

		if (false === $body) {
			return [0, '', []];
		}

		// Extract HTTP status code from (\http_get_last_response_headers() ?? []).
		$status = 0;
		if (
			!empty((\http_get_last_response_headers() ?? [])[0])
			&& \preg_match('/HTTP\/\d+(?:\.\d+)? (\d+)/', (\http_get_last_response_headers() ?? [])[0], $m)
		) {
			$status = (int) $m[1];
		}

		return [$status, $body, \http_get_last_response_headers() ?? []];
	}

	/**
	 * Sends a multipart request, as a browser uploading files does.
	 *
	 * @param list<array{name:string, filename:string, type:string, content:string}> $files
	 * @param list<string>                                                           $headers
	 * @param array<string, string>                                                  $fields
	 *
	 * @return array{0:int, 1:string}
	 */
	private function multipart(string $path, array $files, array $headers = [], array $fields = []): array
	{
		$boundary = '----OZoneTestBoundary' . \bin2hex(\random_bytes(8));
		$body     = '';

		foreach ($fields as $name => $value) {
			$body .= '--' . $boundary . "\r\n"
				. \sprintf('Content-Disposition: form-data; name="%s"', $name) . "\r\n\r\n"
				. $value . "\r\n";
		}

		foreach ($files as $file) {
			$body .= '--' . $boundary . "\r\n"
				. \sprintf(
					'Content-Disposition: form-data; name="%s"; filename="%s"',
					$file['name'],
					$file['filename']
				) . "\r\n"
				. 'Content-Type: ' . $file['type'] . "\r\n\r\n"
				. $file['content'] . "\r\n";
		}

		$body .= '--' . $boundary . "--\r\n";

		$opts = [
			'method'        => 'POST',
			'timeout'       => 10,
			'ignore_errors' => true,
			'content'       => $body,
			'header'        => "Accept: application/json\r\n"
				. 'Content-Type: multipart/form-data; boundary=' . $boundary . "\r\n"
				. \implode('', \array_map(static fn (string $h): string => $h . "\r\n", $headers)),
		];

		$ctx      = \stream_context_create(['http' => $opts]);
		$response = @\file_get_contents('http://' . self::$host . ':' . self::$port . $path, false, $ctx);
		$status   = 0;

		if (
			!empty((\http_get_last_response_headers() ?? [])[0])
			&& \preg_match('/HTTP\/\d+(?:\.\d+)? (\d+)/', (\http_get_last_response_headers() ?? [])[0], $m)
		) {
			$status = (int) $m[1];
		}

		return [$status, false === $response ? '' : $response];
	}

	/**
	 * The cookies set by a response.
	 *
	 * @param list<string> $headers
	 *
	 * @return array<string, string> cookie name => decoded value
	 */
	private static function cookies(array $headers): array
	{
		$cookies = [];

		foreach ($headers as $header) {
			if (\preg_match('~^Set-Cookie:\s*([^=;]+)=([^;]*)~i', $header, $m)) {
				$cookies[\urldecode($m[1])] = \urldecode($m[2]);
			}
		}

		return $cookies;
	}

	/**
	 * Adds an allowed country: a user needs one (`user_cc2`) and no command creates countries.
	 *
	 * Idempotent, so every test that needs a country asks for it rather than relying on another
	 * test of the class having run first.
	 */
	private static function seedCountry(string $cc2): void
	{
		$pdo = new PDO(
			'sqlite:' . self::proj()->getPath() . '/http_routing_test.sqlite',
			null,
			null,
			[PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
		);

		// Generated projects use a random table prefix.
		$table = $pdo->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name LIKE '%oz_countries'")
			->fetchColumn();

		self::assertIsString($table);

		$now = (string) \time();

		$pdo->prepare(\sprintf(
			'INSERT OR IGNORE INTO "%s" (country_cc2, country_calling_code, country_name, country_name_real,'
				. ' country_data,'
				. ' country_is_valid, country_created_at, country_updated_at, country_deleted, country_deleted_at)'
				. ' VALUES (?, ?, ?, ?, ?, 1, ?, ?, 0, NULL)',
			$table
		))->execute([$cc2, '+229', 'Benin', 'Benin', '{}', $now, $now]);
	}
}
