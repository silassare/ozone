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

use OZONE\Core\App\Settings;
use OZONE\Core\Db\OZFile;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Messaging\Messages\MailMessage;
use OZONE\Core\Messaging\Messages\Message;
use OZONE\Core\Messaging\Messages\NotificationMessage;
use OZONE\Core\Messaging\Messages\SMSMessage;
use OZONE\Core\Messaging\MessageWorker;
use OZONE\Core\Messaging\Messenger;
use OZONE\Core\Messaging\RenderedMessage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use stdClass;

/**
 * Class MessagesTest.
 *
 * @internal
 */
#[CoversClass(MailMessage::class)]
#[CoversClass(Message::class)]
#[CoversClass(NotificationMessage::class)]
#[CoversClass(SMSMessage::class)]
#[CoversClass(Messenger::class)]
#[CoversClass(MessageWorker::class)]
#[CoversClass(RenderedMessage::class)]
final class MessagesTest extends TestCase
{
	public function testEachMessageClassNamesItsChannel(): void
	{
		self::assertSame('mail', new MailMessage('t')->getChannel());
		self::assertSame('sms', new SMSMessage('t')->getChannel());
		self::assertSame('notification', new NotificationMessage('t')->getChannel());
		self::assertSame('whatsapp', new Message('whatsapp', 't')->getChannel());
	}

	public function testMessageKeepsWhatItIsGiven(): void
	{
		$message = new Message('whatsapp', 'app.reminder')
			->inject(['name' => 'Jane'])
			->addRecipient('+22990000000')
			->addRecipient('+22991111111')
			->setSubject('APP_REMINDER_SUBJECT')
			->setLocale('fr')
			->once('registration:42')
			->ref('reminders:7')
			->sync();

		self::assertSame('app.reminder', $message->getTemplate());
		self::assertSame(['name' => 'Jane'], $message->getData());
		self::assertSame(['+22990000000', '+22991111111'], $message->getRecipients());
		self::assertSame('APP_REMINDER_SUBJECT', $message->getSubject());
		self::assertSame('fr', $message->getLocale());
		self::assertSame('registration:42', $message->getOnceKey());
		self::assertSame('reminders:7', $message->getRef());
		self::assertTrue($message->isSync());
	}

	/**
	 * A mail names its files by id, each once; the worker that delivers it later carries them, and
	 * what is drawn for the transport holds them.
	 */
	public function testAMailCarriesItsFilesToTheTransport(): void
	{
		$file = new OZFile();
		$file->setID('7');

		$mail = new MailMessage('app.invoice')->attach($file)->attach('9')->attach('7');

		self::assertSame(['7', '9'], $mail->getAttachments());
		self::assertSame([], new SMSMessage('t')->getAttachments());

		$worker = MessageWorker::fromPayload(new MessageWorker('1', [], null, null, ['7', '9'])->getPayload());

		self::assertSame(['7', '9'], $worker->getPayload()['attachments']);
		self::assertSame([], MessageWorker::fromPayload(['message_id' => '1'])->getPayload()['attachments']);

		$drawn = new RenderedMessage('Hello', '<p>Hello</p>', 'Hi')->withAttachments([$file]);

		self::assertSame([$file], $drawn->attachments);
		self::assertSame('<p>Hello</p>', $drawn->html);
		self::assertSame('Hi', $drawn->subject);
	}

	public function testDefaults(): void
	{
		$message = new MailMessage('t');

		self::assertSame([], $message->getData());
		self::assertSame([], $message->getRecipients());
		self::assertNull($message->getSubject());
		self::assertNull($message->getLocale());
		self::assertNull($message->getOnceKey());
		self::assertNull($message->getRef());
		self::assertFalse($message->isSync());
	}

	/**
	 * No renderer unless one is declared; one declared that is no renderer is an error naming it,
	 * and one switched off is not asked.
	 */
	public function testTheRenderersAreTheOnesDeclared(): void
	{
		self::assertSame([], Messenger::renderers());

		try {
			Settings::set('oz.messaging', 'OZ_MESSAGING_RENDERERS', [stdClass::class => false]);

			self::assertSame([], Messenger::renderers());

			Settings::set('oz.messaging', 'OZ_MESSAGING_RENDERERS', [stdClass::class => true]);

			$this->expectException(RuntimeException::class);
			$this->expectExceptionMessage('The message renderer "stdClass" in OZ_MESSAGING_RENDERERS must implement');

			Messenger::renderers();
		} finally {
			Settings::unset('oz.messaging', 'OZ_MESSAGING_RENDERERS');
		}
	}

	/**
	 * Every colour a mail is drawn with is filled: the project's where it sets one, the default
	 * otherwise -- a template reading one that is missing would fail the message.
	 */
	public function testTheMailThemeFillsEveryColour(): void
	{
		self::assertSame(
			Messenger::MAIL_COLORS,
			\array_intersect_key(Messenger::templateVars('en')['oz_mail'], Messenger::MAIL_COLORS)
		);

		$kept = Settings::get('oz.messaging', 'OZ_MESSAGING_MAIL_THEME');

		try {
			Settings::set('oz.messaging', 'OZ_MESSAGING_MAIL_THEME', ['color' => '#0b6e4f']);

			$mail = Messenger::templateVars('en')['oz_mail'];

			self::assertSame('#0b6e4f', $mail['color']);
			self::assertSame(Messenger::MAIL_COLORS['on_color'], $mail['on_color']);
			self::assertSame(Messenger::MAIL_COLORS['dark_link_color'], $mail['dark_link_color']);
		} finally {
			Settings::set('oz.messaging', 'OZ_MESSAGING_MAIL_THEME', $kept);
		}
	}
}
