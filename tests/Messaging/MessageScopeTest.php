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

namespace OZONE\Tests\Messaging;

use InvalidArgumentException;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Settings;
use OZONE\Core\Db\OZMessage;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Messaging\Channel;
use OZONE\Core\Messaging\Messages\MailMessage;
use OZONE\Core\Messaging\MessageWorker;
use OZONE\Core\Messaging\Messenger;
use OZONE\Core\Scopes\Interfaces\ScopeInterface;
use OZONE\Core\Scopes\ScopeKind;
use OZONE\Core\Services\QRCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class MessageScopeTest.
 *
 * A message drawn in the scope it names: that scope's settings and templates, and links built on
 * that scope's address -- a site's page for a reader of the site, the API's QR image on the API's --
 * whether the message is drawn in a request of another scope or by the console.
 *
 * The scopes are made in the suite's sandbox, under the console runtime, which is what a queued
 * message is delivered under.
 *
 * @internal
 */
#[CoversClass(Messenger::class)]
#[CoversClass(MessageWorker::class)]
#[CoversClass(Context::class)]
#[CoversClass(ScopeKind::class)]
#[CoversClass(QRCode::class)]
final class MessageScopeTest extends TestCase
{
	private const string SITE = 'msg-site';

	private const string API = 'msg-api';

	private const string SITE_ORIGIN = 'https://site.example.test';

	private const string API_ORIGIN = 'https://api.example.test';

	private const string TEMPLATE = 'msg.scope.probe';

	#[Override]
	public static function setUpBeforeClass(): void
	{
		parent::setUpBeforeClass();

		self::makeScope(self::SITE, ScopeKind::WEB, [
			'oz.request'   => ['OZ_DEFAULT_ORIGIN' => self::SITE_ORIGIN, 'OZ_API_SCOPE' => self::API],
			'oz.messaging' => ['OZ_MESSAGING_MAIL_THEME' => ['name' => 'The Site']],
		]);

		// The product's name, its address, and a QR code's image: what a mail of the site links to.
		\file_put_contents(
			self::scopeDir(self::SITE) . '/templates/' . self::TEMPLATE . '.blate',
			'{= oz_name}|{$global.base_url}|{$qr_code_uri(oz_name)}'
		);

		self::makeScope(self::API, ScopeKind::API, [
			'oz.request' => ['OZ_DEFAULT_ORIGIN' => self::API_ORIGIN],
		]);
	}

	#[Override]
	public static function tearDownAfterClass(): void
	{
		$project = app()->getProjectDir()->getRoot();

		foreach ([self::SITE, self::API] as $name) {
			self::remove(self::scopeDir($name));
			self::remove($project . '/data/' . $name);
		}

		parent::tearDownAfterClass();
	}

	public function testAMessageNamesNoScopeUnlessToldTo(): void
	{
		self::assertNull(new MailMessage('t')->getScope());
		self::assertSame(self::SITE, new MailMessage('t')->scope(self::SITE)->getScope());
	}

	/**
	 * The one it names, else the project's default, else the one it is sent from: resolved when it
	 * is sent, so the worker that delivers it later draws it where its sender meant.
	 */
	public function testTheScopeIsTheMessagesThenTheProjectsThenTheSenders(): void
	{
		self::assertSame(ScopeInterface::ROOT_SCOPE, Messenger::scopeOf(new MailMessage('t')));
		self::assertSame(self::API, Messenger::scopeOf(new MailMessage('t')->scope(self::API)));

		try {
			Settings::set('oz.messaging', 'OZ_MESSAGING_SCOPE', self::SITE);

			self::assertSame(self::SITE, Messenger::scopeOf(new MailMessage('t')));
			self::assertSame(self::API, Messenger::scopeOf(new MailMessage('t')->scope(self::API)));
		} finally {
			Settings::unset('oz.messaging', 'OZ_MESSAGING_SCOPE');
		}
	}

	public function testAScopeTheProjectHasNotIsRefusedWhenSent(): void
	{
		$this->expectException(InvalidArgumentException::class);

		Messenger::scopeOf(new MailMessage('t')->scope('msg-nowhere'));
	}

