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

namespace OZONE\Core\Lang;

use Override;
use OZONE\Core\App\Context;
use OZONE\Core\App\Settings;
use OZONE\Core\FS\FS;
use OZONE\Core\Hooks\Interfaces\BootHookReceiverInterface;
use OZONE\Core\Lang\Message\MessageNode;
use OZONE\Core\Lang\Message\MessageParser;
use OZONE\Core\Lang\Message\MessageRenderer;
use OZONE\Core\Lang\Message\MessageSyntaxException;
use OZONE\Core\Lang\Message\PluralRules;
use OZONE\Core\Plugins\Plugins;
use OZONE\Core\Router\Events\RouteBeforeRun;
use OZONE\Core\Router\Interfaces\RouteProviderInterface;
use OZONE\Core\Router\Router;
use PHPUtils\Events\Event;

/**
 * Class Polyglot.
 */
final class Polyglot implements BootHookReceiverInterface, RouteProviderInterface
{
	public const string ROUTE_LANG_PARAM         = 'lang';
	public const string ROUTE_LANG_PARAM_PATTERN = '[a-z]{1,8}(-[a-z]{1,8})?';

	public const string CLIENT_LANG_SESSION_KEY = 'oz.polyglot.favorite';

	public const string ACCEPT_LANGUAGE_REG = '~([a-z]{1,8}(-[a-z]{1,8})?)\s*(;\s*q\s*=\s*(1|0\.\d+))?~i';

	public const string LANG_KEY_REG = '~^[A-Z][A-Z0-9_.]+$~';

	/**
	 * The languages written right to left, by their primary subtag.
	 */
	public const array RTL_LANGUAGES = ['ar', 'arc', 'ckb', 'dv', 'fa', 'he', 'ks', 'ps', 'sd', 'ug', 'ur', 'yi'];

	private static array $filters = [];

	/**
	 * Declare a filter.
	 *
	 * When used, the filter receives the `value` it is applied to, the `lang` of the translation,
	 * then the arguments the text gives it (`{price | money: "XOF"}` passes `"XOF"`). A filter of the
	 * same name as a built-in one (`upper`, `lower`, `capitalize`, `number`) is used instead of it.
	 * A client translating the catalogs must implement it too (`oz lang export` lists the names).
	 */
	public static function declareFilter(string $name, callable $filter): void
	{
		self::$filters[$name] = $filter;
	}

	/**
	 * The names of the translation filters declared ({@see self::declareFilter()}), which a client
	 * translating the catalogs itself must implement too.
	 *
	 * @return list<string>
	 */
	public static function getFilterNames(): array
	{
		return \array_keys(self::$filters);
	}

	/**
	 * What a client needs to translate the keys the API sends, since the API never translates them:
	 * the catalog of every enabled language as {@see self::translate()} reads it (OZone's, the
	 * plugins' and the project's merged by {@see Settings}), the default language a missing text falls
	 * back to, and the filters the texts may use.
	 *
	 * The texts are as written: `{var}`, `{var | filter}` and `{{KEY}}` are for the client to resolve.
	 * A language enabled without a catalog has an empty one, and every text falls back to the default.
	 *
	 * With `$origins`, for a tool that edits the catalogs rather than a client that reads them: where
	 * each text of each language comes from -- `ozone`, a plugin's package name (`vendor/name`), or
	 * `project` -- the source that gave it last, which is the one that answers; and the keys a source
	 * has locked, which no later source and no write may change. Left out otherwise, as a page has no
	 * use for them.
	 *
	 * @return array{
	 *  default: string,
	 *  languages: list<string>,
	 *  catalogs: array<string, array<string, mixed>>,
	 *  filters: list<string>,
	 *  errors: list<array{lang: string, key: string, reason: string, offset: int}>,
	 *  origins?: array<string, array<string, string>>,
	 *  locked?: array<string, list<string>>
	 * }
	 */
	public static function exportCatalogs(bool $origins = false): array
	{
		$languages = \array_keys(self::getEnabledLanguages());
		$catalogs  = [];

		foreach ($languages as $lang) {
			$group           = 'lang/oz.' . $lang;
			$catalogs[$lang] = Settings::has($group) ? Settings::load($group) : [];
		}

		$export = [
			'default'   => self::getDefaultLanguage(),
			'languages' => $languages,
			'catalogs'  => $catalogs,
			'filters'   => self::getFilterNames(),
			'errors'    => self::checkCatalogs($catalogs)['errors'],
		];

		if ($origins) {
			$export['origins'] = [];
			$export['locked']  = [];

			foreach ($languages as $lang) {
				$group                    = 'lang/oz.' . $lang;
				$held                     = Settings::has($group);
				$export['origins'][$lang] = $held ? self::originsOf($group) : [];
				$export['locked'][$lang]  = $held ? Settings::lockedKeys($group) : [];
			}
		}

		return $export;
	}

