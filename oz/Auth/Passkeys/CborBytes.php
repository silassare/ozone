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

namespace OZONE\Core\Auth\Passkeys;

/**
 * A CBOR byte string, kept apart from a text so the two are never confused: COSE says which one
 * a key's parameters are, and a text where bytes are expected is a malformed key.
 */
final readonly class CborBytes
{
	public function __construct(public string $bytes) {}
}
