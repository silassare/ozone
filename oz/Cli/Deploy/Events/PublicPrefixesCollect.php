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

namespace OZONE\Core\Cli\Deploy\Events;

use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Scopes\StateLayout;
use PHPUtils\Events\Event;

/**
 * Class PublicPrefixesCollect.
 *
 * Dispatched when `oz deploy init` writes a project's web server sites, for a plugin to add the
 * paths of a scope's document root that are served as files ({@see self::add()}): each served as
 * `static/` is, a link in the document root followed, a cache header added, a missing file a 404,
 * and below a shared host's path through an alias. `static`, the scope's public files, is always
 * one.
 */
final class PublicPrefixesCollect extends Event
{
	/** A prefix: path segments of letters, digits, `.`, `_` and `-`, none starting with a dot. */
	public const string PATTERN = '~^[A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*$~';

	/** @var list<string> */
	private array $prefixes = [StateLayout::PUBLIC_LINK];

	/**
	 * Adds a prefix, a path of the document root without its slashes (`assets`, `a/b`).
	 *
	 * @throws RuntimeException when it is not one
	 */
	public function add(string $prefix): static
	{
		if (!\preg_match(self::PATTERN, $prefix)) {
			throw new RuntimeException(\sprintf(
				'"%s" is not a prefix served as files: path segments of letters, digits, ".", "_" and "-",'
					. ' none starting with a dot, without a leading or a trailing slash.',
				$prefix
			));
		}

		if (!\in_array($prefix, $this->prefixes, true)) {
			$this->prefixes[] = $prefix;
		}

		return $this;
	}

	/**
	 * The prefixes, `static` first.
	 *
	 * @return list<string>
	 */
	public function prefixes(): array
	{
		return $this->prefixes;
	}
}