	/**
	 * Where each text of a catalog group comes from: the last source giving it, named `ozone`, a
	 * plugin's package name, or `project`.
	 *
	 * @return array<string, string>
	 */
	private static function originsOf(string $group): array
	{
		$sources = Settings::getSources();
		$fs      = FS::fromRoot();
		$plugins = [];

		foreach (Plugins::bootOrder(Settings::load('oz.plugins')) as $plugin) {
			$dir = $plugin->getSettingsSource();

			if (null !== $dir) {
				$plugins[$fs->resolve($dir)] = $plugin->getPackageName();
			}
		}

		$internal = \array_flip($sources->getInternalSources());
		$project  = \array_flip($sources->getProjectSources());
		$origins  = [];

		foreach (Settings::layersOf($group) as $layer) {
			$source = $layer['source'];
			$origin = isset($internal[$source])
				? 'ozone'
				: (isset($project[$source]) ? 'project' : ($plugins[$source] ?? 'project'));

			foreach (\array_keys(self::textsOf($layer['values'])) as $key) {
				$origins[$key] = $origin;
			}
		}

		// A source that replaces a key drops what the ones before gave under it: only what answers.
		return \array_intersect_key($origins, self::textsOf(Settings::load($group)));
	}

	/**
	 * Reads every text of the given catalogs (those of the enabled languages by default): the ones
	 * that do not follow the message syntax, and whether any relies on a plural category (`one`,
	 * `few`, ...), which only ext-intl answers on the server.
	 *
	 * @param null|array<string, array<string, mixed>> $catalogs by language
	 *
	 * @return array{
	 *  errors: list<array{lang: string, key: string, reason: string, offset: int}>,
	 *  categories: bool
	 * }
	 */
	public static function checkCatalogs(?array $catalogs = null): array
	{
		$catalogs ??= self::exportCatalogs()['catalogs'];
		$errors     = [];
		$categories = false;

		foreach ($catalogs as $lang => $catalog) {
			foreach (self::textsOf($catalog) as $key => $text) {
				try {
					$categories = $categories || self::usesCategories(MessageParser::parse($text));
				} catch (MessageSyntaxException $e) {
					$errors[] = [
						'lang'   => (string) $lang,
						'key'    => $key,
						'reason' => $e->getMessage(),
						'offset' => $e->offset,
					];
				}
			}
		}

		return ['errors' => $errors, 'categories' => $categories];
	}

	/**
	 * Gets language to use.
	 */
	public static function getLanguage(?Context $context = null): string
	{
		if ($context) {
			// What the request itself said -- a `{lang}` route parameter above all -- before
			// anything remembered: the URL says which language to answer in, and it says so again
			// on the next request. A visitor whose stored choice is one language still gets the
			// language the link they followed names.
			$request_lang = $context->getLanguage();

			if (!empty($request_lang)) {
				return $request_lang;
			}

			$store = $context->authStore();

			$user_lang = $store?->get(self::CLIENT_LANG_SESSION_KEY);

			if (!empty($user_lang)) {
				return $user_lang;
			}

			$accept_language = $context->getRequest()
				->getHeaderLine('HTTP_ACCEPT_LANGUAGE');
			$browser         = self::parseBrowserLanguage($accept_language);

			// Not stored: the browser sends it with every request, and writing it would give every
			// anonymous visitor a session. Only a choice (setUserLanguage()) is kept.
			if (!empty($browser['advice'])) {
				return $browser['advice'];
			}
		}

		return self::getDefaultLanguage();
	}

