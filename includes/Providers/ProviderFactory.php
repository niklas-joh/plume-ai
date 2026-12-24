<?php
/**
 * Factory for instantiating AI provider instances.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Providers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Connection;
use Plume\Providers\WordPressAi\Client;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Settings\ProviderSettings;
use Plume\Tiers\TierManager;

/**
 * Creates concrete provider instances from a slug and decrypted API keys.
 *
 * @since 1.0.0
 */
class ProviderFactory {

	/**
	 * Providers that can route through the managed proxy when no API key is set.
	 *
	 * Ollama is excluded — it has no proxy path and requires a configured URL.
	 *
	 * @since 1.12.0
	 * @var string[]
	 */
	public const PROXY_CAPABLE = [ 'claude', 'openai', 'gemini' ];

	/**
	 * Runtime-only slug for the provider backed by the WordPress AI Client.
	 *
	 * Resolved at request time and **never written to an option**, the same rule
	 * `resolve_text_slug()` already follows, so a site keeps its stored choice when
	 * availability changes under it. It is deliberately absent from
	 * `NATIVE_PROVIDERS`, which is the set `make()` accepts, so `make()` stays closed
	 * against it without a line of extra code: `make( 'wp_ai' )` throws.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	public const AI_CLIENT_SLUG = 'wp_ai';

	/**
	 * Transient holding whether the AI Client can serve an image: '1', '0', or absent.
	 *
	 * Removed by `uninstall.php`, which cannot load this class, so keep the literal there
	 * in step.
	 *
	 * @since 2.4.0
	 * @var string
	 */
	private const AI_CLIENT_IMAGE_TRANSIENT = 'plume_wp_ai_image_available';

	/**
	 * How long the availability answer is kept, in seconds.
	 *
	 * @since 2.4.0
	 * @var int
	 */
	private const AI_CLIENT_IMAGE_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * How long the text availability answer is kept, in seconds.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const AI_CLIENT_TEXT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * How old a kept text availability answer may be when a screen tells a person about it, in seconds.
	 *
	 * Longer than `AI_CLIENT_TEXT_TTL` on purpose: a request asks again after five minutes, but a
	 * screen never does. One day keeps the home screen right for someone who writes every day, and
	 * it bounds how long a disconnected provider can still read as free (see text_route()).
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const AI_CLIENT_TEXT_DISPLAY_TTL = DAY_IN_SECONDS;

	/**
	 * Option holding whether the AI Client can write text: `at` (Unix time) and `ok` (bool).
	 *
	 * An option and not a transient on purpose. `uninstall.php` removes `plume_%` options but not
	 * `_transient_plume_*` rows, and that file is on the Merge Gate's sensitive list, so a new
	 * transient would make this change T2. Written without autoload.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const AI_CLIENT_TEXT_OPTION = 'plume_wp_ai_text_available';

	/**
	 * Option that switches the text route off. `auto` (also what an unset option means) lets a
	 * site with no Plume key or plan write through a provider connected in WordPress. Any other
	 * value, `native` by convention, keeps text on Plume's own providers. There is no screen for
	 * it: it is the kill switch, set with `wp option update plume_text_route native`.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const TEXT_ROUTE_OPTION = 'plume_text_route';

	/**
	 * Provider slugs this factory can build natively, and the intended source of
	 * truth for the REST argument schemas that accept a provider slug, which are
	 * added in a follow-up PR rather than here.
	 *
	 * The declaration order is load-bearing and must stay
	 * `[ 'claude', 'openai', 'gemini', 'ollama' ]`. `get_all()` maps over this list
	 * to answer `GET /plume/v1/providers`, and the chat screen falls back to
	 * `( match ?? data[ 0 ] ).slug` when neither the stored choice nor
	 * `window.plumeData.defaultProvider` matches (`ChatApp.jsx`). So the first
	 * element is the provider a fresh browser selects on those sites, and
	 * reordering this constant is a silent behaviour change rather than a tidy-up.
	 *
	 * Mirrors `PROVIDER_OPTIONS` in `src/admin/settings/ProvidersTab.jsx`.
	 *
	 * @since 2.4.0
	 * @var string[]
	 */
	public const NATIVE_PROVIDERS = [ 'claude', 'openai', 'gemini', 'ollama' ];

