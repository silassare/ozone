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

namespace OZONE\Core\Messaging\Messages;

use OZONE\Core\Db\OZFile;

/**
 * Class MailMessage.
 *
 * An email: the destination of a user recipient is their email address.
 */
class MailMessage extends Message
{
	public const string CHANNEL = 'mail';

	/**
	 * MailMessage constructor.
	 *
	 * @param string $template the template name, without extension
	 */
	public function __construct(string $template)
	{
		parent::__construct(self::CHANNEL, $template);
	}

	/**
	 * Attaches a file kept by a storage (`oz_files`), by its record or its id. It is read when the
	 * mail is delivered, so a queued mail sends the file as it is then; the files of one mail may
	 * weigh `OZ_MESSAGING_ATTACHMENTS_MAX_SIZE` together, checked when it is sent.
	 */
	public function attach(OZFile|string $file): static
	{
		$id = $file instanceof OZFile ? (string) $file->getID() : $file;

		if (!\in_array($id, $this->attachments, true)) {
			$this->attachments[] = $id;
		}

		return $this;
	}
}