	/**
	 * The language this request answers in, for this request only: false when it is not enabled.
	 *
	 * What a `{lang}` route parameter gives. Nothing is stored, and that is the point: the path says
	 * which language to answer in completely and says it again on the next request, so remembering
	 * it buys nothing and costs a session for every anonymous visitor -- two cookies, a row per page
	 * view, and a response carrying `Set-Cookie`, which no shared cache may store. A visitor who
	 * *chose* a language, in a switcher, is {@see self::setUserLanguage()}.
	 */
	public static function useLanguage(Context $context, string $lang): bool
	{
		$list = self::getEnabledLanguages();

		if (isset($list[$lang])) {
			$context->setLanguage($lang);

			return true;
		}

		return false;
	}

	/**
	 * Sets user preferred language: a choice, kept for the sessions to come.
	 *
	 * For a visitor who picked a language rather than followed a link that names one -- a switcher,
	 * a profile setting. It keeps the session, which is what makes the choice outlive the request,
	 * so a route that merely carries the language in its path must use {@see self::useLanguage()}
	 * instead.
	 */
	public static function setUserLanguage(Context $context, string $lang): bool
	{
		if (!self::useLanguage($context, $lang)) {
			return false;
		}

		$context->authStore()
			?->set(self::CLIENT_LANG_SESSION_KEY, $lang);

		return true;
	}

	/**
	 * Translate lang key to human readable text.
	 *
	 * when the lang key is invalid the supplied key is simply returned
	 *
	 * ```php
	 * $data = ["name" => "Dig Ma", "age" => 18 ];
	 *
	 * Polyglot::translate('MY_LANG_KEY', $data);
	 * Polyglot::translate('group.based.LANG_KEY', $data);
	 * Polyglot::translate('MY_LANG_KEY', $data, 'fr');
	 * ```
	 *
	 * @param string       $key     the human readable text key
	 * @param null|array   $inject  data to use for replacement
	 * @param null|string  $lang    use a specific lang
	 * @param null|Context $context the context
	 *
	 * @return string human readable text or null if none found
	 */
	public static function translate(
		string $key,
		?array $inject = null,
		?string $lang = null,
		?Context $context = null
	): string {
		if (!self::isLangKey($key)) {
			return $key;
		}

		if (null === $lang) {
			$lang = self::getLanguage($context);
		}

		return self::parseText($key, $inject ?? [], $lang);
	}

	/**
	 * Translates a key into HTML: the text is kept as it is, HTML included, and every value is
	 * escaped, so a value never becomes markup. What is not a key is escaped whole.
	 *
	 * ```php
	 * // 'WELCOME' => 'Hello <b>{name}</b>.'
	 * Polyglot::translateHtml('WELCOME', ['name' => '<i>Ann</i>']); // Hello <b>&lt;i&gt;Ann&lt;/i&gt;</b>.
	 * ```
	 *
	 * @param string       $key     the human readable text key
	 * @param null|array   $inject  data to use for replacement
	 * @param null|string  $lang    use a specific lang
	 * @param null|Context $context the context
	 */
	public static function translateHtml(
		string $key,
		?array $inject = null,
		?string $lang = null,
		?Context $context = null
	): string {
		if (!self::isLangKey($key)) {
			return MessageRenderer::escape($key);
		}

		if (null === $lang) {
			$lang = self::getLanguage($context);
		}

		return self::parseText($key, $inject ?? [], $lang, true);
	}

	/**
	 * Checks if we have a valid lang key.
	 *
	 * @param string $key the key to check
	 */
	public static function isLangKey(string $key): bool
	{
		return (bool) \preg_match(self::LANG_KEY_REG, $key);
	}

	/**
	 * Whether a language's catalog (the default language's by default) holds a text for a key.
	 *
	 * A group of keys is not a text: `ENTITY.USER` holds the texts under it and is none itself.
	 */
	public static function hasText(string $key, ?string $lang = null): bool
	{
		return \is_string(self::catalogText($lang ?? self::getDefaultLanguage(), $key));
	}

	/**
	 * Gets available languages list or check if a given one is defined.
	 */
	public static function getAvailableLanguages(): array
	{
		return Settings::load('lang/oz.lang.list');
	}

	/**
	 * Gets the default language.
	 */
	public static function getDefaultLanguage(): string
	{
		return Settings::get('lang/oz.lang.list', 'default');
	}

