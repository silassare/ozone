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

use OZONE\Core\App\Context;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodStatefulInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Db\OZPasskey;
use OZONE\Core\Db\OZPasskeysQuery;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\RuntimeException;
use OZONE\Core\Http\CorsPolicy;
use Throwable;

/**
 * The two WebAuthn ceremonies (WebAuthn Level 3, "Registering a New Credential" and "Verifying an
 * Authentication Assertion"): a passkey made for the signed-in user, and a passkey signing a user
 * in.
 *
 * Each starts with options holding a challenge, kept in the request's session and taken once: an
 * answer is checked against the challenge this session was given, for the ceremony it was given
 * for, before it expires, and the challenge is gone whatever the answer was. The relying party is
 * the page's origin ({@see self::relyingParty()}); an answer made for any other is refused.
 *
 * What an authenticator attests about itself is not checked: the options ask for no attestation,
 * as a site that does not restrict which authenticators its users hold does.
 */
final class PasskeyCeremony
{
	public const string PURPOSE_REGISTER = 'register';
	public const string PURPOSE_SIGN_IN  = 'sign-in';

	/** Where the challenge waits, in the session's store. */
	private const string CHALLENGE_KEY = 'oz.passkey';

	/**
	 * Options for `navigator.credentials.create()`: a passkey for the signed-in user.
	 *
	 * @return array<string, mixed>
	 */
	public static function registrationOptions(Context $context, AuthUserInterface $user): array
	{
		$rp      = self::relyingParty($context);
		$account = self::accountName($user);

		$exclude = [];

		foreach (self::of($user) as $passkey) {
			$exclude[] = ['type' => 'public-key', 'id' => $passkey->getCredentialID()];
		}

		return [
			'challenge'              => self::challenge($context, self::PURPOSE_REGISTER),
			'rp'                     => ['id' => $rp['id'], 'name' => $rp['name']],
			'user'                   => [
				'id'          => self::encode(self::userHandle($user)),
				'name'        => $account,
				'displayName' => $account,
			],
			'pubKeyCredParams'       => \array_map(
				static fn (int $alg): array => ['type' => 'public-key', 'alg' => $alg],
				CoseKey::ALGORITHMS
			),
			'timeout'                => self::timeout(),
			'excludeCredentials'     => $exclude,
			'authenticatorSelection' => ['residentKey' => 'required', 'userVerification' => 'required'],
			'attestation'            => 'none',
		];
	}

	/**
	 * Checks what `navigator.credentials.create()` answered, and keeps the passkey.
	 *
	 * @param array<array-key, mixed> $credential the credential, as its `toJSON()` writes it
	 */
	public static function register(
		Context $context,
		AuthUserInterface $user,
		array $credential,
		?string $name = null
	): OZPasskey {
		$expected = self::takeChallenge($context, self::PURPOSE_REGISTER);
		$response = self::record($credential, 'response');
		self::clientData($response, 'webauthn.create', $expected, $context);

		$attestation = Cbor::decode(self::decode(self::text($response, 'attestationObject')));

		if (!\is_array($attestation) || !($attestation['authData'] ?? null) instanceof CborBytes) {
			throw self::refused();
		}

		$data = AuthenticatorData::parse($attestation['authData']->bytes);

		self::checkData($data, $context);

		if (null === $data->credential_id || null === $data->public_key) {
			throw self::refused();
		}

		$id = self::encode($data->credential_id);

		if (!\hash_equals($id, self::text($credential, 'id')) || null !== self::find($id)) {
			throw self::refused();
		}

		$passkey = new OZPasskey()
			->setOwnerType($user->getAuthUserType())
			->setOwnerID($user->getAuthIdentifier())
			->setCredentialID($id)
			->setCredentialHash(\hash('sha256', $id))
			->setName($name)
			->setUserAgent($context->getRequest()->getHeaderLine('User-Agent') ?: null)
			->setPublicKey($data->public_key->toArray())
			->setSignCount((string) $data->sign_count);

		$passkey->save();

		return $passkey;
	}

	/**
	 * Options for `navigator.credentials.get()`: any passkey of this site, the authenticator
	 * offering those it holds.
	 *
	 * @return array<string, mixed>
	 */
	public static function signInOptions(Context $context): array
	{
		return [
			'challenge'        => self::challenge($context, self::PURPOSE_SIGN_IN),
			'rpId'             => self::relyingParty($context)['id'],
			'timeout'          => self::timeout(),
			'allowCredentials' => [],
			'userVerification' => 'required',
		];
	}

