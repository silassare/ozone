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

use Gobl\DBAL\Exceptions\DBALUniqueViolationException;
use Gobl\DBAL\Table;
use Gobl\DBAL\Types\TypeEnum;
use Gobl\DBAL\Types\TypeString;
use Gobl\ORM\ORM;
use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Service;
use OZONE\Core\App\Settings;
use OZONE\Core\Auth\AuthUsers;
use OZONE\Core\Auth\AuthUsersRepository;
use OZONE\Core\Auth\Enums\AuthenticationMethodScheme;
use OZONE\Core\Auth\Events\AuthUserSignedUp;
use OZONE\Core\Auth\Identity\Enums\IdentityAccountMode;
use OZONE\Core\Auth\Identity\Enums\IdentityIntent;
use OZONE\Core\Auth\Identity\Enums\IdentityMatching;
use OZONE\Core\Auth\Identity\IdentityClaims;
use OZONE\Core\Auth\Identity\IdentityProviders;
use OZONE\Core\Auth\Identity\IdentityRequest;
use OZONE\Core\Auth\Identity\UserIdentities;
use OZONE\Core\Auth\Interfaces\AccountServiceInterface;
use OZONE\Core\Auth\Interfaces\AuthUserInterface;
use OZONE\Core\Auth\StatefulAuthenticationMethodStore;
use OZONE\Core\Columns\Types\TypeUrl;
use OZONE\Core\Db\OZUserIdentity;
use OZONE\Core\Exceptions\BaseException;
use OZONE\Core\Exceptions\ForbiddenException;
use OZONE\Core\Exceptions\InvalidFormException;
use OZONE\Core\Exceptions\NotFoundException;
use OZONE\Core\Exceptions\UnauthenticatedException;
use OZONE\Core\Exceptions\UnauthorizedException;
use OZONE\Core\Forms\Form;
use OZONE\Core\Forms\FormData;
use OZONE\Core\Http\RedirectPolicy;
use OZONE\Core\Http\Response;
use OZONE\Core\REST\ApiDoc;
use OZONE\Core\Router\Rates\IPRateLimit;
use OZONE\Core\Router\RouteInfo;
use OZONE\Core\Router\Router;
use Throwable;

/**
 * Signing in with an external identity: Google, GitHub, Apple, an OpenID Connect provider
 * (`oz.auth.identity.providers`).
 *
 * A browser flow. `start` sends the browser to the provider with a flow kept in its session; the
 * provider sends it back to `callback`, which checks the answer against that flow, finds, links or
 * makes the account (`oz.auth.identity`), and sends the browser on to the `next` the flow was
 * started with. What came of it waits in the session for the page there to read once, from
 * `result`, in the envelope every answer has: nothing of it travels in an address.
 *
 * Signing in goes through what a password sign-in goes through once the user is known
 * ({@see AuthUsers::logUserIn()}), two-step sign-in included: `result` then answers
 * `OZ_2FA_REQUIRED`, as `/login` would. What the provider says of how the person signed in there
 * never stands for OZone's own second step.
 */
final class IdentitySignIn extends Service implements AccountServiceInterface
{
	public const string ROUTE_PROVIDERS = 'oz:identity.providers';
	public const string ROUTE_START     = 'oz:identity.start';
	public const string ROUTE_CALLBACK  = 'oz:identity.callback';
	public const string ROUTE_RESULT    = 'oz:identity.result';
	public const string ROUTE_SIGN_UP   = 'oz:identity.sign-up';
	public const string ROUTE_LINK      = 'oz:identity.link';
	public const string ROUTE_LIST      = 'oz:identities.list';
	public const string ROUTE_DELETE    = 'oz:identities.delete';

	public const string FIELD_NEXT           = 'next';
	public const string FIELD_INTENT         = 'intent';
	public const string FIELD_IDENTITY_TOKEN = 'identity_token';

	/** Where the flow waits, in the session's store, from `start` to `callback`. */
	private const string FLOW_KEY = 'oz.identity.flow';

	/** Where what came of a flow waits, until `result` reads it. */
	private const string RESULT_KEY = 'oz.identity.result';

	/** Where an identity making an account waits, until `sign-up` completes it. */
	private const string PENDING_KEY = 'oz.identity.pending';