	/**
	 * Every value `plume_image_provider` may legitimately hold.
	 *
	 * The source of truth for the `image_provider` REST argument's `enum`, which is why
	 * it is wider than `NATIVE_PROVIDERS`: it admits `'auto'`. A method rather than a
	 * constant because array unpacking in a constant expression is a PHP 8.1 edge this
	 * repository uses nowhere else, and the REST controller builds its `args` at
	 * runtime anyway.
	 *
	 * `'auto'` is a stored *route*, not a provider. `make()` rejects it like any other
	 * unknown slug, and only the two resolvers below know what to do with it.
	 *
	 * @since 2.4.0
	 * @return string[]
	 */
	public static function image_provider_choices(): array {
		return array_merge( self::NATIVE_PROVIDERS, [ 'auto' ] );
	}

	/**
	 * Inject the provider settings to supply decrypted API keys.
	 *
	 * @since 1.0.0
	 * @param ProviderSettings $settings Provider settings holding encrypted API keys.
	 */
	public function __construct( private readonly ProviderSettings $settings ) {}

	/**
	 * Instantiate a provider by slug.
	 *
	 * @since 1.0.0
	 * @param string $slug Provider slug: 'claude', 'openai', 'gemini', or 'ollama'.
	 * @return ProviderInterface
	 * @throws \InvalidArgumentException For unknown slugs.
	 */
	public function make( string $slug ): ProviderInterface {
		return match ( $slug ) {
			'claude' => new ClaudeProvider( $this->settings->get_api_key( 'claude' ) ),
			'openai' => new OpenAIProvider( $this->settings->get_api_key( 'openai' ) ),
			'gemini' => new GeminiProvider( $this->settings->get_api_key( 'gemini' ) ),
			'ollama' => new OllamaProvider(
				(string) get_option( 'plume_ollama_url', OllamaProvider::DEFAULT_BASE_URL ),
				(string) get_option( 'plume_ollama_model', 'llama3.2' )
			),
			default  => throw new \InvalidArgumentException( "Unknown provider: {$slug}" ), // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped
		};
	}

	/**
	 * Whether chat and text really run on the provider connected in WordPress.
	 *
	 * True on the `connected` route, unless the site has its own key for its default provider,
	 * which wins, or that provider is Ollama, which never involves the service.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function uses_connected_provider(): bool {
		return ! Connection::must_choose() && $this->lacks_own_key_when_connected( self::default_slug() );
	}

	/**
	 * Whether the site is on the `connected` route and holds no key for a provider that would
	 * otherwise be served by the managed service.
	 *
	 * @since NEXT_VERSION
	 * @param string $slug Provider slug.
	 * @return bool
	 */
	private function lacks_own_key_when_connected( string $slug ): bool {
		return in_array( $slug, self::PROXY_CAPABLE, true )
			&& Connection::CONNECTED === Connection::get()
			&& ! $this->settings->has_key( $slug );
	}

	/**
	 * Ask, once and afresh, whether Claude can write text through WordPress.
	 *
	 * For the moment an administrator chooses the connected route. It may cost a request to the
	 * provider. The answer is not kept: a "no" for Claude must not stop one-shot text on Plume
	 * credits, which may run on another connected provider.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function check_connected_provider(): bool {
		delete_option( self::AI_CLIENT_TEXT_OPTION );

		return ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' )
			&& $this->ai_client_present()
			&& $this->probe_ai_client_text( Connectors::ROUTE_PROVIDER );
	}

	/**
	 * The AI Client provider for the connected route, for chat and one-shot text. Nothing else
	 * stands in for it.
	 *
	 * @since NEXT_VERSION
	 * @return ProviderInterface
	 * @throws ProviderException With code 'ai_client_unavailable'.
	 */
	public function make_connected_provider(): ProviderInterface {
		// A person who has just fixed the connection must not wait out a kept "no".
		if ( false === $this->read_kept_text_answer( self::AI_CLIENT_TEXT_TTL ) ) {
			delete_option( self::AI_CLIENT_TEXT_OPTION );
		}

		if ( ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) && $this->ai_client_available( 'text' ) ) {
			return new WordPressAiProvider( Connectors::ROUTE_PROVIDER );
		}

