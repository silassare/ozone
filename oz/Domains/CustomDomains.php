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

namespace OZONE\Core\Domains;

use Gobl\ORM\ORMOptions;
use InvalidArgumentException;
use JsonException;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Cli\Cron\Cron;
use OZONE\Core\Cli\Cron\Hooks\CronCollect;
use OZONE\Core\Cli\Server\Provisioner;
use OZONE\Core\Crypt\DoCrypt;
use OZONE\Core\Db\OZDomain;
use OZONE\Core\Db\OZDomainsQuery;
use OZONE\Core\Domains\Enums\CertificateHolder;
use OZONE\Core\Domains\Enums\CertificateState;
use OZONE\Core\Domains\Enums\DomainActor;
use OZONE\Core\Domains\Enums\DomainReach;
use OZONE\Core\Domains\Enums\ReminderRecipients;
use OZONE\Core\Domains\Events\CustomDomainAttached;
use OZONE\Core\Domains\Events\CustomDomainCertificateExpiring;
use OZONE\Core\Domains\Events\CustomDomainDetached;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Hooks\Interfaces\BootHookReceiverInterface;
use OZONE\Core\Lang\I18n;
use OZONE\Core\Lang\I18nMessage;
use OZONE\Core\OZone;
use OZONE\Core\Router\Route;
use OZONE\Core\Router\RoutePathParser;
use OZONE\Core\Scopes\ScopeKind;
use OZONE\Core\Stores\CacheRegistry;
use OZONE\Core\Utils\JSONResult;

/**
 * Class CustomDomains.
 *
 * Domains of their own attached to what a host pattern names: `crm.client.example` attached to the
 * workspace `atlantique` of `{workspace}.crm.example.com` is served by that pattern's scope, as if it
 * were `atlantique.crm.example.com` ({@see self::routingHost()}), so a route of the pattern matches it
 * and reads `workspace` as it always does, while every link built during the request keeps the
 * domain the visitor asked for.
 *
 * Whether a domain leads here is asked of the domain itself ({@see DomainProbe}), at
 * {@see self::WELL_KNOWN_PATH}, where the project answers a token of each attached domain
 * ({@see self::token()}): every 5 minutes on the day it is attached, then twice a day. A certificate
 * the server holds is asked once the domain reaches it, by `oz domains certify`, which needs root on
 * the server and goes through the same certificate steps as `oz server provision --tls-http`.
 *
 * Off unless a scope turns it on (`OZ_CUSTOM_DOMAINS_ENABLED`, `oz.domains`): serving hosts nobody
 * declared is a widening a project asks for.
 */
final class CustomDomains implements BootHookReceiverInterface
{
	public const string CRON_TASK = 'oz:domains';

	/** Where a domain answers its token. */
	public const string WELL_KNOWN_PATH = '/.well-known/oz-domain';

	/** How long after it is attached a domain is asked often. */
	public const int FIRST_DAY = 86400;

	/** How often it is asked then. */
	public const int EARLY_INTERVAL = 300;

	/** How often it is asked afterwards: twice a day. */
	public const int LATER_INTERVAL = 43200;

	/** The reminders a certificate given by hand may have, in days before it expires. */
	public const array REMIND_DAYS = [30, 14, 7];

	/** How long a host's answer to "which domain is this" is kept in the cache, in seconds. */
	private const int LOOKUP_TTL = 60;

	/** How many domains one cron run asks at most. */
	private const int CHECK_BATCH = 50;

	#[Override]
	public static function boot(): void
	{
		CronCollect::listen(static function (): void {
			Cron::call(static function (JSONResult $result): void {
				$result->setDone()->setData([
					'checked'  => self::checkDue(),
					'reminded' => self::remindExpiring(),
				]);
			}, self::CRON_TASK, 'Ask the attached domains whether they reach the project, and remind of expiring certificates.')
				->everyFiveMinutes();
		});
	}

	/**
	 * Whether the scope being served takes custom domains.
	 */
	public static function isEnabled(): bool
	{
		return true === Settings::get('oz.domains', 'OZ_CUSTOM_DOMAINS_ENABLED');
	}