	/**
	 * Drawn by the console, whose own request is a mock of `http://localhost`: its settings and
	 * templates are the site's, its links are on the site's address, and the QR image, a route of
	 * the API alone, is on the API's.
	 */
	public function testAMessageIsDrawnInItsScopeAndLinksWhereItsReaderCanOpen(): void
	{
		$drawn = Messenger::render(self::record(), Channel::get(MailMessage::CHANNEL), [], null, self::SITE);

		[$name, $base, $qr] = \explode('|', \html_entity_decode($drawn->text, \ENT_QUOTES | \ENT_HTML5));

		self::assertSame('The Site', $name);
		self::assertSame(self::SITE_ORIGIN, $base);
		self::assertStringStartsWith(self::API_ORIGIN . '/qrcode/oz-qr-code-signed-0-', $qr);

		// And the scope in use is the caller's again.
		self::assertSame(ScopeInterface::ROOT_SCOPE, scope()->getName());
	}

	public function testAQueuedMessageCarriesItsScopeToItsDelivery(): void
	{
		$worker = new MessageWorker('42', ['a' => 1], 'SUBJECT', self::SITE);

		self::assertSame(self::SITE, MessageWorker::fromPayload($worker->getPayload())->getPayload()['scope']);

		// Queued before a scope was carried: drawn in the one in use, as it always was.
		self::assertNull(MessageWorker::fromPayload(['message_id' => '42'])->getPayload()['scope']);
	}

	/**
	 * Asked in a scope that serves it, the link is that scope's, as it always was.
	 */
	public function testAQrLinkAskedWhereTheApiServesItIsBuiltThere(): void
	{
		$uri = QRCode::buildSignedQrCodeUri(Context::root(), 'x', null);

		self::assertSame(Context::root()->getBaseUrl(), $uri->getBaseUrl());
	}

	/**
	 * The scope of a kind is the one named, where it is of that kind, else the project's only one.
	 */
	public function testTheProjectsScopeOfAKindIsTheOneNamedOrItsOnlyOne(): void
	{
		self::assertSame(self::API, ScopeKind::API->projectScope(self::API, 'oz.request.OZ_API_SCOPE')->getName());
		self::assertSame(self::SITE, ScopeKind::WEB->projectScope(null, 'oz.messaging.OZ_MESSAGING_SCOPE')->getName());

		$this->expectException(RuntimeException::class);
		$this->expectExceptionMessage(
			'oz.request.OZ_API_SCOPE names "' . self::SITE . '", which is not a scope of kind "api" of this'
				. ' project (those are "' . self::API . '").'
		);

		ScopeKind::API->projectScope(self::SITE, 'oz.request.OZ_API_SCOPE');
	}

	private static function record(): OZMessage
	{
		return new OZMessage()
			->setChannel(MailMessage::CHANNEL)
			->setTemplate(self::TEMPLATE)
			->setLocale('en');
	}

	/**
	 * @param array<string, array<string, mixed>> $settings
	 */
	private static function makeScope(string $name, ScopeKind $kind, array $settings): void
	{
		$dir = self::scopeDir($name);

		foreach (['settings', 'templates'] as $sub) {
			if (!\is_dir($dir . '/' . $sub)) {
				\mkdir($dir . '/' . $sub, 0o775, true);
			}
		}

		$kind->write(app()->getProjectDir()->getRoot(), $name);

		foreach ($settings as $group => $values) {
			\file_put_contents(
				$dir . '/settings/' . $group . '.php',
				"<?php\n\ndeclare(strict_types=1);\n\nreturn " . \var_export($values, true) . ";\n"
			);
		}
	}

	private static function remove(string $path): void
	{
		if (\is_link($path) || \is_file($path)) {
			\unlink($path);

			return;
		}

		if (!\is_dir($path)) {
			return;
		}

		foreach (\scandir($path) ?: [] as $entry) {
			if ('.' !== $entry && '..' !== $entry) {
				self::remove($path . '/' . $entry);
			}
		}

		\rmdir($path);
	}

	private static function scopeDir(string $name): string
	{
		return app()->getProjectDir()->resolve('scopes') . '/' . $name;
	}
}