		// The message is plain translated text, surfaced through JSON REST responses, not HTML.
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new ProviderException(
			__( 'Claude is not available through WordPress right now. Check Settings → Connectors in WordPress, then try again.', 'plume' ),
			self::AI_CLIENT_SLUG,
			422,
			[],
			null,
			'ai_client_unavailable'
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Return the active provider for text completions (resolved from plugin settings).
	 *
	 * Used by SEO and background drafting. Applies the same runtime resolution as chat (see
	 * resolve_text_slug()).
	 *
	 * @since 1.0.0
	 * @since 2.1.0 Resolves a managed-disabled default at runtime.
	 * @since 2.5.0 Can return the WordPress AI Client provider (see use_ai_client_for_text()).
	 * @return ProviderInterface
	 * @throws ProviderException With code 'provider_key_missing' when the site has its own
	 *                           key for some provider but none for the stored default,
	 *                           which the managed service does not serve. With code
	 *                           'connection_not_chosen' while the site waits for a choice.
	 */
	public function make_default(): ProviderInterface {
		$tier      = TierManager::get_user_tier();
		$requested = self::default_slug();

		if ( Connection::must_choose() ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Translated text, surfaced through JSON.
			throw new ProviderException( Connection::refusal_message(), $requested, 422, [], null, 'connection_not_chosen' );
		}

		// The owner chose their own provider, so this never reaches the managed service.
		if ( $this->uses_connected_provider() ) {
			return $this->make_connected_provider();
		}

		// Before the missing-key throw below, which fires first on exactly the keyless sites
		// this route is for.
		$connected = $this->connected_text_provider();
		if ( null !== $connected ) {
			return $connected;
		}

		if ( $this->missing_key_for( $requested, $tier ) ) {
			// The message is plain translated text, surfaced through JSON REST responses, not HTML.
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
			throw new ProviderException(
				$this->missing_key_message( $requested ),
				$requested,
				422,
				[],
				null,
				'provider_key_missing'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $this->make( $this->resolve_text_slug( $requested, $tier ) );
	}

	/**
	 * The provider connected in WordPress, when it should write the text of a site that is not on
	 * the `connected` route.
	 *
	 * @since 2.6.0
	 * @since NEXT_VERSION Null on the `connected` route, where only the chosen provider may answer.
	 * @return ProviderInterface|null Null when text goes to Plume's own providers (see use_ai_client_for_text()),
	 *                                or to make_connected_provider().
	 */
	public function connected_text_provider(): ?ProviderInterface {
		// This one may pick any connected provider; the route promises one.
		if ( $this->uses_connected_provider() || ! $this->use_ai_client_for_text( self::default_slug() ) ) {
			return null;
		}

		try {
			return $this->make_ai_client_provider( 'text' );
		} catch ( ProviderException $e ) {
			// It asks again, and the kept answer can run out in between. Same outcome as a "no" above.
			return null;
		}
	}

	/**
	 * Whether this text request should be written through the WordPress AI Client.
	 *
	 * **A provider connected in WordPress comes first, for every tier** (owner decision, 16 Dec),
	 * so a site that has one does not spend its monthly credits on text. Only an own API key
	 * outranks it. First match wins:
	 *
	 * 1. `PLUME_FORCE_LOCAL_KEY_STORAGE` is defined: native, as for images.
	 * 2. The text route option is not `auto`: native. This is the kill switch.
	 * 3. The requested slug is not claude, openai or gemini: native. An allow-list, so Ollama and
	 *    any stored garbage stay on `make()`, where an unknown slug still throws.
	 * 4. The site has an own key for any provider: native. Not only for the requested one, because
	 *    `resolve_text_slug()` documents that an own-key site is told which key is missing and is
	 *    never silently given another provider, and prompts must not change destination either.
	 * 5. The AI Client cannot write text right now: native, which for a keyless site is the
	 *    managed service, exactly as before.
	 *
	 * **What a failure does.** Once a request is routed here it is never re-sent to the managed
	 * service. A fallback would send the prompt to a second destination and spend credits the
	 * owner chose not to spend. A failure is shown to the person, and a connection that has gone
	 * (no longer configured, or its key rejected) also clears the kept availability answer, so the
	 * very next request is answered by the managed service instead of failing for five minutes.
	 * On the `connected` route nothing here is asked: see make_connected_provider().
	 *
	 * Chat's own messages never ask either: they follow the chosen route only. The "Write a post"
	 * starter does, through `connected_text_provider()`.
	 *
	 * @since 2.5.0
	 * @param string $requested Requested provider slug, never empty.
	 * @return bool
	 */
	protected function use_ai_client_for_text( string $requested ): bool {
		return $this->text_route_allowed( $requested )
			&& $this->ai_client_available( 'text' );
	}

	/**
	 * The rules for a text request being written through the AI Client, before asking whether it can.
	 *
	 * Steps 1 to 4 of `use_ai_client_for_text()`, kept in one place so the screens that tell the
	 * person what a request costs (`text_route()`) and the request itself cannot drift apart.
	 *
	 * @since 2.5.0
	 * @param string $requested Requested provider slug, never empty.
	 * @return bool
	 */
	private function text_route_allowed( string $requested ): bool {
		return ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' )
			&& ! Connection::must_choose()
			&& 'auto' === get_option( self::TEXT_ROUTE_OPTION, 'auto' )
			&& in_array( $requested, self::PROXY_CAPABLE, true )
			&& ! $this->settings->has_any_key();
	}

	/**
	 * Where a one-shot text request for the default provider would be paid for, for a screen to say so.
	 *
	 * One-shot text is a drafted post, SEO text and image prompt ideas. A chat message is not,
	 * apart from the "Write a post" starter: chat follows the chosen route only (see
	 * uses_connected_provider()).
	 *
	 * - `connected`: the request would be written through a provider connected in WordPress, so it
	 *   spends no Plume credits.
	 * - `managed`: the request would go through the metered Plume service. This is the answer
	 *   whenever `is_managed_route()` is true and the request would not be routed to the AI Client,
	 *   including a site that has a key for another provider but not for this one.
	 * - `own`: the request goes straight to the provider with the site's own key (or Ollama).
	 *
	 * **A display read: it never asks core.** Whether the AI Client can write text can cost a round
	 * trip to the provider, and the screens that call this load on every admin page. So `connected`
	 * rests on the answer a real request last kept (`AI_CLIENT_TEXT_OPTION`), and only while that
	 * answer is under `AI_CLIENT_TEXT_DISPLAY_TTL` old. A missing, refused or older answer is not
	 * `connected`, so the screen keeps saying `managed`.
	 *
	 * **It can be wrong in both directions for up to that long.** A site that has just connected a
	 * provider reads `managed` until its first request has asked. A provider disconnected within the
	 * last day can still read `connected` until the next request asks again (after five minutes) and
	 * sends that request to the managed service. Only the wording and the low credits hint lag. The
	 * credit limit and the real route are decided per request and are not affected.
	 *
	 * @since 2.5.0
	 * @param string $slug Provider slug, never empty.
	 * @param string $tier Site tier slug.
	 * @return string 'connected', 'managed' or 'own'.
	 */
	public function text_route( string $slug, string $tier ): string {
		if ( $this->lacks_own_key_when_connected( $slug ) ) {
			return 'connected';
		}

		if ( $this->text_route_allowed( $slug ) && $this->ai_client_present() && $this->text_answer_is_recent_yes() ) {
			return 'connected';
		}

		return $this->is_managed_route( $slug, $tier ) ? 'managed' : 'own';
	}

	/**
	 * Whether the kept text availability answer is a yes that is recent enough to tell a person.
	 *
	 * Reads the option only. Never writes it and never asks core.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	private function text_answer_is_recent_yes(): bool {
		return true === $this->read_kept_text_answer( self::AI_CLIENT_TEXT_DISPLAY_TTL );
	}

	/**
	 * Read the stored text availability answer when its shape is valid and within $ttl seconds old.
	 *
	 * Both `text_answer_is_recent_yes()` and `text_available_cached()` guard the same
	 * option shape (`is_array` + `isset(at, ok)` + `is_int(at)` + `at <= now`), differing
	 * only in the TTL constant used. This helper keeps the two readers in step.
	 *
	 * @since 2.5.0
	 * @param int $ttl Maximum age in seconds for the answer to be accepted.
	 * @return bool|null The `ok` value when the answer is valid and within $ttl, or null otherwise.
	 */
	private function read_kept_text_answer( int $ttl ): ?bool {
		$kept = get_option( self::AI_CLIENT_TEXT_OPTION, [] );
		$now  = time();

		if (
			is_array( $kept )
			&& isset( $kept['at'], $kept['ok'] )
			&& is_int( $kept['at'] )
			&& $kept['at'] <= $now
			&& $now - $kept['at'] < $ttl
		) {
			return (bool) $kept['ok'];
		}
		return null;
	}

	/**
	 * The stored default provider slug.
	 *
	 * An empty value means Claude, as an absent one does.
	 *
	 * @since 2.6.0
	 * @return string Provider slug.
	 */
	public static function default_slug(): string {
		$slug = (string) get_option( 'plume_default_provider', 'claude' );
		return '' === $slug ? 'claude' : $slug;
	}

	/**
	 * Where the default provider's one-shot text requests would be paid for.
	 *
	 * Delegates to `text_route()` for default_slug(), so callers such as
	 * `CreditStatus::is_metered()` do not repeat the slug read.
	 *
	 * @since 2.5.0
	 * @param string $tier Site tier slug.
	 * @return string 'connected', 'managed' or 'own'.
	 */
	public function default_text_route( string $tier ): string {
		return $this->text_route( self::default_slug(), $tier );
	}

	/**
	 * Resolve the provider slug used to *generate* an image.
	 *
	 * Public so that it is directly testable and so a caller can read the slug without
	 * building a provider. A pure function of three inputs: the force-local constant,
	 * the stored option and `ai_client_available( 'image' )`.
	 *
	 * Tier and key source are deliberately **not** inputs, which is the one place image
	 * routing and text routing differ. Images never go through the managed proxy
	 * (`ImagesModule` says so, and `generate_image()` has no proxy route), and choosing
	 * "Automatic" is itself the site owner's consent, so there is no managed-route check
	 * and no own-key check here. `resolve_text_slug()` is unchanged.
	 *
	 * Returns a member of `NATIVE_PROVIDERS`, `AI_CLIENT_SLUG`, or an unrecognised
	 * stored value passed through unchanged so that `make()` keeps throwing for it.
	 *
	 * @since 2.4.0
	 * @return string Slug to build the image provider from.
	 */
	public function resolve_image_slug(): string {
		$stored = (string) get_option( 'plume_image_provider', '' );

		// `empty()` rather than `'' === $stored`, to preserve the `! empty( $slug )`
		// guard this method had before. A stored '0' is falsy in PHP, so a strict
		// comparison would fall through and send '0' to make(), which throws. This
		// method is called outside any try in ImagesModule, so that throw is a 500 on a
		// value that resolves to Gemini today.
		if ( empty( $stored ) ) {
			return 'gemini';
		}

		// PLUME_FORCE_LOCAL_KEY_STORAGE is a site-owner constant; tested with defined() alone, so
		// define( 'PLUME_FORCE_LOCAL_KEY_STORAGE', false ) still forces local (mirrors PLUME_PROXY_URL).
		// Narrowed to 'auto': falsy values return gemini above, native slugs return themselves below.
		if ( 'auto' === $stored && defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) ) {
			return 'gemini';
		}

		// A stored native slug is honoured unchanged, as it is today.
		if ( in_array( $stored, self::NATIVE_PROVIDERS, true ) ) {
			return $stored;
		}

		// "Automatic" takes the AI Client only when it can actually serve an image, and is
		// Gemini otherwise, which is what most sites get because core ships no provider.
		// Note that this is the only row that can *produce* wp_ai; a literal wp_ai that is
		// already stored falls through to the return below and is passed back unchanged, so
		// make_ai_client_provider() is what stops it when the AI Client cannot serve one.
		if ( 'auto' === $stored ) {
			// A site waiting for a choice of connection asks no provider anything.
			return ! Connection::must_choose() && $this->ai_client_available( 'image' ) ? self::AI_CLIENT_SLUG : 'gemini';
		}

		// Anything else is returned unchanged, so it still fails closed in make()
		// (or, for the AI Client slug, in make_ai_client_provider()).
		return $stored;
	}

	/**
	 * Return the active provider for image generation (resolved from plugin settings).
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Resolution moved to resolve_image_slug(), so the slug can be
	 *                     read without building a provider.
	 * @return ProviderInterface
	 * @throws ProviderException With code 'ai_client_unavailable' when the route
	 *                           resolves to the AI Client and it cannot serve an image.
	 * @throws \InvalidArgumentException For a stored slug make() does not recognise.
	 *                                   Declared here as well as on make(), because a
	 *                                   caller's catch is dead code to PHPStan unless
	 *                                   the method it calls says the throw escapes.
	 */
	public function make_image_provider(): ProviderInterface {
		$slug = $this->resolve_image_slug();

		return self::AI_CLIENT_SLUG === $slug
			? $this->make_ai_client_provider()
			: $this->make( $slug );
	}

	/**
	 * Whether the WordPress AI Client can serve a given capability on this site.
	 *
	 * `'image'` and `'text'` can be served, anything else answers `false`. This is the one switch
	 * for each route. `resolve_image_slug()` and `use_ai_client_for_text()` ask it to decide what
	 * they mean, and `make_ai_client_provider()` asks it again before building the provider, so a
	 * stored `wp_ai` cannot bypass it.
	 *
	 * **Each answer is kept for five minutes, and that is the point of it.** The check ends in
	 * core's model directory, which for an API based provider sends a model-list request to the
	 * provider the site connected, cached only in the object cache. Without a persistent object
	 * cache that cache lives for one request, so an uncached check can cost a provider round trip
	 * (a few seconds) on every screen that asks. Both answers are kept, so an owner who has just
	 * connected a provider can wait up to five minutes for the route to start using it, and
	 * meanwhile keeps the one it had before. `Client::generate_image()` and `generate_text()`
	 * still ask the uncached question themselves, so a stale yes can never reach a paid call.
	 *
	 * `protected` so the test suite can subclass it and return `true` to exercise the
	 * routing rows that need it, without a constructor change.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Answers for `'text'` too.
	 * @param string $capability Capability to test: 'image' or 'text'.
	 * @return bool
	 */
	protected function ai_client_available( string $capability ): bool {
		if ( 'text' === $capability ) {
			return $this->text_available_cached();
		}

		if ( 'image' !== $capability ) {
			return false;
		}

		$cached = get_transient( self::AI_CLIENT_IMAGE_TRANSIENT );

		if ( '1' === $cached || '0' === $cached ) {
			return '1' === $cached;
		}

		$available = $this->probe_ai_client_image();

		set_transient( self::AI_CLIENT_IMAGE_TRANSIENT, $available ? '1' : '0', self::AI_CLIENT_IMAGE_TTL );

		return $available;
	}

	/**
	 * The kept answer to "can the AI Client write text", asking core when it is missing or old.
	 *
	 * Answers `false` without asking when core has no AI Client, so a 6.9 site never writes the
	 * option. The answer is site-wide, not per user: if a filter refuses prompts for one role,
	 * everyone is sent the native route for up to five minutes. That fails closed, and
	 * `Client::generate_text()` asks again before any paid call.
	 *
	 * @since 2.5.0
	 * @return bool
	 */
	private function text_available_cached(): bool {
		if ( ! $this->ai_client_present() ) {
			return false;
		}

		$answer = $this->read_kept_text_answer( self::AI_CLIENT_TEXT_TTL );
		if ( null !== $answer ) {
			return $answer;
		}

		$available = $this->probe_ai_client_text( Connection::CONNECTED === Connection::get() ? Connectors::ROUTE_PROVIDER : '' );

		update_option(
			self::AI_CLIENT_TEXT_OPTION,
			[
				'at' => time(),
				'ok' => $available,
			],
			false
		);

		return $available;
	}

	/**
	 * Whether this site has core's AI Client at all, which means WordPress 7.0 or later.
	 *
	 * Says nothing about a provider being set up, so it never asks one anything and is
	 * free to call. Public and not `final`, so the tests can subclass it rather than
	 * define the global function, which would outlive the test.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public function ai_client_present(): bool {
		return function_exists( 'wp_ai_client_prompt' );
	}

	/**
	 * Ask core, uncached, whether the AI Client can generate an image.
	 *
	 * Its own method so the tests can answer for core without defining a global function
	 * that would outlive the test. Only `ai_client_available()` should call it, because the
	 * answer can cost a request to the site's provider.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	protected function probe_ai_client_image(): bool {
		return Client::is_available();
	}

	/**
	 * Ask core, uncached, whether the AI Client can write text. See `probe_ai_client_image()`.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Can ask about one provider.
	 * @param string $provider Connector id to ask about, or '' for any provider.
	 * @return bool
	 */
	protected function probe_ai_client_text( string $provider = '' ): bool {
		return Client::is_text_available( $provider );
	}

	/**
	 * Build the provider backed by the WordPress AI Client.
	 *
	 * Called only from `make_image_provider()` and `make_default()`, never from `make()`, so
	 * the factory stays closed against the slug.
	 *
	 * **It asks `ai_client_available()` for the capability itself and keeps refusing while that
	 * is false.** Text and image are separate questions: a site whose only provider writes text
	 * and makes no images must still be given the provider for text.
	 *
	 * `resolve_image_slug()` returns a stored `wp_ai` unchanged, and one can be stored
	 * today (issue #1272), so without this guard a site with a provider plugin installed
	 * would make live, billed calls through here as soon as the class existed.
	 * Asking `ai_client_available()` rather than `Client::is_available()` is deliberate:
	 * the routing and this seam then share one switch.
	 *
	 * Deliberately **not** a quiet fallback to Gemini. Routing failure surfaces instead
	 * of re-routing, because a fallback would mask a regression, and generating an image
	 * on a provider the site did not choose is a billing surprise rather than a
	 * convenience.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Takes the capability.
	 * @param string $capability 'image' or 'text'.
	 * @return ProviderInterface
	 * @throws ProviderException With code 'ai_client_unavailable' while the AI Client
	 *                           cannot serve the capability.
	 */
	protected function make_ai_client_provider( string $capability = 'image' ): ProviderInterface {
		if ( $this->ai_client_available( $capability ) ) {
			return new WordPressAiProvider();
		}

		// The message is plain translated text, surfaced through JSON REST responses, not HTML.
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new ProviderException(
			__( 'The WordPress AI Client is not available on this site.', 'plume' ),
			self::AI_CLIENT_SLUG,
			422,
			[],
			null,
			'ai_client_unavailable'
		);
		// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
	}

	/**
	 * Resolve the provider slug used to *read* an image for SEO alt text.
	 *
	 * A pure function of the stored `plume_image_provider` option. It is a separate
	 * resolver from image generation because the two jobs shared one method until
	 * now, and they do not share the same routing rules.
	 *
	 * The return value is one of `NATIVE_PROVIDERS`, or an unrecognised stored
	 * value passed through unchanged so that `make()` keeps throwing for it exactly
	 * as it does today.
	 *
	 * `'auto'` reads images through Gemini, and will keep doing so after the WordPress
	 * AI Client becomes reachable for *generating* one. Until the adapter can describe
	 * an image, routing vision to it would make `image_message()` return `null`, and
	 * `SeoModule::fallback_image_provider()` swallows every `\Throwable` into `null`,
	 * so alt text would switch off **silently** with nothing surfaced to the site
	 * owner. That is the whole reason this resolver is separate from
	 * `resolve_image_slug()`, and `make_vision_provider()` is built so the guarantee
	 * holds by construction rather than by rule.
	 *
	 * `PLUME_FORCE_LOCAL_KEY_STORAGE` has no effect here, and that is not an oversight:
	 * vision is unconditionally native already, and the constant can only make a route
	 * more native than it is.
	 *
	 * @since 2.4.0
	 * @return string Slug to build the vision provider from.
	 */
	public function resolve_vision_slug(): string {
		$stored = (string) get_option( 'plume_image_provider', '' );

		// An unset, empty or otherwise falsy option keeps today's fallback at
		// make_image_provider(). `empty()` rather than `'' === $stored` on purpose:
		// that method guards with `! empty( $slug )`, and a stored '0' is falsy in
		// PHP, so a strict comparison here would send '0' to make() and throw where
		// it used to resolve to Gemini. fallback_image_provider() swallows the
		// throw, so the difference would be alt text silently switching off.
		//
		// This row and the widened `image_provider` enum must land together. The enum is
		// what makes 'auto' selectable, and without this row a site that selects
		// Automatic would lose alt text silently. Equally the row must not land before
		// the enum, because while 'auto' is unselectable it only converts an
		// unreachable throw into a billed call.
		if ( empty( $stored ) || 'auto' === $stored ) {
			return 'gemini';
		}

		// One of NATIVE_PROVIDERS is honoured unchanged, and so is anything else,
		// so an unrecognised value still fails closed in make().
		return $stored;
	}

	/**
	 * Return the provider that reads an image to describe it, for SEO alt text.
	 *
	 * Distinct from `make_image_provider()`, which resolves the provider that
	 * *generates* an image. The body is a single `make()` call over
	 * `resolve_vision_slug()`, and nothing else, so this method cannot return
	 * anything but a native provider by construction.
	 *
	 * That construction is the point. `SeoModule::fallback_image_provider()`
	 * swallows every `\Throwable` into `null`, so a provider here that cannot read
	 * an image turns alt text off silently rather than loudly: the Generate call
	 * still succeeds, just without alt text, and nothing surfaces to the site
	 * owner. A guarantee the reader can check in one line is worth more than a
	 * guarantee spread over a routing table.
	 *
	 * @since 2.4.0
	 * @return ProviderInterface
	 * @throws \InvalidArgumentException When the stored option is not a known slug,
	 *                                   which is what happens today.
	 */
	public function make_vision_provider(): ProviderInterface {
		return $this->make( $this->resolve_vision_slug() );
	}

	/**
	 * Return all providers that have a valid API key configured.
	 *
	 * @since 1.0.0
	 * @return ProviderInterface[]
	 */
	public function get_available(): array {
		return array_values(
			array_filter(
				array_map( fn( $s ) => $this->make( $s ), self::NATIVE_PROVIDERS ),
				fn( $p ) => $p->is_available()
			)
		);
	}

	/**
	 * Return all supported providers unconditionally, regardless of API key status.
	 *
	 * @since 1.0.0
	 * @return ProviderInterface[]
	 */
	public function get_all(): array {
		return array_map( fn( $s ) => $this->make( $s ), self::NATIVE_PROVIDERS );
	}

	/**
	 * Human-readable provider name for messages.
	 *
	 * Brand names are not translated.
	 *
	 * @since 2.1.0
	 * @param string $slug Provider slug.
	 * @return string Brand name, or the capitalised slug for an unknown provider.
	 */
	public function label( string $slug ): string {
		return match ( $slug ) {
			'claude' => 'Claude',
			'openai' => 'OpenAI',
			'gemini' => 'Gemini',
			// Without this arm ucfirst( 'wp_ai' ) puts "Wp_ai" into the user-facing
			// "add an API key" message in ImagesModule. Brand names are not translated,
			// consistent with the arms above.
			self::AI_CLIENT_SLUG => 'WordPress AI',
			default  => ucfirst( $slug ),
		};
	}

	/**
	 * Whether a request for this provider would go through the managed proxy.
	 *
	 * True for proxy-capable providers on a managed tier when the site has no own key
	 * for them. Own-key requests call the provider directly, and Ollama has no proxy.
	 *
	 * @since 2.1.0
	 * @param string $slug Provider slug.
	 * @param string $tier Site tier slug.
	 * @return bool
	 */
	public function is_managed_route( string $slug, string $tier ): bool {
		return in_array( $slug, self::PROXY_CAPABLE, true )
			&& 'pro_byok' !== $tier
			&& ! $this->settings->has_key( $slug );
	}

	/**
	 * Resolve the provider slug to use for a text request.
	 *
	 * Resolved at runtime and never written back to `plume_default_provider`: when the
	 * site adds its own key, the user's original choice takes effect again without any
	 * migration.
	 *
	 * An own-key site is not substituted (see missing_key_for()): it is told which key
	 * is missing instead of silently getting another provider.
	 *
	 * @since 2.1.0
	 * @param string $slug Requested provider slug; empty means Claude.
	 * @param string $tier Site tier slug.
	 * @return string Slug to build the provider from.
	 */
	public function resolve_text_slug( string $slug, string $tier ): string {
		if ( '' === $slug ) {
			return 'claude';
		}

		// Managed credits run on Claude only, so a keyless site with another provider
		// stored is answered by Claude. The Worker refuses OpenAI and Gemini by name,
		// so this switch has to stay.
		if (
			$this->is_managed_route( $slug, $tier )
			&& ! ManagedCatalogue::is_enabled( $slug, $tier )
			&& ! $this->settings->has_any_key()
		) {
			return 'claude';
		}

		return $slug;
	}

	/**
	 * Whether the requested provider is unavailable because the site lacks its own key.
	 *
	 * True when the request would use the managed service for a provider it does not
	 * serve, and the site is an own-key site (so it is not silently switched to Claude).
	 * On the `connected` route there is no managed service, so any keyless provider counts.
	 *
	 * @since 2.1.0
	 * @param string $slug Requested provider slug.
	 * @param string $tier Site tier slug.
	 * @return bool
	 */
	public function missing_key_for( string $slug, string $tier ): bool {
		if ( $this->lacks_own_key_when_connected( $slug ) ) {
			return true;
		}

		return $this->is_managed_route( $slug, $tier )
			&& ! ManagedCatalogue::is_enabled( $slug, $tier )
			// A keyless site is answered by Claude (see resolve_text_slug()), so it is
			// not told to add a key.
			&& $this->settings->has_any_key();
	}

	/**
	 * The user-facing message for a provider the site has no key for.
	 *
	 * @since 2.1.0
	 * @param string $slug Requested provider slug.
	 * @return string Translated message.
	 */
	public function missing_key_message( string $slug ): string {
		return sprintf(
			/* translators: %s: AI provider name, e.g. "OpenAI". */
			__( 'You have not added an API key for %s. Add one under Settings → Providers, or choose another model or provider there.', 'plume' ),
			$this->label( $slug )
		);
	}
}