	/**
	 * Which way a language is written: `rtl` or `ltr`, for a page's `dir`.
	 */
	public static function direction(string $lang): string
	{
		$primary = \strtolower(\explode('-', $lang)[0]);

		return \in_array($primary, self::RTL_LANGUAGES, true) ? 'rtl' : 'ltr';
	}

	/**
	 * Gets enabled languages list from available languages.
	 */
	public static function getEnabledLanguages(): array
	{
		$list   = self::getAvailableLanguages();
		$result = [];

		foreach ($list as $lang => $value) {
			if (true !== $value) {
				continue;
			}

			$result[$lang] = true;
		}

		return $result;
	}

	/**
	 * Every language the list names, switched on or off, in its order: what a tool that edits the
	 * list shows. Each says whether it is enabled, whether it is the default, which way it is
	 * written, and whether a catalog of any source holds its texts -- a language without one shows
	 * the default's words for every text.
	 *
	 * @return list<array{lang: string, enabled: bool, default: bool, dir: string, catalog: bool}>
	 */
	public static function listLanguages(): array
	{
		$default = self::getDefaultLanguage();
		$out     = [];

		foreach (self::getAvailableLanguages() as $lang => $value) {
			$lang = (string) $lang;

			if ('default' === $lang) {
				continue;
			}

			$out[] = [
				'lang'    => $lang,
				'enabled' => true === $value,
				'default' => $lang === $default,
				'dir'     => self::direction($lang),
				'catalog' => Settings::has('lang/oz.' . $lang),
			];
		}

		return $out;
	}

	/**
	 * Parse user browser 'Accept-Language' header and advice
	 * for the best to use according to available languages.
	 *
	 * @param null|array<string, true> $enabled_languages the enabled ones by default
	 */
	public static function parseBrowserLanguage(
		?string $http_accept_language = null,
		?array $enabled_languages = null
	): array {
		$browser_languages = [];
		$enabled_languages ??= self::getEnabledLanguages();
		$advice            = null;

		if (!empty($http_accept_language)) {
			// break up string into pieces (languages and q factors)
			\preg_match_all(self::ACCEPT_LANGUAGE_REG, $http_accept_language, $lang_parse);

			if (\count($lang_parse[1])) {
				// creates a list like "en" => 0.8
				$browser_languages = \array_combine($lang_parse[1], $lang_parse[4]);

				// sets default to 1 for any without q factor
				foreach ($browser_languages as $lang => $q) {
					if ('' !== $q) {
						continue;
					}

					$browser_languages[$lang] = 1;
				}

				// sort list based on value
				\arsort($browser_languages, \SORT_NUMERIC);
			}
		}

		if (\count($browser_languages) && \count($enabled_languages)) {
			// look through sorted list and use first one that matches our languages
			foreach (\array_keys($browser_languages) as $lang) {
				// user language is available
				if (isset($enabled_languages[$lang])) {
					$advice = $lang;

					break;
				}

				// for 'fr-bj' choose 'fr' if available
				$lang_group = self::getLanguageGroup($lang);

				if ($lang_group !== $lang && isset($enabled_languages[$lang_group])) {
					$advice = $lang_group;

					break;
				}
			}

			// none found : let's search for available according to language group
			if (null === $advice) {
				$browser_languages_groups = self::sortLanguagesByGroups($browser_languages);
				$enabled_languages_groups = self::sortLanguagesByGroups($enabled_languages);

				foreach ($browser_languages_groups as $group => $_) {
					if (!(isset($enabled_languages_groups[$group]))) {
						continue;
					}

					$advice = $enabled_languages_groups[$group][0];

					break;
				}
			}
		}

		return ['languages' => $browser_languages, 'advice' => $advice];
	}

	#[Override]
	public static function boot(): void
	{
		RouteBeforeRun::listen(static function (RouteBeforeRun $ev): void {
			$lang = $ev->target->param(self::ROUTE_LANG_PARAM);

			if ($lang) {
				// Used, not kept: a language in the path is the request, not a choice. Keeping it
				// gave every anonymous visitor of a `/{lang}/` project a session, which is the one
				// thing {@see self::getLanguage()} says must not happen.
				Polyglot::useLanguage($ev->context, $lang);
			}
		}, Event::RUN_FIRST);
	}

