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

namespace OZONE\Core\Exceptions\Views;

use OZONE\Core\App\Context;
use OZONE\Core\Exceptions\BaseException;
use OZONE\Core\Exceptions\InternalErrorException;
use OZONE\Core\Http\Response;
use OZONE\Core\Lang\Polyglot;
use OZONE\Core\OZone;
use OZONE\Core\Web\WebView;

/**
 * Class ErrorView.
 */
final class ErrorView extends WebView
{
	/**
	 * The statuses whose error page has a title of its own (`OZ_VIEW_ERROR_TITLE_<status>`).
	 */
	public const array TITLED_STATUSES = [400, 401, 403, 404, 405, 429, 500, 503];

	public function renderError(BaseException $error): Response
	{
		$context = $this->getContext();
		$request = $context->getRequest();

		$back_url = $context->isApiContext() ? $context->getDefaultOrigin() : self::backUrl($context);
		$status   = $error->getHTTPStatusCode();
		$message  = $error->getMessage();
		$details  = !OZone::inProductionMode();
		$cause    = null;

		// An internal error says nothing of its cause to the visitor; a message that is not a lang key
		// (a developer's text) is not shown either. Outside production the details say what it was.
		if ($error instanceof InternalErrorException || !Polyglot::isLangKey($message)) {
			$cause   = $details ? $message : null;
			$message = 'OZ_ERROR_INTERNAL';
		}

		$this->inject([
			'oz_error'             => $error,
			'oz_error_code'        => $error->getCode(),
			'oz_error_http_status' => $status,
			'oz_error_vars'        => ['oz_error_http_status' => $status],
			'oz_error_title'       => self::titleKey($status),
			'oz_error_message'     => $message,
			'oz_error_data'        => $error->getData(),
			'oz_error_url'         => $request->getUri(),
			'oz_error_back_url'    => $back_url,
			'oz_error_details'     => $details,
			'oz_error_cause'       => $cause,
		]);

		return $this->setTemplate('oz.error.blate')
			->respond()
			->withStatus($status);
	}

	/**
	 * Where "Go back" leads on a web page: the page the visitor came from, when it is on this site
	 * and is not the page that failed. Null otherwise, and the page offers only the home page: the
	 * home page as "back" was the same address twice.
	 */
	private static function backUrl(Context $context): ?string
	{
		$referer = $context->getRequest()
			->getHeaderLine('Referer');
		$base    = $context->getBaseUrl();
		$current = (string) $context->getRequest()
			->getUri();

		if ('' === $referer || $referer === $current || (!\str_starts_with($referer, $base . '/') && $referer !== $base)) {
			return null;
		}

		return $referer;
	}

	/**
	 * The lang key of the title of an error page: one per common status, a generic one otherwise.
	 */
	public static function titleKey(int $status): string
	{
		return \in_array($status, self::TITLED_STATUSES, true)
			? \sprintf('OZ_VIEW_ERROR_TITLE_%d', $status)
			: 'OZ_VIEW_ERROR_TITLE';
	}
}