	/**
	 * Checks what `navigator.credentials.get()` answered, and answers the user it signs in.
	 *
	 * @param array<array-key, mixed> $credential the credential, as its `toJSON()` writes it
	 */
	public static function signIn(Context $context, array $credential): AuthUserInterface
	{
		$expected = self::takeChallenge($context, self::PURPOSE_SIGN_IN);
		$response = self::record($credential, 'response');
		$passkey  = self::find(self::text($credential, 'id'));

		if (null === $passkey || !$passkey->isValid()) {
			throw self::refused();
		}

		$client_json = self::decode(self::text($response, 'clientDataJSON'));

		self::clientData($response, 'webauthn.get', $expected, $context);

		$raw  = self::decode(self::text($response, 'authenticatorData'));
		$data = AuthenticatorData::parse($raw);

		self::checkData($data, $context);

		$key       = CoseKey::fromArray(self::keptKey($passkey));
		$signature = self::decode(self::text($response, 'signature'));

		if (!$key->verify($raw . \hash('sha256', $client_json, true), $signature)) {
			throw self::refused();
		}

		// A counter that does not move forward, where the authenticator keeps one, is a cloned
		// authenticator: WebAuthn leaves the answer to the relying party, and the strict one is no.
		$known = (int) $passkey->getSignCount();

		if ((0 !== $data->sign_count || 0 !== $known) && $data->sign_count <= $known) {
			throw self::refused();
		}

		$user = AuthUsers::identify($passkey->getOwnerType(), $passkey->getOwnerID());

		if (null === $user || !$user->isAuthUserValid()) {
			throw self::refused();
		}

		$passkey->setSignCount((string) $data->sign_count)
			->setLastUsedAT((string) \time())
			->save();

		return $user;
	}

	/**
	 * A user's passkeys, the oldest first.
	 *
	 * @return list<OZPasskey>
	 */
	public static function of(AuthUserInterface $user): array
	{
		$all = new OZPasskeysQuery()
			->whereOwnerTypeIs($user->getAuthUserType())
			->whereOwnerIdIs($user->getAuthIdentifier())
			->find()
			->fetchAllClass();

		\usort($all, static fn (OZPasskey $a, OZPasskey $b): int => (int) $a->getID() <=> (int) $b->getID());

		return $all;
	}

	/**
	 * The relying party: its id (a host), its name, and the origin answers must come from.
	 *
	 * The origin is the page's: the browser's `Origin`, where the project lets that origin call
	 * its API with credentials (`OZ_CORS_ALLOWED_ORIGIN`), as a page served apart from its API is;
	 * else the origin the request reached. The id is that origin's host, or a domain it is under
	 * that `OZ_PASSKEY_RP_ID` names, so one passkey serves every subdomain of it.
	 *
	 * @return array{id: string, name: string, origin: string}
	 */
	public static function relyingParty(Context $context): array
	{
		$request = $context->getRequest();
		$policy  = CorsPolicy::fromContext($context);
		$sent    = CorsPolicy::normalize($request->getHeaderLine('Origin'));
		$origin  = null !== $sent && !$policy->allowsAnyOrigin() && $policy->allows($sent)
			? $sent
			: CorsPolicy::normalize((string) $request->getUri());

		$host = null === $origin ? '' : (string) \parse_url($origin, \PHP_URL_HOST);

		if (null === $origin || '' === $host) {
			throw new RuntimeException('OZ_PASSKEY_NO_ORIGIN');
		}

		$id = Settings::get('oz.auth.passkeys', 'OZ_PASSKEY_RP_ID');
		$id = \is_string($id) && '' !== $id ? $id : $host;

		// The id may name the host or a domain it is under, never another site.
		if ($id !== $host && !\str_ends_with($host, '.' . $id)) {
			throw new RuntimeException('OZ_PASSKEY_RP_ID_NOT_THIS_HOST', ['_rp_id' => $id, '_host' => $host]);
		}

		$name = Settings::get('oz.auth.passkeys', 'OZ_PASSKEY_RP_NAME');

		return ['id' => $id, 'name' => \is_string($name) && '' !== $name ? $name : $host, 'origin' => $origin];
	}

	public static function encode(string $bytes): string
	{
		return \rtrim(\strtr(\base64_encode($bytes), '+/', '-_'), '=');
	}

	public static function decode(string $text): string
	{
		$bytes = \base64_decode(\strtr($text, '-_', '+/'), true);

		if (false === $bytes) {
			throw self::refused();
		}

		return $bytes;
	}

	public static function find(string $credential_id): ?OZPasskey
	{
		return new OZPasskeysQuery()
			->whereCredentialHashIs(\hash('sha256', $credential_id))
			->find()
			->fetchClass();
	}

	/**
	 * The error every refused answer gives, whatever refused it: which check failed is no business
	 * of whoever sent it.
	 */
	public static function refused(): InvalidFormException
	{
		return new InvalidFormException('OZ_PASSKEY_REFUSED');
	}