	/**
	 * Null: the language routes are written in code.
	 */
	#[Override]
	public static function routesVersion(): ?string
	{
		return null;
	}

	#[Override]
	public static function registerRoutes(Router $router): void
	{
		$router->addGlobalParam(
			self::ROUTE_LANG_PARAM,
			self::ROUTE_LANG_PARAM_PATTERN,
			self::getLanguage(...)
		);
	}

	/**
	 * The texts of a catalog by key, a nested group's as `group.KEY`: the keys a message is looked
	 * up by, and what a client reading an export flattens it to.
	 *
	 * @param array<array-key, mixed> $catalog
	 *
	 * @return array<string, string>
	 */
	public static function textsOf(array $catalog, string $prefix = ''): array
	{
		$out = [];

		foreach ($catalog as $key => $value) {
			if (\is_string($value)) {
				$out[$prefix . $key] = $value;
			} elseif (\is_array($value)) {
				$out += self::textsOf($value, $prefix . $key . '.');
			}
		}

		return $out;
	}

	/**
	 * Whether a plural choice of the text picks a branch by its CLDR category.
	 *
	 * @param list<MessageNode> $nodes
	 */
	private static function usesCategories(array $nodes): bool
	{
		foreach ($nodes as $node) {
			if ('choice' !== $node->type) {
				continue;
			}

			foreach ($node->branches as $branch) {
				$category = \in_array($branch['selector'], ['zero', 'one', 'two', 'few', 'many'], true);

				if ('select' !== $node->kind && $category) {
					return true;
				}

				if (self::usesCategories($branch['nodes'])) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Parse lang key.
	 *
	 * @param bool $html whether the text is written as HTML (the values escaped)
	 */
	private static function parseText(string $i18n_key, array $inject, string $lang, bool $html = false): mixed
	{
		$text = self::getI18n($i18n_key, $lang);

		if (!\is_string($text)) {
			return $text;
		}

		$renderer = new MessageRenderer(
			$lang,
			static fn (string $key): array => self::nodesOf($key, $lang),
			self::$filters,
			PluralRules::category(...),
			$html
		);

		return $renderer->render(self::nodesOf($i18n_key, $lang), $inject);
	}

	/**
	 * The parsed text of a key. A text that does not parse is a mistake in a catalog: it is written as
	 * it is, and logged, so a page never breaks on a typo in a translation.
	 *
	 * @return list<MessageNode>
	 */
	private static function nodesOf(string $i18n_key, string $lang): array
	{
		$text = self::getI18n($i18n_key, $lang);

		if (!\is_string($text)) {
			return [];
		}

		try {
			return MessageParser::parse($text);
		} catch (MessageSyntaxException $e) {
			oz_logger($e);

			return [MessageNode::text($text)];
		}
	}

	/**
	 * Returns i18n data for a given key.
	 *
	 * when the lang key is invalid the supplied key is simply returned
	 */
	private static function getI18n(string $i18n_key, string $lang): mixed
	{
		// for 'fr-bj' lang settings should be 'lang/oz.fr-bj'
		$text = self::catalogText($lang, $i18n_key);

		if (null === $text) {
			$text = self::catalogText(self::getDefaultLanguage(), $i18n_key);
		}

		return $text ?? $i18n_key;
	}

	/**
	 * A text of a language's catalog; none when the language has no catalog, which a project may
	 * enable before writing it: its texts then fall back to the default language.
	 */
	private static function catalogText(string $lang, string $i18n_key): mixed
	{
		$group = 'lang/oz.' . $lang;

		return Settings::has($group) ? Settings::get($group, $i18n_key) : null;
	}

	/**
	 * Gets the language group of a given language.
	 *
	 * ex: 'fr-bj' -> 'fr'
	 */
	private static function getLanguageGroup(string $lang): string
	{
		$parts = \explode('-', $lang);

		return $parts[0];
	}

	/**
	 * Sort languages by language group.
	 */
	private static function sortLanguagesByGroups(array $languages): array
	{
		$groups = [];

		foreach ($languages as $lang => $_) {
			$group            = self::getLanguageGroup($lang);
			$groups[$group][] = $lang;
		}

		return $groups;
	}
}
