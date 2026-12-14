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

namespace OZONE\Core\Domains\Services;

use BackedEnum;
use Gobl\DBAL\Types\TypeMap;
use Gobl\DBAL\Types\TypeString;
use InvalidArgumentException;
use Override;
use OZONE\Core\App\Service;
use OZONE\Core\Db\OZDomain;
use OZONE\Core\Db\OZDomainsQuery;
use OZONE\Core\Domains\CustomDomains;
use OZONE\Core\Domains\Enums\CertificateHolder;
use OZONE\Core\Domains\Enums\DomainActor;
use OZONE\Core\Domains\Enums\ReminderRecipients;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Http\Response;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;

/**
 * The attached domains, for the project's administrators: listed, attached, detached, asked again,
 * and their certificate's holder, given certificate and reminder set.
 *
 * Who owns what a domain stands for (a workspace, a store) attaches its own through the project's
 * own routes, which call {@see CustomDomains::attach()} with {@see DomainActor::OWNER}: only the
 * project knows who owns what.
 */
final class CustomDomainsService extends Service
{
	public const string ROUTE_LIST        = 'oz:domains.list';
	public const string ROUTE_ATTACH      = 'oz:domains.attach';
	public const string ROUTE_GET         = 'oz:domains.get';
	public const string ROUTE_DETACH      = 'oz:domains.detach';
	public const string ROUTE_CHECK       = 'oz:domains.check';
	public const string ROUTE_HOLDER      = 'oz:domains.holder';
	public const string ROUTE_CERTIFICATE = 'oz:domains.certificate';
	public const string ROUTE_REMINDER    = 'oz:domains.reminder';
	public const string ROUTE_ASK_AGAIN   = 'oz:domains.certificate.ask';