	/** The members of the callback a provider may send beside its code and state. */
	private const array CALLBACK_EXTRAS = ['user'];

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$limit = static fn (RouteInfo $ri) => new IPRateLimit(
			$ri,
			(int) Settings::get('oz.auth', 'OZ_AUTH_LOGIN_IP_RATE'),
			(int) Settings::get('oz.auth', 'OZ_AUTH_LOGIN_IP_INTERVAL')
		);

		$router->group('/auth/identity', static function (Router $router) use ($limit): void {
			$router->get('/providers', static fn (RouteInfo $ri) => new self($ri)->providers())
				->name(self::ROUTE_PROVIDERS);

			$router->get('/result', static fn (RouteInfo $ri) => new self($ri)->result($ri))
				->name(self::ROUTE_RESULT);

			$router->post('/sign-up', static fn (RouteInfo $ri) => new self($ri)->signUp($ri))
				->name(self::ROUTE_SIGN_UP)
				->form(self::signUpForm(...))
				->rateLimit($limit);

			$router->post('/link', static fn (RouteInfo $ri) => new self($ri)->linkPending($ri))
				->name(self::ROUTE_LINK)
				->form(self::linkForm(...));

			$router->get('/:provider/start', static fn (RouteInfo $ri) => new self($ri)->start($ri))
				->name(self::ROUTE_START)
				->param('provider', '[a-zA-Z0-9_-]+')
				->form(self::startForm(...))
				->rateLimit($limit);

			$router->get('/:provider/callback', static fn (RouteInfo $ri) => new self($ri)->callback($ri))
				->name(self::ROUTE_CALLBACK)
				->param('provider', '[a-zA-Z0-9_-]+')
				->rateLimit($limit);

			// A provider posting its answer (Apple, when the name or the email is asked for) posts it
			// from its own site: a session cookie kept to its own site (`SameSite=Lax`) is not sent,
			// so the answer is handed on, unread, to the GET route, which the browser reaches with it.
			// Handing on changes nothing, and the flow's state is checked there: no CSRF token is
			// asked, which a provider could not send.
			$router->post('/:provider/callback', static fn (RouteInfo $ri) => new self($ri)->handOn($ri))
				->param('provider', '[a-zA-Z0-9_-]+')
				->withoutCSRF();
		})->withAuthentication(AuthenticationMethodScheme::SESSION);