	/**
	 * The token the project answers for a domain at {@see self::WELL_KNOWN_PATH}: a keyed hash of
	 * the host, so it is the same on every server of the project and means nothing to anyone else.
	 */
	public static function token(string $host): string
	{
		return \hash_hmac('sha256', 'oz-domain:' . \strtolower($host), Keys::secret());
	}

	/**
	 * The host a request is routed as: the host it names, or, for an attached domain of the scope
	 * being served, the host its pattern builds with its values.
	 *
	 * Asked once per request ({@see CacheRegistry::runtime()}) and kept a minute per host in the
	 * persistent cache, so a host that is no attached domain costs no query on every request.
	 */
	public static function routingHost(Context $context): string
	{
		$host = \strtolower($context->getRequest()->getUri()->getHost());

		if ('' === $host || !self::isEnabled()) {
			return $host;
		}

		$scope = scope()->getName();

		return CacheRegistry::runtime(__METHOD__)->remember(
			$scope . '|' . $host,
			static fn (): string => self::aliasOf($host, $scope) ?? $host
		);
	}

	/**
	 * The host an attached domain is served as: its pattern built with its values.
	 *
	 * The pattern is a host template as a route declares one (`{workspace}.example.com`), read by the
	 * router's own parser, and every one of its parts must be given a value, one host label each:
	 * nothing else, so a value cannot carry the built host to another domain.
	 *
	 * @param array<string, mixed> $params
	 *
	 * @throws InvalidArgumentException when the pattern or a value does not build a host it matches
	 */
	public static function aliasHost(string $pattern, array $params): string
	{
		$context = context();
		$parser  = new RoutePathParser($pattern, $context->getRouter(), Route::DEFAULT_HOST_PARAM_PATTERN);
		$found   = [];
		$regexp  = Route::REG_DELIMITER . '^' . $parser->parse([], $found) . '$' . Route::REG_DELIMITER . 'uDi';
		$names   = \array_keys($found);

		if (empty($names)) {
			throw new InvalidArgumentException(\sprintf('The host pattern "%s" has no part to give a value to.', $pattern));
		}

		$given = \array_keys($params);

		\sort($names);
		\sort($given);

		if ($names !== $given) {
			throw new InvalidArgumentException(\sprintf(
				'The host pattern "%s" takes a value for each of its parts (%s), and for nothing else.',
				$pattern,
				\implode(', ', $names)
			));
		}

		foreach ($params as $name => $value) {
			if (!\is_string($value) || 1 !== \preg_match('~^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$~D', $value)) {
				throw new InvalidArgumentException(\sprintf(
					'The value of "%s" is one host label: lowercase letters, digits and hyphens.',
					$name
				));
			}
		}

		$host = \strtolower($parser->buildPath($context, $params));

		if (1 !== \preg_match($regexp, $host) || !Provisioner::isCertifiableHost($host)) {
			throw new InvalidArgumentException(\sprintf('The host pattern "%s" does not build a host name.', $pattern));
		}

		return $host;
	}

	/**
	 * An attached domain, by its host.
	 */
	public static function get(string $host): ?OZDomain
	{
		return new OZDomainsQuery()
			->whereHostIs(\strtolower(\rtrim(\trim($host), '.')))
			->find(ORMOptions::makePaginated(1, 1))
			->fetchClass();
	}

	/**
	 * The attached domains, the latest first: of a scope, or of every scope.
	 *
	 * @return list<OZDomain>
	 */
	public static function list(?string $scope = null): array
	{
		$query = new OZDomainsQuery();

		if (null !== $scope) {
			$query->whereScopeIs($scope);
		}

		/** @var list<OZDomain> $all */
		$all = $query->find()->fetchAllClass();

		\usort($all, static fn (OZDomain $a, OZDomain $b): int => (int) $b->getID() <=> (int) $a->getID());

		return $all;
	}

