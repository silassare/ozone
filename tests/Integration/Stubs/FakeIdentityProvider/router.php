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

/**
 * An OpenID Connect provider for the integration suite, served by `php -S 127.0.0.1:<port>` with
 * this file as its router. Its state lives in the directory `FAKE_IDP_DIR` names:
 *
 * - `key.pem`: its ES256 signing key, made on the first request;
 * - `identity.json`: the claims the next sign-in answers with (`sub`, `email`, `email_verified`,
 *   `name`), written by the test before each flow;
 * - `code.<code>.json`: what an authorization request asked, until its code is exchanged.
 *
 * It checks what a real provider checks: the client's secret, the redirect address, and the PKCE
 * verifier (S256). The ID token it answers carries the nonce of the authorization request.
 */

use OZONE\Core\Crypt\Base64Url;
use OZONE\Core\Crypt\Jose\Jwt;
use OZONE\Core\Crypt\Jose\PrivateKey;
use OZONE\Core\Crypt\Jose\PublicKey;

require __DIR__ . '/../../../../vendor/autoload.php';

const FAKE_IDP_CLIENT_ID     = 'fake-client';
const FAKE_IDP_CLIENT_SECRET = 'fake-secret';

$dir    = (string) \getenv('FAKE_IDP_DIR');
$issuer = 'http://' . $_SERVER['HTTP_HOST'];
$path   = (string) \parse_url((string) $_SERVER['REQUEST_URI'], \PHP_URL_PATH);

$answer = static function (int $status, array $json): void {
	\http_response_code($status);
	\header('Content-Type: application/json');

	echo \json_encode($json, \JSON_UNESCAPED_SLASHES);
};

$key_file = $dir . '/key.pem';

if (!\is_file($key_file)) {
	\file_put_contents($key_file, PrivateKey::generate(PublicKey::ES256, 'fake-1')->toPem());
}

$key = PrivateKey::fromPem((string) \file_get_contents($key_file), 'fake-1');

switch ($path) {
	case '/.well-known/openid-configuration':
		$answer(200, [
			'issuer'                 => $issuer,
			'authorization_endpoint' => $issuer . '/authorize',
			'token_endpoint'         => $issuer . '/token',
			'userinfo_endpoint'      => $issuer . '/userinfo',
			'jwks_uri'               => $issuer . '/jwks',
		]);

		break;

	case '/jwks':
		$answer(200, ['keys' => [$key->publicKey()->toJwk('fake-1')]]);

		break;

	case '/authorize':
		if (FAKE_IDP_CLIENT_ID !== ($_GET['client_id'] ?? null) || 'S256' !== ($_GET['code_challenge_method'] ?? null)) {
			$answer(400, ['error' => 'invalid_request']);

			break;
		}

		$code = \bin2hex(\random_bytes(16));

		\file_put_contents($dir . '/code.' . $code . '.json', \json_encode([
			'redirect_uri'   => $_GET['redirect_uri'] ?? '',
			'nonce'          => $_GET['nonce'] ?? '',
			'code_challenge' => $_GET['code_challenge'] ?? '',
			'identity'       => \json_decode((string) @\file_get_contents($dir . '/identity.json'), true),
		]));

		$redirect = (string) ($_GET['redirect_uri'] ?? '');

		\header('Location: ' . $redirect . (\str_contains($redirect, '?') ? '&' : '?') . \http_build_query([
			'code'  => $code,
			'state' => $_GET['state'] ?? '',
		]), true, 302);

		break;

	case '/token':
		$code  = (string) ($_POST['code'] ?? '');
		$file  = $dir . '/code.' . \preg_replace('~[^a-f0-9]~', '', $code) . '.json';
		$asked = \is_file($file) ? \json_decode((string) \file_get_contents($file), true) : null;

		@\unlink($file);

		$challenge = Base64Url::encode(\hash('sha256', (string) ($_POST['code_verifier'] ?? ''), true));

		if (
			!\is_array($asked)
			|| FAKE_IDP_CLIENT_ID !== ($_POST['client_id'] ?? null)
			|| FAKE_IDP_CLIENT_SECRET !== ($_POST['client_secret'] ?? null)
			|| ($asked['redirect_uri'] ?? null) !== ($_POST['redirect_uri'] ?? null)
			|| !\hash_equals((string) ($asked['code_challenge'] ?? ''), $challenge)
		) {
			$answer(400, ['error' => 'invalid_grant']);

			break;
		}

		$identity = \is_array($asked['identity'] ?? null) ? $asked['identity'] : ['sub' => 'nobody'];

		$answer(200, [
			'access_token' => 'at-' . $identity['sub'],
			'token_type'   => 'Bearer',
			'expires_in'   => 3600,
			'id_token'     => Jwt::sign([
				'iss'   => $issuer,
				'aud'   => FAKE_IDP_CLIENT_ID,
				'iat'   => \time(),
				'exp'   => \time() + 300,
				'nonce' => $asked['nonce'],
			] + $identity, $key),
		]);

		break;

	case '/userinfo':
		$answer(200, \json_decode((string) @\file_get_contents($dir . '/identity.json'), true) ?: []);

		break;

	default:
		$answer(404, ['error' => 'not_found']);
}