	/**
	 * @return array{alg: int, pem: string}
	 */
	private static function keptKey(OZPasskey $passkey): array
	{
		$kept = $passkey->getPublicKey();
		$alg  = $kept['alg'] ?? null;
		$pem  = $kept['pem'] ?? null;

		if (!\is_int($alg) || !\is_string($pem)) {
			throw self::refused();
		}

		return ['alg' => $alg, 'pem' => $pem];
	}

	/**
	 * Checks the client data: the ceremony it was made for, the challenge, the origin.
	 *
	 * @param array<array-key, mixed> $response
	 */
	private static function clientData(array $response, string $type, string $challenge, Context $context): void
	{
		try {
			$json   = self::decode(self::text($response, 'clientDataJSON'));
			$client = \json_decode($json, true, 8, \JSON_THROW_ON_ERROR);
		} catch (Throwable) {
			throw self::refused();
		}

		if (
			!\is_array($client)
			|| $type !== ($client['type'] ?? null)
			|| !\is_string($client['challenge'] ?? null)
			|| !\hash_equals($challenge, $client['challenge'])
			|| self::relyingParty($context)['origin'] !== ($client['origin'] ?? null)
			|| true === ($client['crossOrigin'] ?? false)
		) {
			throw self::refused();
		}
	}

	/**
	 * Checks the authenticator data: made for this relying party, the user present and verified.
	 */
	private static function checkData(AuthenticatorData $data, Context $context): void
	{
		$expected = \hash('sha256', self::relyingParty($context)['id'], true);

		if (!\hash_equals($expected, $data->rp_id_hash) || !$data->userPresent() || !$data->userVerified()) {
			throw self::refused();
		}
	}

	/**
	 * A new challenge for a ceremony, kept in the session in place of any earlier one.
	 */
	private static function challenge(Context $context, string $purpose): string
	{
		$challenge = self::encode(\random_bytes(32));

		self::store($context)->set(self::CHALLENGE_KEY, [
			'challenge' => $challenge,
			'purpose'   => $purpose,
			'expire_at' => \time() + (int) \ceil(self::timeout() / 1000),
		]);

		return $challenge;
	}

	/**
	 * The challenge this session was given for a ceremony, taken: it is gone after this, whatever
	 * the answer turns out to be.
	 */
	private static function takeChallenge(Context $context, string $purpose): string
	{
		$store = self::store($context);
		$kept  = $store->get(self::CHALLENGE_KEY);

		$store->remove(self::CHALLENGE_KEY);

		if (
			!\is_array($kept)
			|| $purpose !== ($kept['purpose'] ?? null)
			|| !\is_string($kept['challenge'] ?? null)
			|| (int) ($kept['expire_at'] ?? 0) < \time()
		) {
			throw new InvalidFormException('OZ_PASSKEY_CHALLENGE_EXPIRED');
		}

		return $kept['challenge'];
	}

	private static function store(Context $context): \OZONE\Core\Auth\StatefulAuthenticationMethodStore
	{
		$auth = $context->auth();

		if (!$auth instanceof AuthenticationMethodStatefulInterface) {
			throw new ForbiddenException('OZ_PASSKEY_NEEDS_SESSION');
		}

		return $auth->store();
	}

	/**
	 * What the authenticator stores as the user's handle: opaque bytes, the same for a user every
	 * time, that say nothing of who they are to anyone without the application's secret.
	 */
	private static function userHandle(AuthUserInterface $user): string
	{
		return \hash_hmac('sha256', $user->getAuthUserType() . ':' . $user->getAuthIdentifier(), Keys::secret(), true);
	}

	/**
	 * What the authenticator lists the passkey under: the first identifier the user has that a
	 * person knows them by, never assuming which kind it is; their bare id when they have none.
	 */
	private static function accountName(AuthUserInterface $user): string
	{
		foreach ($user->getAuthIdentifiers() as $type => $value) {
			if (AuthUserInterface::IDENTIFIER_TYPE_ID !== $type && \is_string($value) && '' !== $value) {
				return $value;
			}
		}

		return $user->getAuthIdentifier();
	}

	private static function timeout(): int
	{
		return (int) Settings::get('oz.auth.passkeys', 'OZ_PASSKEY_TIMEOUT');
	}

	/**
	 * @param array<array-key, mixed> $from
	 *
	 * @return array<array-key, mixed>
	 */
	private static function record(array $from, string $key): array
	{
		$value = $from[$key] ?? null;

		if (!\is_array($value)) {
			throw self::refused();
		}

		return $value;
	}

	/**
	 * @param array<array-key, mixed> $from
	 */
	private static function text(array $from, string $key): string
	{
		$value = $from[$key] ?? null;

		if (!\is_string($value) || '' === $value) {
			throw self::refused();
		}

		return $value;
	}
}