	/**
	 * Attaches a domain to what a host pattern of a scope names.
	 *
	 * @param string                 $host    the domain
	 * @param string                 $scope   the scope that serves the pattern
	 * @param string                 $pattern the host pattern, as its routes declare it
	 * @param array<string, string>  $params  the value of each part of the pattern
	 * @param DomainActor            $as      how who attaches it relates to it
	 * @param null|AuthUserInterface $by      who attaches it, when a user of the project does
	 * @param null|string            $by_name their name, as it should be shown
	 *
	 * @throws InvalidArgumentException when the domain, the scope or the pattern is not one to attach
	 */
	public static function attach(
		string $host,
		string $scope,
		string $pattern,
		array $params,
		DomainActor $as,
		?AuthUserInterface $by = null,
		?string $by_name = null,
		CertificateHolder $holder = CertificateHolder::SERVER,
		?string $proxy = null,
	): OZDomain {
		$host = \strtolower(\rtrim(\trim($host), '.'));

		if (!Provisioner::isCertifiableHost($host)) {
			throw new InvalidArgumentException('OZ_DOMAIN_INVALID');
		}

		if (null === ScopeKind::find(app()->getProjectDir()->getRoot(), $scope)) {
			throw new InvalidArgumentException('OZ_DOMAIN_SCOPE_UNKNOWN');
		}

		// The scope serving it says whether it takes custom domains, whichever scope attaches one.
		if (!OZone::inScope(app()->getScope($scope), self::isEnabled(...), true)) {
			throw new InvalidArgumentException('OZ_DOMAIN_SCOPE_DISABLED');
		}

		$alias = self::aliasHost($pattern, $params);

		if ($alias === $host) {
			throw new InvalidArgumentException('OZ_DOMAIN_IS_THE_PATTERN');
		}

		if (null !== self::get($host)) {
			throw new InvalidArgumentException('OZ_DOMAIN_ALREADY_ATTACHED');
		}

		$domain = new OZDomain()
			->setHost($host)
			->setScope($scope)
			->setPattern($pattern)
			->setParams($params)
			->setAttachedAS($as)
			->setAttachedByType($by?->getAuthUserType())
			->setAttachedByID($by?->getAuthIdentifier())
			->setAttachedByName(null === $by_name || '' === \trim($by_name) ? null : \trim($by_name))
			->setReach(DomainReach::CHECKING)
			->setReachNextAT(\time())
			->setCertHolder($holder)
			->setCertProxy(CertificateHolder::PROXY === $holder ? self::proxyName($proxy) : null)
			->setCertState(self::certStateFor($holder, DomainReach::CHECKING, false));

		$domain->save();

		self::forget($host);

		new CustomDomainAttached(self::toArray($domain))->dispatch();

		return $domain;
	}

	/**
	 * Detaches a domain: it answers no more. A certificate the server installed for it is removed by
	 * the next `oz domains certify`.
	 */
	public static function detach(OZDomain $domain): void
	{
		$view = self::toArray($domain);

		$domain->selfDelete();

		self::forget($domain->getHost());

		new CustomDomainDetached($view)->dispatch();
	}

	/**
	 * Asks a domain now whether it reaches the project, and schedules the next time.
	 *
	 * Once it reaches, a certificate the server holds is asked for ({@see CertificateState::PENDING});
	 * one that stopped reaching has nothing asked for it. The certificate a proxy holds is the one
	 * visitors see, so it is read from the domain as they read it.
	 */
	public static function check(OZDomain $domain, ?DomainProbe $probe = null): OZDomain
	{
		$probe ??= new DomainProbe((float) Settings::get('oz.domains', 'OZ_CUSTOM_DOMAINS_CHECK_TIMEOUT', 10));
		$now     = \time();
		$why     = $probe->reach($domain->getHost(), self::token($domain->getHost()));
		$reach   = null === $why ? DomainReach::REACHES : DomainReach::UNREACHABLE;
		$age     = $now - (int) $domain->getCreatedAT();

		$domain->setReach($reach)
			->setReachWhy(self::encodeWhy($why))
			->setReachCheckedAT($now)
			->setReachNextAT($now + ($age < self::FIRST_DAY ? self::EARLY_INTERVAL : self::LATER_INTERVAL));

		$holder = $domain->getCertHolder();
		$state  = $domain->getCertState();

		if (CertificateHolder::PROXY === $holder) {
			if (DomainReach::REACHES === $reach) {
				$shown = $probe->certificate($domain->getHost());

				$domain->setCertState(null === $shown['why'] ? CertificateState::VALID : CertificateState::FAILED)
					->setCertValidTO($shown['valid_to'])
					->setCertWhy(self::encodeWhy($shown['why']));
			}
		} elseif (CertificateHolder::SERVER === $holder) {
			if (DomainReach::REACHES === $reach && CertificateState::WAITING === $state) {
				$domain->setCertState(CertificateState::PENDING)->setCertWhy(null);
			} elseif (DomainReach::REACHES !== $reach && CertificateState::PENDING === $state) {
				$domain->setCertState(CertificateState::WAITING);
			}
		}

		$domain->save();

		return $domain;
	}

