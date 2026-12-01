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

namespace __PLH_NAMESPACE__;

use OZONE\Core\Messaging\Channel;
use OZONE\Core\Messaging\Interfaces\MessageRendererInterface;
use OZONE\Core\Messaging\RenderedMessage;

/**
 * A renderer for MessagingTest: draws `test.designed` and no other template, with what it was
 * handed, and a subject of its own the Messenger must not send.
 */
final class MessagingTestRenderer implements MessageRendererInterface
{
	public static function instance(): static
	{
		return new self();
	}

	public function render(string $template, Channel $channel, ?string $locale, array $vars): ?RenderedMessage
	{
		if ('test.designed' !== $template) {
			return null;
		}

		$name = \is_string($vars['name'] ?? null) ? $vars['name'] : '?';

		return new RenderedMessage(
			\sprintf('Designed for %s on %s in %s: Hôtel « ok »', $name, $channel->name, (string) $locale),
			\sprintf('<p>Designed for %s</p>', $name),
			'the renderer\'s own subject',
		);
	}
}
