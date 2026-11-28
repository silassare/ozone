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

namespace OZONE\Tests\REST;

use OZONE\Core\REST\ApiDoc;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * The specification the documentation page carries inside a `script` element.
 *
 * @internal
 */
#[CoversClass(ApiDoc::class)]
final class ApiDocPageSpecTest extends TestCase
{
	public function testADescriptionCannotEndTheElementItIsCarriedIn(): void
	{
		$spec = '{"info":{"description":"Before </script><script>alert(1)</script> & \'after\'"}}';
		$page = ApiDoc::specForPage($spec);

		self::assertStringNotContainsString('</script>', $page);
		self::assertStringNotContainsString('<script>', $page);
		self::assertSame(\json_decode($spec, true), \json_decode($page, true));
	}
}