	/**
	 * Asks the domains whose time has come, the most overdue first.
	 *
	 * @return int how many were asked
	 */
	public static function checkDue(): int
	{
		/** @var list<OZDomain> $due */
		$due = new OZDomainsQuery()
			->whereReachNextAtIsLte(\time())
			->find(ORMOptions::makePaginated(self::CHECK_BATCH, 1, [OZDomain::COL_REACH_NEXT_AT => 'ASC']))
			->fetchAllClass();

		foreach ($due as $domain) {
			self::check($domain);
		}

		return \count($due);
	}

	/**
	 * Changes who holds a domain's certificate. A certificate given by hand is dropped when the
	 * server takes over, and kept when a proxy does, as the one the proxy accepts for the hop to the
	 * server.
	 */
	public static function setHolder(OZDomain $domain, CertificateHolder $holder, ?string $proxy = null): OZDomain
	{
		$given = null !== $domain->getCertChain();

		if (CertificateHolder::SERVER === $holder) {
			$given = false;

			$domain->setCertChain(null)->setCertKey(null)->setCertGivenBY(null)->setCertRemindedAT(null);
		}

		$domain->setCertHolder($holder)
			->setCertProxy(CertificateHolder::PROXY === $holder ? self::proxyName($proxy) : null)
			->setCertState(self::certStateFor($holder, $domain->getReach(), $given))
			->setCertWhy(null)
			->setCertValidTO($given ? $domain->getCertValidTO() : null);

		$domain->save();

		return $domain;
	}

	/**
	 * Gives a domain's certificate by hand: its full chain and its key, in PEM. Both are checked
	 * (the key is the certificate's, the certificate names the domain and has not expired), kept
	 * encrypted, never answered back, and installed by the next `oz domains certify`.
	 *
	 * @param int                $remind_days one of {@see self::REMIND_DAYS}
	 *
	 * @throws InvalidArgumentException when what was given is not a certificate of the domain and its key
	 */
	public static function giveCertificate(
		OZDomain $domain,
		string $chain,
		#[\SensitiveParameter]
		string $key,
		DomainActor $given_by,
		int $remind_days = 30,
		ReminderRecipients $remind_who = ReminderRecipients::ALL,
	): OZDomain {
		if (CertificateHolder::SERVER === $domain->getCertHolder()) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_HELD_BY_SERVER');
		}

