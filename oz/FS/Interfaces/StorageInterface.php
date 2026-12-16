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

namespace OZONE\Core\FS\Interfaces;

use OZONE\Core\App\Context;
use OZONE\Core\Auth\Providers\FileAccessAuthorizationProvider;
use OZONE\Core\Auth\Services\AuthorizationService;
use OZONE\Core\Db\OZFile;
use OZONE\Core\FS\FileStream;
use OZONE\Core\Http\Response;
use OZONE\Core\Http\UploadedFile;
use OZONE\Core\Http\Uri;

/**
 * Interface StorageInterface.
 */
interface StorageInterface
{
	/**
	 * Gets driver instance.
	 *
	 * @param string $name the driver assigned name
	 */
	public static function get(string $name): static;

	/**
	 * Should return stream.
	 */
	public function getStream(OZFile $file): FileStream;

	/**
	 * Handle uploaded file.
	 */
	public function upload(UploadedFile $upload): OZFile;

	/**
	 * Add a file with content from a given stream.
	 */
	public function saveStream(FileStream $source, string $mimetype, string $filename): OZFile;

	/**
	 * Add a file at a given file path.
	 */
	public function saveFromPath(string $path, string $mimetype, string $filename): OZFile;

	/**
	 * Add a file with a given raw content.
	 */
	public function saveRaw(string $content, string $mimetype, string $filename): OZFile;

	/**
	 * Checks if a given file exists.
	 */
	public function exists(OZFile $file): bool;

	/**
	 * Should returns a revocable access uri for the given file.
	 *
	 * The file auth provider has all information needed to check if the request is authorized or not.
	 * The given auth provider credentials can be used to contact the auth server.
	 * The file provider is responsible for contacting the auth server to check if the credential is still valid.
	 *
	 * @see AuthorizationService for more information on how to check if the credential
	 *      still valid or not.
	 */
	public function revocableAccessUri(Context $context, FileAccessAuthorizationProvider $provider): Uri;

	/**
	 * Should returns a public access uri for the given file.
	 * Or fail if the file is not public.
	 */
	public function publicUri(Context $context, OZFile $file): Uri;

	/**
	 * Should serve the file to the HTTP client.
	 */
	public function serve(OZFile $file, Response $response): Response;

	/**
	 * The hosts a browser reaches this storage's files at, where it reads one from the storage
	 * rather than through the site (a public file's address, a redirection to a file served): each
	 * as a URL's host writes it, lowercase, with its port where it is not the scheme's. Empty for a
	 * storage whose files only the site serves.
	 *
	 * @return list<string>
	 */
	public function browserHosts(): array;

	/**
	 * Writes data to the given file, this should overwrite the file content.
	 */
	public function write(OZFile $file, FileStream|string $content): static;

	/**
	 * Appends data to the given file.
	 */
	public function append(OZFile $file, FileStream|string $data): static;

	/**
	 * Prepends data to the given file.
	 */
	public function prepend(OZFile $file, FileStream|string $data): static;

	/**
	 * Delete a file.
	 */
	public function delete(OZFile $file): bool;
}
