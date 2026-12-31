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

namespace OZONE\Core\Forms\Enums;

use OZONE\Core\Forms\SubForm;

/**
 * Enum SubFormKind.
 *
 * What a {@see SubForm} holds: one object, a list of them, or a map.
 */
enum SubFormKind: string
{
	/** An object: the form's fields under the field's name. */
	case GROUP = 'group';

	/** A list of objects, each checked by the form. */
	case REPEAT = 'repeat';

	/** A map, each entry checked by a form of two fields, `key` and `value`. */
	case RECORD = 'record';
}