		if (!\in_array($remind_days, self::REMIND_DAYS, true)) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_REMIND_DAYS_INVALID');
		}

		$valid_to = self::readCertificate($domain->getHost(), $chain, $key);
		$crypt    = new DoCrypt();
		$secret   = Keys::secret();
		$chain_e  = $crypt->encrypt(\trim($chain) . \PHP_EOL, $secret);
		$key_e    = $crypt->encrypt(\trim($key) . \PHP_EOL, $secret);

		if (false === $chain_e || false === $key_e) {
			throw new RuntimeException('The certificate could not be encrypted.');
		}

		$domain->setCertChain($chain_e)
			->setCertKey($key_e)
			->setCertGivenBY($given_by)
			->setCertValidTO($valid_to)
			->setCertRemindDays($remind_days)
			->setCertRemindWho($remind_who)
			->setCertRemindedAT(null)
			->setCertState(CertificateState::PENDING)
			->setCertWhy(null);

		$domain->save();

		return $domain;
	}

	/**
	 * Changes the reminder of a certificate given by hand.
	 *
	 * @param int $remind_days one of {@see self::REMIND_DAYS}
	 */
	public static function setReminder(OZDomain $domain, int $remind_days, ReminderRecipients $remind_who): OZDomain
	{
		if (!\in_array($remind_days, self::REMIND_DAYS, true)) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_REMIND_DAYS_INVALID');
		}

		if ($remind_days !== $domain->getCertRemindDays()) {
			$domain->setCertRemindedAT(null);
		}

		$domain->setCertRemindDays($remind_days)->setCertRemindWho($remind_who);

		$domain->save();

		return $domain;
	}

	/**
	 * Asks again for a certificate the server failed to get: at the next `oz domains certify`, once
	 * the domain reaches the project.
	 */
	public static function askCertificateAgain(OZDomain $domain): OZDomain
	{
		if (CertificateHolder::SERVER !== $domain->getCertHolder()) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_NOT_HELD_BY_SERVER');
		}

		$domain->setCertState(self::certStateFor(CertificateHolder::SERVER, $domain->getReach(), false))
			->setCertWhy(null);

		$domain->save();

		return $domain;
	}

	/**
	 * Records what `oz domains certify` did for a domain: its certificate in place until
	 * `$valid_to`, or why it failed.
	 *
	 * @internal
	 */
	public static function recordCertificate(OZDomain $domain, ?int $valid_to, ?I18nMessage $why = null): void
	{
		$domain->setCertState(null === $why ? CertificateState::VALID : CertificateState::FAILED)
			->setCertValidTO($valid_to)
			->setCertWhy(self::encodeWhy($why));

		$domain->save();
	}

	/**
	 * The full chain and key given by hand, decrypted, for `oz domains certify` to install: null
	 * when none was given.
	 *
	 * @return null|array{chain: string, key: string}
	 *
	 * @internal
	 */
	public static function givenCertificate(OZDomain $domain): ?array
	{
		$chain = $domain->getCertChain();
		$key   = $domain->getCertKey();

		if (null === $chain || null === $key) {
			return null;
		}

		$crypt  = new DoCrypt();
		$secret = Keys::secret();
		$chain  = $crypt->decrypt($chain, $secret);
		$key    = $crypt->decrypt($key, $secret);

		if (false === $chain || false === $key) {
			throw new RuntimeException(\sprintf(
				'The certificate given for %s cannot be decrypted: the application\'s secret changed since.',
				$domain->getHost()
			));
		}

		return ['chain' => $chain, 'key' => $key];
	}

	/**
	 * Reminds of the certificates given by hand that are as close to their expiry as their
	 * reminder says, once each ({@see CustomDomainCertificateExpiring}).
	 *
	 * @return int how many were reminded of
	 */
	public static function remindExpiring(): int
	{
		$now = \time();
		$max = \max(self::REMIND_DAYS) * 86400;

		/** @var list<OZDomain> $soon */
		$soon = new OZDomainsQuery()
			->whereCertRemindedAtIsNull()
			->whereCertValidToIsNotNull()
			->whereCertValidToIsLte($now + $max)
			->find()
			->fetchAllClass();

		$count = 0;

		foreach ($soon as $domain) {
			if (null === $domain->getCertChain()
				|| (int) $domain->getCertValidTO() - $domain->getCertRemindDays() * 86400 > $now
			) {
				continue;
			}

			$domain->setCertRemindedAT($now)->save();

			new CustomDomainCertificateExpiring(self::toArray($domain))->dispatch();

			++$count;
		}

		return $count;
	}

	/**
	 * A domain as the API answers it. What was given by hand is said to be there, and never shown.
	 *
	 * @return array{
	 *     id: string,
	 *     host: string,
	 *     scope: string,
	 *     pattern: string,
	 *     params: array<string, mixed>,
	 *     served_as: null|string,
	 *     attached: array{'as': string, by: null|array{type: string, id: string}, by_name: null|string, at: int},
	 *     reach: array{
	 *         state: string,
	 *         why: null|array{key: string, data: array, text: string},
	 *         checked_at: null|int,
	 *         next_at: int
	 *     },
	 *     cert: array{
	 *         holder: string,
	 *         proxy: null|string,
	 *         state: string,
	 *         why: null|array{key: string, data: array, text: string},
	 *         valid_to: null|int,
	 *         given: bool,
	 *         given_by: null|string,
	 *         remind_days: int,
	 *         remind_who: string,
	 *         reminded_at: null|int
	 *     }
	 * }
	 */
	public static function toArray(OZDomain $domain): array
	{
		$by_type = $domain->getAttachedByType();
		$by_id   = $domain->getAttachedByID();
		$params  = $domain->getParams()->getData();

		try {
			$served_as = self::aliasHost($domain->getPattern(), $params);
		} catch (InvalidArgumentException) {
			$served_as = null;
		}

		return [
			'id'        => (string) $domain->getID(),
			'host'      => $domain->getHost(),
			'scope'     => $domain->getScope(),
			'pattern'   => $domain->getPattern(),
			'params'    => $params,
			'served_as' => $served_as,
			'attached'  => [
				'as'      => $domain->getAttachedAS()->value,
				'by'      => null === $by_type || null === $by_id ? null : ['type' => $by_type, 'id' => $by_id],
				'by_name' => $domain->getAttachedByName(),
				'at'      => (int) $domain->getCreatedAT(),
			],
			'reach'     => [
				'state'      => $domain->getReach()->value,
				'why'        => self::decodeWhy($domain->getReachWhy()),
				'checked_at' => self::time($domain->getReachCheckedAT()),
				'next_at'    => (int) $domain->getReachNextAT(),
			],
			'cert'      => [
				'holder'      => $domain->getCertHolder()->value,
				'proxy'       => $domain->getCertProxy(),
				'state'       => $domain->getCertState()->value,
				'why'         => self::decodeWhy($domain->getCertWhy()),
				'valid_to'    => self::time($domain->getCertValidTO()),
				'given'       => null !== $domain->getCertChain(),
				'given_by'    => $domain->getCertGivenBY()?->value,
				'remind_days' => $domain->getCertRemindDays(),
				'remind_who'  => $domain->getCertRemindWho()->value,
				'reminded_at' => self::time($domain->getCertRemindedAT()),
			],
		];
	}

	/**
	 * What a domain's certificate waits for, from who holds it and whether the domain reaches.
	 */
	public static function certStateFor(CertificateHolder $holder, DomainReach $reach, bool $given): CertificateState
	{
		return match ($holder) {
			CertificateHolder::SERVER => DomainReach::REACHES === $reach ? CertificateState::PENDING : CertificateState::WAITING,
			CertificateHolder::HAND   => $given ? CertificateState::PENDING : CertificateState::WAITING,
			CertificateHolder::PROXY  => CertificateState::PENDING,
		};
	}

	/**
	 * Reads a certificate given by hand: its expiry, once the chain, the key and the domain agree.
	 *
	 * @throws InvalidArgumentException when they do not
	 */
	public static function readCertificate(string $host, string $chain, #[\SensitiveParameter] string $key): int
	{
		$cert = @\openssl_x509_read($chain);
		$pkey = @\openssl_pkey_get_private($key);

		if (false === $cert || false === $pkey) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_UNREADABLE');
		}

		if (!\openssl_x509_check_private_key($cert, $pkey)) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_KEY_MISMATCH');
		}

		$parsed = \openssl_x509_parse($cert);

		if (false === $parsed || !isset($parsed['validTo_time_t'])) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_UNREADABLE');
		}

		if ((int) $parsed['validTo_time_t'] <= \time()) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_EXPIRED');
		}

		if (!self::certificateNames($parsed, $host)) {
			throw new InvalidArgumentException('OZ_DOMAIN_CERT_OTHER_NAME');
		}

		return (int) $parsed['validTo_time_t'];
	}

	/**
	 * Whether a parsed certificate names a host: one of its DNS names, or a wildcard one label
	 * above it. The common name counts only where the certificate has no DNS names, as browsers do.
	 *
	 * @param array<string, mixed> $parsed what {@see \openssl_x509_parse()} answered
	 */
	public static function certificateNames(array $parsed, string $host): bool
	{
		$names = [];
		$san   = (string) ($parsed['extensions']['subjectAltName'] ?? '');

		foreach (\explode(',', $san) as $entry) {
			$entry = \trim($entry);

			if (\str_starts_with($entry, 'DNS:')) {
				$names[] = \strtolower(\substr($entry, 4));
			}
		}

		if (empty($names) && \is_string($parsed['subject']['CN'] ?? null)) {
			$names[] = \strtolower($parsed['subject']['CN']);
		}

		$host = \strtolower($host);

		foreach ($names as $name) {
			if ($name === $host) {
				return true;
			}

			if (\str_starts_with($name, '*.')) {
				$dot = \strpos($host, '.');

				if (false !== $dot && \substr($host, $dot + 1) === \substr($name, 2)) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * The served host of an attached domain of a scope, read from the database once a minute.
	 *
	 * Kept per host, as `{scope}|{served host}` or empty, so attaching or detaching a host drops one
	 * entry whatever the scope.
	 */
	private static function aliasOf(string $host, string $scope): ?string
	{
		$entry = CacheRegistry::persistent(self::class)->remember(
			self::cacheKey($host),
			static function () use ($host): string {
				$domain = self::get($host);

				if (null === $domain) {
					return '';
				}

				try {
					return $domain->getScope() . '|' . self::aliasHost($domain->getPattern(), $domain->getParams()->getData());
				} catch (InvalidArgumentException) {
					return '';
				}
			},
			self::LOOKUP_TTL
		);

		if (!\is_string($entry) || !\str_starts_with($entry, $scope . '|')) {
			return null;
		}

		return \substr($entry, \strlen($scope) + 1);
	}

	/**
	 * Drops what the cache keeps of a host, once it is attached or detached. Another server of the
	 * project whose cache is its own sees the change within {@see self::LOOKUP_TTL}.
	 */
	private static function forget(string $host): void
	{
		CacheRegistry::persistent(self::class)->delete(self::cacheKey($host));
	}

	/**
	 * The cache key of a host.
	 */
	private static function cacheKey(string $host): string
	{
		return 'alias|' . \strtolower($host);
	}

	/**
	 * A proxy's name, as given: trimmed, null when empty.
	 */
	private static function proxyName(?string $proxy): ?string
	{
		$proxy = null === $proxy ? '' : \trim($proxy);

		return '' === $proxy ? null : $proxy;
	}

	/**
	 * A reason, as a column keeps it: its key and its values.
	 */
	private static function encodeWhy(?I18nMessage $why): ?string
	{
		if (null === $why) {
			return null;
		}

		try {
			return \json_encode(['key' => $why->getText(), 'data' => $why->getData()], \JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return \json_encode(['key' => $why->getText(), 'data' => []]) ?: null;
		}
	}

	/**
	 * A reason as the API answers it: its key, its values, and its text in the request's language.
	 *
	 * @return null|array{key: string, data: array, text: string}
	 */
	private static function decodeWhy(?string $why): ?array
	{
		if (null === $why) {
			return null;
		}

		try {
			$decoded = \json_decode($why, true, 4, \JSON_THROW_ON_ERROR);
		} catch (JsonException) {
			return null;
		}

		if (!\is_array($decoded) || !\is_string($decoded['key'] ?? null)) {
			return null;
		}

		$data = \is_array($decoded['data'] ?? null) ? $decoded['data'] : [];

		return ['key' => $decoded['key'], 'data' => $data, 'text' => I18n::t($decoded['key'], $data)];
	}

	/**
	 * A timestamp column, as an integer.
	 */
	private static function time(?string $value): ?int
	{
		return null === $value ? null : (int) $value;
	}
}