		$router->group('/auth/identities', static function (Router $router): void {
			$router->get('', static fn (RouteInfo $ri) => new self($ri)->list($ri))
				->name(self::ROUTE_LIST);

			$router->post('/:id/delete', static fn (RouteInfo $ri) => new self($ri)->delete($ri))
				->name(self::ROUTE_DELETE)
				->param('id', '\d+');
		});
	}

	/**
	 * `next`, where the browser goes once the provider answered: a local path, this host, or a host
	 * the redirect policy allows (`OZ_REDIRECT_ALLOWED_HOSTS`); `intent`, `sign-in` or `link`; and
	 * the auth user type, the default one when none is named.
	 */
	public static function startForm(RouteInfo $ri): Form
	{
		$policy = RedirectPolicy::fromContext($ri->getContext());

		$form = new Form();
		$form->field(self::FIELD_NEXT)
			->type(new TypeUrl()->allowAbsolutePath()->allowedHosts($policy->hosts()))
			->required();
		$form->field(self::FIELD_INTENT)
			->type(new TypeEnum(IdentityIntent::class)->nullable());
		$form->field(AuthUsers::FIELD_AUTH_USER_TYPE)
			->type(new TypeString(1, 60)->nullable());

		return $form;
	}

	/**
	 * What an account made from an identity is still asked: the columns of its type's sign-up form
	 * but the password, which it never has, and the email address, when the provider verified it.
	 */
	public static function signUpForm(RouteInfo $ri): Form
	{
		$pending = self::pending($ri->getContext());
		$table   = null === $pending ? null : SignUp::signUpTable($pending['user_type']);

		return null === $table || null === $pending ? new Form() : self::accountForm($table, $pending['claims']);
	}

	public static function linkForm(): Form
	{
		$form = new Form();
		$form->field(self::FIELD_IDENTITY_TOKEN)
			->type(new TypeString(1, 4096))
			->required();

		return $form;
	}

	#[Override]
	public static function apiDoc(ApiDoc $doc): void
	{
		$tag = $doc->addTag('Auth', 'Authentication endpoints.');

		foreach (
			[
				[self::ROUTE_PROVIDERS, 'GET', 'Identity providers', 'The providers a person may sign in with: name and label.'],
				[self::ROUTE_START, 'GET', 'Sign in with a provider', 'Sends the browser to the provider; it comes back to `next`.'],
				[self::ROUTE_CALLBACK, 'GET', 'Provider callback', 'Where the provider sends the browser back; it goes on to `next`.'],
				[self::ROUTE_RESULT, 'GET', 'Identity sign-in result', 'What came of the last flow, answered once.'],
				[self::ROUTE_SIGN_UP, 'POST', 'Complete an account', 'What an account made from an identity still needs.'],
				[self::ROUTE_LINK, 'POST', 'Link a proven identity', 'Links the identity a flow left to prove to the signed-in account.'],
				[self::ROUTE_LIST, 'GET', 'My identities', 'The signed-in user\'s linked identities.'],
				[self::ROUTE_DELETE, 'POST', 'Unlink an identity', 'Refused when it is the account\'s last way in.'],
			] as [$route, $method, $summary, $description]
		) {
			$doc->addOperationFromRoute($route, $method, $summary, [$doc->success([])], [
				'tags'        => [$tag->name],
				'operationId' => 'Auth.' . \str_replace(['oz:', '.', '-'], ['', '_', '_'], $route),
				'description' => $description,
			]);
		}
	}

	private function providers(): Response
	{
		$this->json()->setDone()->setData(['items' => IdentityProviders::offered()]);

		return $this->respond();
	}

	private function start(RouteInfo $ri): Response
	{
		// It changes the flow kept in the session.
		$ri->refuseHead();

		$context  = $ri->getContext();
		$provider = IdentityProviders::get((string) $ri->param('provider'));
		$intent   = $ri->getCleanFormField(self::FIELD_INTENT);
		$intent   = $intent instanceof IdentityIntent ? $intent : IdentityIntent::tryFrom(\is_string($intent) ? $intent : '');
		$intent ??= IdentityIntent::SIGN_IN;
		$type     = $ri->getCleanFormField(AuthUsers::FIELD_AUTH_USER_TYPE);
		$type     = \is_string($type) && '' !== $type ? $type : AuthUsersRepository::defaultType();

		if (null === AuthUsers::repositoryClass($type)) {
			throw new InvalidFormException('OZ_ERROR_USER_TYPE_NOT_ALLOWED', ['field' => AuthUsers::FIELD_AUTH_USER_TYPE]);
		}

		if (IdentityIntent::LINK === $intent && !$context->hasAuthenticatedUser()) {
			throw new UnauthenticatedException();
		}

		$flow = IdentityRequest::start(
			$provider->getName(),
			(string) $context->buildRouteUri(self::ROUTE_CALLBACK, ['provider' => $provider->getName()]),
			$intent,
			$type,
			(string) $ri->getCleanFormField(self::FIELD_NEXT),
			self::lifetime()
		);

		self::store($context)->set(self::FLOW_KEY, $flow->toArray());

		// To the provider's own address, from its configuration or its discovery document, never
		// from the request: the redirect policy is for addresses a request names.
		return $context->getResponse()->withRedirect($provider->authorizeUrl($flow), 302);
	}

	private function handOn(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$query   = [];

		foreach (['code', 'state', 'error', 'error_description', ...self::CALLBACK_EXTRAS] as $name) {
			$value = $ri->getUnsafeFormField($name);

			if (\is_string($value) && '' !== $value) {
				$query[$name] = $value;
			}
		}

		$to = $context->buildRouteUri(self::ROUTE_CALLBACK, ['provider' => (string) $ri->param('provider')], $query);

		return $context->getResponse()->withRedirect($to, 303);
	}

	private function callback(RouteInfo $ri): Response
	{
		// It changes the flow kept in the session.
		$ri->refuseHead();

		$context = $ri->getContext();
		$store   = self::store($context);
		$flow    = IdentityRequest::fromArray($store->get(self::FLOW_KEY));
		$state   = $ri->getUnsafeFormField('state');

		// Taken whatever the answer: a flow is answered once.
		$store->remove(self::FLOW_KEY);

		// Not this browser's flow: nothing of it is trusted, `next` included.
		if (
			null === $flow
			|| !\is_string($state)
			|| !\hash_equals($flow->state, $state)
			|| $flow->provider !== (string) $ri->param('provider')
		) {
			throw new ForbiddenException('OZ_IDENTITY_FLOW_INVALID');
		}

		try {
			if ($flow->isExpired()) {
				throw new ForbiddenException('OZ_IDENTITY_FLOW_EXPIRED');
			}

			$code = $ri->getUnsafeFormField('code');

			if (null !== $ri->getUnsafeFormField('error') || !\is_string($code) || '' === $code) {
				throw new UnauthorizedException('OZ_IDENTITY_CANCELLED');
			}

			$extras = [];

			foreach (self::CALLBACK_EXTRAS as $name) {
				$value = $ri->getUnsafeFormField($name);

				if (\is_string($value)) {
					$extras[$name] = $value;
				}
			}

			$provider = IdentityProviders::get($flow->provider);
			$tokens   = $provider->exchange($code, $flow);
			$claims   = $provider->identityOf($tokens, $flow, $extras);

			$this->conclude($context, $flow, $claims);
		} catch (Throwable $t) {
			self::keepError($context, $t);
		}

		$context->redirect($flow->next);
	}

	/**
	 * What an identity brought back does: linked to the signed-in account, signing its owner in,
	 * matched to an account by its email address, or making one.
	 */
	private function conclude(Context $context, IdentityRequest $flow, IdentityClaims $claims): void
	{
		if (IdentityIntent::LINK === $flow->intent) {
			if (!$context->hasAuthenticatedUser()) {
				throw new UnauthenticatedException();
			}

			UserIdentities::link($context, $context->auth()->user(), $claims);

			self::keepDone($context, 'OZ_IDENTITY_LINKED');

			return;
		}

		$linked = UserIdentities::find($claims->provider, $claims->subject);

		if (null !== $linked) {
			$owner = UserIdentities::ownerOf($linked);

			if (null === $owner || !$owner->isAuthUserValid()) {
				throw new ForbiddenException('OZ_IDENTITY_REFUSED');
			}

			UserIdentities::used($linked);

			$this->signIn($context, $owner);

			return;
		}

		$type   = $flow->user_type;
		$email  = $claims->verifiedEmail();
		$holder = null === $email ? null : AuthUsers::identify($type, $email, AuthUserInterface::IDENTIFIER_TYPE_EMAIL);

		if (null !== $holder) {
			match (UserIdentities::matching($type)) {
				IdentityMatching::NEVER          => throw new ForbiddenException('OZ_IDENTITY_EMAIL_TAKEN'),
				IdentityMatching::ASK            => self::keepAsk($context, $claims, $holder),
				IdentityMatching::VERIFIED_EMAIL => $this->linkAndSignIn($context, $holder, $claims),
			};

			return;
		}

		if (IdentityAccountMode::LINK === UserIdentities::accountMode($type)) {
			throw new ForbiddenException('OZ_IDENTITY_NOT_LINKED');
		}

		$table = SignUp::signUpTable($type) ?? throw new ForbiddenException('OZ_ERROR_USER_TYPE_NOT_ALLOWED');

		try {
			$data = self::accountForm($table, $claims)->validate(new FormData(self::prefill($claims)))->getData();
		} catch (InvalidFormException) {
			// The provider did not say all the type asks: the person completes it (`sign-up`).
			self::store($context)->set(self::PENDING_KEY, [
				'provider'  => $claims->provider,
				'claims'    => $claims->toClaims(),
				'user_type' => $type,
				'expire_at' => \time() + self::lifetime(),
			]);

			self::keepError($context, new UnauthorizedException('OZ_IDENTITY_SIGN_UP_INCOMPLETE', [
				'provider' => $claims->provider,
				'fields'   => self::prefill($claims),
			]));

			return;
		}

		$this->linkAndSignIn($context, self::createAccount($context, $table, $data, $claims), $claims);
	}

	private function result(RouteInfo $ri): Response
	{
		// It changes the flow kept in the session.
		$ri->refuseHead();

		$context = $ri->getContext();
		$store   = self::store($context);
		$kept    = $store->get(self::RESULT_KEY);

		$store->remove(self::RESULT_KEY);

		if (!\is_array($kept) || !\is_string($kept['message'] ?? null)) {
			throw new NotFoundException('OZ_IDENTITY_NO_RESULT');
		}

		$data = \is_array($kept['data'] ?? null) ? $kept['data'] : [];

		if (true === ($kept['done'] ?? false)) {
			$this->json()->setDone($kept['message'])->setData(
				$context->hasAuthenticatedUser() ? ['user' => $context->auth()->user()] + $data : $data
			);
		} else {
			$this->json()->setError($kept['message'])->setData($data);
			$this->setResponseStatus(\is_int($kept['status'] ?? null) ? $kept['status'] : 400);
		}

		return $this->respond();
	}

	private function signUp(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$pending = self::pending($context);
		$table   = null === $pending ? null : SignUp::signUpTable($pending['user_type']);

		if (null === $pending || null === $table) {
			throw new ForbiddenException('OZ_IDENTITY_FLOW_EXPIRED');
		}

		$claims = $pending['claims'];

		// Before the account is made: two posts of one form make one account.
		self::store($context)->remove(self::PENDING_KEY);

		if (null !== UserIdentities::find($claims->provider, $claims->subject)) {
			throw new ForbiddenException('OZ_IDENTITY_LINKED_ELSEWHERE');
		}

		$user = self::createAccount($context, $table, $ri->getCleanFormData()->getData(), $claims);

		UserIdentities::link($context, $user, $claims);

		$users = $context->getAuthUsers();

		$users->logUserOut();
		$users->logUserIn($user);

		$this->json()->setDone('OZ_USER_SIGN_UP_SUCCESS')->setData($user);

		return $this->respond();
	}

	private function linkPending(RouteInfo $ri): Response
	{
		$context = $ri->getContext();
		$user    = $context->auth()->user();
		$claims  = UserIdentities::readPendingToken((string) $ri->getCleanFormField(self::FIELD_IDENTITY_TOKEN), $user);

		if (null === $claims) {
			throw new ForbiddenException('OZ_IDENTITY_REFUSED');
		}

		UserIdentities::link($context, $user, $claims);

		$this->json()->setDone('OZ_IDENTITY_LINKED');

		return $this->respond();
	}

	private function list(RouteInfo $ri): Response
	{
		$items = \array_map(
			static fn (OZUserIdentity $identity): array => [
				'id'           => (string) $identity->getID(),
				'provider'     => $identity->getProvider(),
				'email'        => $identity->getEmail(),
				'created_at'   => $identity->getCreatedAT(),
				'last_used_at' => $identity->getLastUsedAT(),
			],
			UserIdentities::of($ri->getContext()->auth()->user())
		);

		$this->json()->setDone()->setData(['items' => $items]);

		return $this->respond();
	}

	private function delete(RouteInfo $ri): Response
	{
		$context = $ri->getContext();

		UserIdentities::unlink($context, $context->auth()->user(), (string) $ri->param('id'));

		$this->json()->setDone('OZ_IDENTITY_UNLINKED');

		return $this->respond();
	}

	private function linkAndSignIn(Context $context, AuthUserInterface $user, IdentityClaims $claims): void
	{
		if (!$user->isAuthUserValid()) {
			throw new ForbiddenException('OZ_IDENTITY_REFUSED');
		}

		UserIdentities::link($context, $user, $claims);

		$this->signIn($context, $user);
	}

	/**
	 * Signs a user in as a password would, then notes it for `result`. Two-step sign-in, when the
	 * user has it on, interrupts here: its refusal is what `result` answers.
	 */
	private function signIn(Context $context, AuthUserInterface $user): void
	{
		$users = $context->getAuthUsers();

		$users->logUserOut();
		$users->logUserIn($user);

		self::keepDone($context, 'OZ_USER_SIGN_IN_DONE');
	}

	/**
	 * The form an account made from an identity is validated with.
	 */
	private static function accountForm(Table $table, IdentityClaims $claims): Form
	{
		$skip = ['pass'];

		if (null !== $claims->verifiedEmail()) {
			$skip[] = AuthUserInterface::IDENTIFIER_TYPE_EMAIL;
		}

		$columns = [];

		foreach (Form::tableFieldColumns($table) as $column) {
			if (!\in_array($column->getName(), $skip, true)) {
				$columns[] = $column->getName();
			}
		}

		return Form::fromTable($table, $columns);
	}

	/**
	 * What the provider said that an account's form asks for, by its fields' names.
	 *
	 * @return array<string, string>
	 */
	private static function prefill(IdentityClaims $claims): array
	{
		return \array_filter([
			'display_name' => $claims->name,
			'first_name'   => $claims->given_name,
			'last_name'    => $claims->family_name,
		], static fn (?string $value): bool => null !== $value);
	}

	/**
	 * Makes an account of a type, the email address the provider verified set, without a password:
	 * a sign-up, whose event it dispatches, proved by the provider when it verified the address.
	 *
	 * @param array<array-key, mixed> $form the fields, by the columns' names
	 */
	private static function createAccount(Context $context, Table $table, array $form, IdentityClaims $claims): AuthUserInterface
	{
		$form = \array_filter($form, static fn ($value): bool => null !== $value);

		unset($form['pass']);

		$email = $claims->verifiedEmail();

		if (null !== $email) {
			$form[AuthUserInterface::IDENTIFIER_TYPE_EMAIL] = $email;
		}

		$data = ORM::formByFullNames($table, $form);

		try {
			/** @var AuthUserInterface $user */
			$user = ORM::ctrl($table)->addItem($data);
		} catch (DBALUniqueViolationException $e) {
			throw SignUp::takenField($e, $data) ?? $e;
		}

		new AuthUserSignedUp(
			$context,
			AuthUsers::selector($user),
			null === $email ? null : AuthUserSignedUp::PROVED_BY_IDENTITY . $claims->provider
		)->dispatch();

		return $user;
	}

	/**
	 * The identity an account is being made from, while it is still good.
	 *
	 * @return null|array{claims: IdentityClaims, user_type: string}
	 */
	private static function pending(Context $context): ?array
	{
		if (!$context->hasStatefulAuth()) {
			return null;
		}

		$kept = self::store($context)->get(self::PENDING_KEY);

		if (
			!\is_array($kept)
			|| !\is_string($kept['provider'] ?? null)
			|| !\is_array($kept['claims'] ?? null)
			|| !\is_string($kept['user_type'] ?? null)
			|| !\is_int($kept['expire_at'] ?? null) || $kept['expire_at'] < \time()
		) {
			return null;
		}

		try {
			$claims = IdentityClaims::fromClaims($kept['provider'], $kept['claims']);
		} catch (Throwable) {
			return null;
		}

		return ['claims' => $claims, 'user_type' => $kept['user_type']];
	}

	/**
	 * An identity matched an account by its email address: the person proves the account is theirs
	 * by signing in to it, then links it with the token this leaves them (`link`).
	 */
	private static function keepAsk(Context $context, IdentityClaims $claims, AuthUserInterface $holder): void
	{
		self::keepError($context, new UnauthorizedException('OZ_IDENTITY_PROVE_ACCOUNT', [
			'provider'                 => $claims->provider,
			'email'                    => $claims->email,
			self::FIELD_IDENTITY_TOKEN => UserIdentities::pendingToken($claims, $holder, self::lifetime()),
		]));
	}

	/**
	 * @param array<string, mixed> $data
	 */
	private static function keepDone(Context $context, string $message, array $data = []): void
	{
		self::store($context)->set(self::RESULT_KEY, ['done' => true, 'message' => $message, 'data' => $data]);
	}

	/**
	 * Keeps a failure as `result` answers it: what OZone says to clients as it says it, and anything
	 * else logged and answered as a failure of the provider or of the flow, what it says kept from
	 * the client.
	 */
	private static function keepError(Context $context, Throwable $t): void
	{
		if ($t instanceof BaseException) {
			$kept = ['message' => $t->getMessage(), 'data' => $t->getData(), 'status' => $t->getHTTPStatusCode()];
		} else {
			oz_logger($t);

			$message = $t->getMessage();
			$kept    = match ($message) {
				'OZ_IDENTITY_REFUSED', 'OZ_IDENTITY_PROVIDER_REFUSED' => ['message' => $message, 'status' => 403],
				'OZ_IDENTITY_PROVIDER_UNREACHABLE'                    => ['message' => $message, 'status' => 502],
				default                                               => ['message' => 'OZ_IDENTITY_FAILED', 'status' => 500],
			};
			$kept['data'] = [];
		}

		self::store($context)->set(self::RESULT_KEY, ['done' => false] + $kept);
	}

	private static function lifetime(): int
	{
		return (int) Settings::get(UserIdentities::SETTINGS, 'OZ_IDENTITY_FLOW_LIFETIME', 600);
	}

	/**
	 * The session's store, read again on each use: signing in starts a new session.
	 */
	private static function store(Context $context): StatefulAuthenticationMethodStore
	{
		return $context->requireStatefulAuth()->store();
	}
}
