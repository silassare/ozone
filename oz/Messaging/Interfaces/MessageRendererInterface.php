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

namespace OZONE\Core\Messaging\Interfaces;

use OZONE\Core\Messaging\Channel;
use OZONE\Core\Messaging\Messenger;
use OZONE\Core\Messaging\RenderedMessage;
use Throwable;

/**
 * Interface MessageRendererInterface.
 *
 * What draws a message in place of its `.blate` templates, named in the `OZ_MESSAGING_RENDERERS`
 * key of the `oz.messaging` settings group. {@see Messenger} asks each renderer in turn, and the
 * first to answer draws the message; a template none of them takes is drawn from its templates.
 * A plugin whose messages are drawn another way -- by a program, from a definition -- implements it.
 *
 * It is asked with the message's scope in use: `scope()` is the scope the message is drawn in, its
 * settings and routers are that scope's ({@see Messenger::render()}).
 *
 * A renderer draws the words, never the subject: the sender sets that, and the Messenger translates
 * it. Nor does it fold an SMS to GSM 03.38: the Messenger does, as it does a template's text.
 */
interface MessageRendererInterface
{
	/**
	 * Creates an instance of the renderer.
	 */
	public static function instance(): static;

	/**
	 * Draws this message, or answers null when it is not one this renderer draws.
	 *
	 * @param string               $template the message's template name, as the sender gave it
	 * @param array<string, mixed> $vars     the message's data and what every template gets besides
	 *                                       ({@see Messenger::templateVars()})
	 *
	 * @throws Throwable when it is one of its own and cannot be drawn: the attempt fails, and is
	 *                   retried as a failed delivery is
	 */
	public function render(string $template, Channel $channel, ?string $locale, array $vars): ?RenderedMessage;
}
