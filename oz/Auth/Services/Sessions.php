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

namespace OZONE\Core\Auth\Services;

use Override;
use OZONE\Core\App\Keys;
use OZONE\Core\App\Service;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use OZONE\Core\Auth\Interfaces\AuthenticationMethodStatefulInterface;
use OZONE\Core\Db\OZSession;
use OZONE\Core\Db\OZSessionsQuery;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Http\Response;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use OZONE\Core\Sessions\UserAgentLabel;

/**
 * The signed-in user's own sessions: listed, and ended one by one or all but this one.
 *
 * A session's id is the credential its cookie carries, so it never leaves the server: each is
 * named by a `ref`, a keyed hash of its id that means nothing anywhere else. Ending one signs its
 * owner out of it, as {@see AuthUsers::forceUserLogoutOnAllActiveSessions()} does for all of them;
 * the one this request runs in is ended by signing out, never here.
 */
final class Sessions extends Service implements AccountServiceInterface
{
	public const string ROUTE_LIST       = 'oz:sessions.list';
	public const string ROUTE_END        = 'oz:sessions.end';
	public const string ROUTE_END_OTHERS = 'oz:sessions.end-others';

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->group('/sessions', static function (Router $router): void {
			$router->get('', static fn (RouteInfo $ri) => new self($ri)->list($ri))
				->name(self::ROUTE_LIST);

			$router->post('/others/end', static fn (RouteInfo $ri) => new self($ri)->endOthers($ri))
				->name(self::ROUTE_END_OTHERS);

			$router->post('/:ref/end', static fn (RouteInfo $ri) => new self($ri)->end($ri))
				->name(self::ROUTE_END)
				->param('ref', '[a-f0-9]{64}');
		});
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Auth', 'Authentication endpoints.');

		foreach (
			[
				[self::ROUTE_LIST, 'GET', 'My sessions', 'The signed-in user\'s open sessions.'],
				[self::ROUTE_END, 'POST', 'End a session', 'Signs the user out of one of their other sessions.'],
				[self::ROUTE_END_OTHERS, 'POST', 'End my other sessions', 'Every session but this one.'],
			] as [$route, $method, $summary, $description]
		) {
			$doc->addOperationFromRoute($route, $method, $summary, [$doc->success([])], [
				'tags'        => [$tag->name],
				'operationId' => 'Auth.' . \str_replace(['oz:', '.', '-'], ['', '_', '_'], $route),
				'description' => $description,
			]);
		}
	}

	/**
	 * A session's name outside the server: a keyed hash of its id.
	 */
	public static function ref(string $session_id): string
	{
		return \hash_hmac('sha256', $session_id, self::key());
	}

	private function list(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$current = self::current($ri);
		$items   = [];

		$sessions = AuthUsers::getUserActiveSessions($context->auth()->user());

		\usort(
			$sessions,
			static fn (OZSession $a, OZSession $b): int => (int) $b->getLastSeenAT() <=> (int) $a->getLastSeenAT()
		);

		foreach ($sessions as $session) {
			$label = UserAgentLabel::of($session->getUserAgent());

			$items[] = [
				'ref'          => self::ref($session->getID()),
				'current'      => $session->getID() === $current,
				'browser'      => $label['browser'],
				'os'           => $label['os'],
				'ip'           => $session->getIP(),
				'created_at'   => $session->getCreatedAT(),
				'last_seen_at' => $session->getLastSeenAT(),
			];
		}

		$this->json()->setDone()->setData(['items' => $items]);

		return $this->respond();
	}

	private function end(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$ref     = (string) $ri->param('ref');
		$current = self::current($ri);

		foreach (AuthUsers::getUserActiveSessions($context->auth()->user()) as $session) {
			if ($session->getID() !== $current && \hash_equals(self::ref($session->getID()), $ref)) {
				self::signOut($session);

				$this->json()->setDone('OZ_SESSION_ENDED');

				return $this->respond();
			}
		}

		throw new NotFoundException('OZ_SESSION_UNKNOWN');
	}

	private function endOthers(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$current = self::current($ri);

		foreach (AuthUsers::getUserActiveSessions($context->auth()->user()) as $session) {
			if ($session->getID() !== $current) {
				self::signOut($session);
			}
		}

		$this->json()->setDone('OZ_SESSIONS_ENDED');

		return $this->respond();
	}

	/**
	 * Signs a session's owner out of it: the session stays, owned by nobody, as a sign-out leaves
	 * one.
	 */
	private static function signOut(OZSession $session): void
	{
		new OZSessionsQuery()
			->whereIdIs($session->getID())
			->update([OZSession::COL_OWNER_ID => null, OZSession::COL_OWNER_TYPE => null])
			->execute();
	}

	/**
	 * The id of the session this request runs in, or null when it runs in none (a bearer token,
	 * an API key).
	 */
	private static function current(RouteInfo $ri): ?string
	{
		$auth = $ri->getContext()->auth();

		return $auth instanceof AuthenticationMethodStatefulInterface ? $auth->stateID() : null;
	}

	/**
	 * The key a ref is made with: the application's secret, so a ref cannot be computed from an id
	 * by anyone who does not hold it.
	 */
	private static function key(): string
	{
		return Keys::secret();
	}
}