	public const string FIELD_HOST        = 'host';
	public const string FIELD_SCOPE       = 'scope';
	public const string FIELD_PATTERN     = 'pattern';
	public const string FIELD_PARAMS      = 'params';
	public const string FIELD_AS          = 'as';
	public const string FIELD_BY_NAME     = 'by_name';
	public const string FIELD_HOLDER      = 'holder';
	public const string FIELD_PROXY       = 'proxy';
	public const string FIELD_CHAIN       = 'chain';
	public const string FIELD_KEY         = 'key';
	public const string FIELD_GIVEN_BY    = 'given_by';
	public const string FIELD_REMIND_DAYS = 'remind_days';
	public const string FIELD_REMIND_WHO  = 'remind_who';

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->group('/domains', static function (Router $router): void {
			$router->get('', static fn (RouteInfo $ri) => new self($ri)->list($ri))
				->name(self::ROUTE_LIST);

			$router->post('', static fn (RouteInfo $ri) => new self($ri)->attach($ri))
				->name(self::ROUTE_ATTACH)
				->form(self::attachForm(...));

			$router->get('/:id', static fn (RouteInfo $ri) => new self($ri)->one($ri))
				->name(self::ROUTE_GET);

			$router->post('/:id/detach', static fn (RouteInfo $ri) => new self($ri)->detach($ri))
				->name(self::ROUTE_DETACH);

			$router->post('/:id/check', static fn (RouteInfo $ri) => new self($ri)->check($ri))
				->name(self::ROUTE_CHECK);

			$router->post('/:id/holder', static fn (RouteInfo $ri) => new self($ri)->holder($ri))
				->name(self::ROUTE_HOLDER)
				->form(self::holderForm(...));

			$router->post('/:id/certificate', static fn (RouteInfo $ri) => new self($ri)->certificate($ri))
				->name(self::ROUTE_CERTIFICATE)
				->form(self::certificateForm(...));

			$router->post('/:id/reminder', static fn (RouteInfo $ri) => new self($ri)->reminder($ri))
				->name(self::ROUTE_REMINDER)
				->form(self::reminderForm(...));

			$router->post('/:id/certificate/ask', static fn (RouteInfo $ri) => new self($ri)->askAgain($ri))
				->name(self::ROUTE_ASK_AGAIN);
		})->param('id', '\d+')->withAdminRole();
	}

	public static function attachForm(): Form
	{
		$form = new Form();

		$form->field(self::FIELD_HOST)->type(new TypeString(4, 253))->required();
		$form->field(self::FIELD_SCOPE)->type(new TypeString(1, 64))->required();
		$form->field(self::FIELD_PATTERN)->type(new TypeString(1, 253))->required();
		$form->field(self::FIELD_PARAMS)->type(new TypeMap())->required();
		// An administrator attaches as one, or for the operators who run the project.
		$form->field(self::FIELD_AS)
			->type(new TypeString(1, 16, null, [DomainActor::ADMIN->value, DomainActor::OPERATOR->value]));
		$form->field(self::FIELD_BY_NAME)->type(new TypeString(1, 128)->nullable());
		$form->enum(self::FIELD_HOLDER, CertificateHolder::class);
		$form->field(self::FIELD_PROXY)->type(new TypeString(1, 64)->nullable());

		return $form;
	}

	public static function holderForm(): Form
	{
		$form = new Form();

		$form->enum(self::FIELD_HOLDER, CertificateHolder::class, true);
		$form->field(self::FIELD_PROXY)->type(new TypeString(1, 64)->nullable());

		return $form;
	}

	public static function certificateForm(): Form
	{
		$form = new Form();

		$form->field(self::FIELD_CHAIN)->type(new TypeString(1, 65536))->required();
		$form->field(self::FIELD_KEY)->type(new TypeString(1, 16384))->required();
		$form->enum(self::FIELD_GIVEN_BY, DomainActor::class, true);
		self::reminderFields($form, false);

		return $form;
	}

	public static function reminderForm(): Form
	{
		$form = new Form();

		self::reminderFields($form, true);

		return $form;
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Domains', 'Domains of their own attached to a host pattern.');

		foreach (
			[
				[self::ROUTE_LIST, 'GET', 'Attached domains', 'Every attached domain, or a scope\'s (?scope=).'],
				[self::ROUTE_ATTACH, 'POST', 'Attach a domain', 'To what a host pattern of a scope names.'],
				[self::ROUTE_GET, 'GET', 'An attached domain', 'With its reach and its certificate.'],
				[self::ROUTE_DETACH, 'POST', 'Detach a domain', 'It answers no more.'],
				[self::ROUTE_CHECK, 'POST', 'Ask a domain again', 'Whether it reaches the project, now.'],
				[self::ROUTE_HOLDER, 'POST', 'Certificate holder', 'Who holds the domain\'s certificate.'],
				[self::ROUTE_CERTIFICATE, 'POST', 'Give a certificate', 'Its full chain and key, in PEM.'],
				[self::ROUTE_REMINDER, 'POST', 'Certificate reminder', 'When and whom to remind before it expires.'],
				[self::ROUTE_ASK_AGAIN, 'POST', 'Ask the certificate again', 'After the server failed to get it.'],
			] as [$route, $method, $summary, $description]
		) {
			$doc->addOperationFromRoute($route, $method, $summary, [$doc->success([])], [
				'tags'        => [$tag->name],
				'operationId' => 'Domains.' . \str_replace(['oz:', '.', '-'], ['', '_', '_'], $route),
				'description' => $description,
			]);
		}
	}

	private function list(RouteInfo $ri): Response
	{
		$scope = $ri->getContext()->getRequest()->getQueryParam('scope');
		$scope = \is_string($scope) && '' !== $scope ? $scope : null;

		$this->json()->setDone()->setData([
			'items' => \array_map(CustomDomains::toArray(...), CustomDomains::list($scope)),
		]);

		return $this->respond();
	}

	private function attach(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$params  = $ri->getCleanFormField(self::FIELD_PARAMS);
		$params  = \is_object($params) && \method_exists($params, 'getData') ? $params->getData() : (array) $params;
		$as      = (string) ($ri->getCleanFormField(self::FIELD_AS) ?? DomainActor::ADMIN->value);

		try {
			$domain = CustomDomains::attach(
				(string) $ri->getCleanFormField(self::FIELD_HOST),
				(string) $ri->getCleanFormField(self::FIELD_SCOPE),
				(string) $ri->getCleanFormField(self::FIELD_PATTERN),
				$params,
				DomainActor::from($as),
				$context->auth()->user(),
				self::nullableString($ri->getCleanFormField(self::FIELD_BY_NAME)),
				self::enumOf(CertificateHolder::class, $ri->getCleanFormField(self::FIELD_HOLDER)) ?? CertificateHolder::SERVER,
				self::nullableString($ri->getCleanFormField(self::FIELD_PROXY)),
			);
		} catch (InvalidArgumentException $e) {
			throw new InvalidFormException($e->getMessage(), null, $e);
		}

		$this->json()->setDone('OZ_DOMAIN_ATTACHED')->setData(['item' => CustomDomains::toArray($domain)]);

		return $this->respond();
	}

	private function one(RouteInfo $ri): Response
	{
		$this->json()->setDone()->setData(['item' => CustomDomains::toArray(self::domain($ri))]);

		return $this->respond();
	}

	private function detach(RouteInfo $ri): Response
	{
		CustomDomains::detach(self::domain($ri));

		$this->json()->setDone('OZ_DOMAIN_DETACHED');

		return $this->respond();
	}

	private function check(RouteInfo $ri): Response
	{
		$domain = CustomDomains::check(self::domain($ri));

		$this->json()->setDone()->setData(['item' => CustomDomains::toArray($domain)]);

		return $this->respond();
	}

	private function holder(RouteInfo $ri): Response
	{
		$holder = self::enumOf(CertificateHolder::class, $ri->getCleanFormField(self::FIELD_HOLDER));

		if (null === $holder) {
			throw new InvalidFormException();
		}

		$domain = CustomDomains::setHolder(
			self::domain($ri),
			$holder,
			self::nullableString($ri->getCleanFormField(self::FIELD_PROXY))
		);

		$this->json()->setDone('OZ_DOMAIN_HOLDER_CHANGED')->setData(['item' => CustomDomains::toArray($domain)]);

		return $this->respond();
	}

	private function certificate(RouteInfo $ri): Response
	{
		$given_by = self::enumOf(DomainActor::class, $ri->getCleanFormField(self::FIELD_GIVEN_BY));

		if (null === $given_by) {
			throw new InvalidFormException();
		}

		try {
			$domain = CustomDomains::giveCertificate(
				self::domain($ri),
				(string) $ri->getCleanFormField(self::FIELD_CHAIN),
				(string) $ri->getCleanFormField(self::FIELD_KEY),
				$given_by,
				(int) ($ri->getCleanFormField(self::FIELD_REMIND_DAYS) ?? 30),
				self::enumOf(ReminderRecipients::class, $ri->getCleanFormField(self::FIELD_REMIND_WHO))
					?? ReminderRecipients::ALL,
			);
		} catch (InvalidArgumentException $e) {
			throw new InvalidFormException($e->getMessage(), null, $e);
		}

		$this->json()->setDone('OZ_DOMAIN_CERT_GIVEN')->setData(['item' => CustomDomains::toArray($domain)]);

		return $this->respond();
	}

	private function reminder(RouteInfo $ri): Response
	{
		$who = self::enumOf(ReminderRecipients::class, $ri->getCleanFormField(self::FIELD_REMIND_WHO));

		try {
			$domain = CustomDomains::setReminder(
				self::domain($ri),
				(int) $ri->getCleanFormField(self::FIELD_REMIND_DAYS),
				$who ?? ReminderRecipients::ALL
			);
		} catch (InvalidArgumentException $e) {
			throw new InvalidFormException($e->getMessage(), null, $e);
		}

		$this->json()->setDone()->setData(['item' => CustomDomains::toArray($domain)]);

		return $this->respond();
	}

	private function askAgain(RouteInfo $ri): Response
	{
		try {
			$domain = CustomDomains::askCertificateAgain(self::domain($ri));
		} catch (InvalidArgumentException $e) {
			throw new InvalidFormException($e->getMessage(), null, $e);
		}

		$this->json()->setDone()->setData(['item' => CustomDomains::toArray($domain)]);

		return $this->respond();
	}

	/**
	 * The reminder's two fields: in how many days before the expiry, and whom.
	 */
	private static function reminderFields(Form $form, bool $required): void
	{
		$days = \array_map('strval', CustomDomains::REMIND_DAYS);

		$form->field(self::FIELD_REMIND_DAYS)->type(new TypeString(1, 2, null, $days))->required($required);
		$form->enum(self::FIELD_REMIND_WHO, ReminderRecipients::class, $required);
	}

	/**
	 * The domain a route names.
	 *
	 * @throws NotFoundException
	 */
	private static function domain(RouteInfo $ri): OZDomain
	{
		$domain = new OZDomainsQuery()->whereIdIs((string) $ri->param('id'))->find()->fetchClass();

		if (null === $domain) {
			throw new NotFoundException('OZ_DOMAIN_UNKNOWN');
		}

		return $domain;
	}

	/**
	 * A form value as the enum it names, whether the form gave the case or its value.
	 *
	 * @template T of BackedEnum
	 *
	 * @param class-string<T> $class
	 *
	 * @return null|T
	 */
	private static function enumOf(string $class, mixed $value): ?BackedEnum
	{
		if ($value instanceof $class) {
			return $value;
		}

		return \is_string($value) ? $class::tryFrom($value) : null;
	}

	/**
	 * A form value as a string, null when it is empty.
	 */
	private static function nullableString(mixed $value): ?string
	{
		return \is_string($value) && '' !== \trim($value) ? $value : null;
	}
}
