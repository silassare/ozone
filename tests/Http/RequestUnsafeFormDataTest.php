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

namespace OZONE\Tests\Http;

use OZONE\Core\Http\HTTPEnvironment;
use OZONE\Core\Http\Request;
use OZONE\Core\Http\RequestBody;
use OZONE\Core\Http\UploadedFile;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * Class RequestUnsafeFormDataTest.
 *
 * Tests for {@see Request::getUnsafeFormData()}: the texts and the files of one body put together.
 *
 * @internal
 */
#[CoversClass(Request::class)]
final class RequestUnsafeFormDataTest extends TestCase
{
	public function testAGroupSentWithAFileKeepsItsOtherValues(): void
	{
		$photo = new UploadedFile(__FILE__, 'ada.jpg');
		$data  = self::sent(
			['guests' => [['name' => 'Ada'], ['name' => 'Bob']], 'note' => 'x'],
			['guests' => [['photo' => $photo]]]
		);

		self::assertSame(
			['guests' => [['name' => 'Ada', 'photo' => $photo], ['name' => 'Bob']], 'note' => 'x'],
			$data
		);
	}

	public function testAListSentPartlyAsFilesKeepsItsOrder(): void
	{
		$photo = new UploadedFile(__FILE__, 'new.jpg');

		self::assertSame(
			['photos' => [$photo, 'stored']],
			self::sent(['photos' => [1 => 'stored']], ['photos' => [0 => $photo]])
		);
	}

	public function testAFileWinsOverAValueAtItsPlace(): void
	{
		$photo = new UploadedFile(__FILE__, 'ada.jpg');

		self::assertSame(['photo' => $photo], self::sent(['photo' => 'text'], ['photo' => $photo]));
	}

	/**
	 * @param array<string, mixed> $texts
	 * @param array<string, mixed> $files
	 */
	private static function sent(array $texts, array $files): array
	{
		return Request::createFromHTTPEnvironment(
			HTTPEnvironment::mock(['REQUEST_METHOD' => 'POST']),
			new RequestBody(),
			$texts,
			$files
		)->getUnsafeFormData()->toArray();
	}
}
