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
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;
use Plume\Tiers\WorkerConfig;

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
	 * Marks a stored image choice as an AI connected in WordPress, followed by its connector id.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const CONNECTOR_PREFIX = 'wp:';

	/**
	 * The image choice that means pictures on Plume credits.
	 *
	 * For pictures only: it is not in `NATIVE_PROVIDERS`, so `make()` refuses it and it never writes.
	 *
	 * @since NEXT_VERSION
	 * @var string
	 */
	public const PLUME_PICTURES = 'plume';

	/**
	 * Transient holding which connected AIs can make pictures: connector id => bool.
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
	 * How long the answer to "can Claude write through WordPress" is kept, in seconds.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const AI_CLIENT_TEXT_TTL = 5 * MINUTE_IN_SECONDS;

	/**
	 * Option holding whether Claude can write text through WordPress: `at` (Unix time) and
	 * `ok` (bool).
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
	 * Whether a value may be stored as the image choice.
	 *
	 * `gemini` and `openai` mean that company, with the site's own key or its WordPress
	 * connection. `wp:<id>` means another AI connected in WordPress. `plume` means Plume credits,
	 * while they are offered for pictures. `claude`, `ollama` and `auto` are values earlier
	 * versions could store. Never asks a provider.
	 *
	 * @since NEXT_VERSION
	 * @param string $value Value to check.
	 * @return bool
	 */
	public static function is_image_choice( string $value ): bool {
		if ( in_array( $value, self::NATIVE_PROVIDERS, true ) || 'auto' === $value ) {
			return true;
		}

		if ( self::PLUME_PICTURES === $value ) {
			return self::offers_plume_pictures();
		}

		if ( ! str_starts_with( $value, self::CONNECTOR_PREFIX ) ) {
			return false;
		}

		$id = substr( $value, strlen( self::CONNECTOR_PREFIX ) );

		// Core's connector ids only, so a class name cannot stand in for one. Companies with
		// a choice of their own are picked by that choice.
		return 1 === preg_match( '/\A[a-z0-9_-]+\z/', $id )
			&& ! in_array( $id, Connectors::PROVIDERS, true )
			&& Client::provider_registered( $id );
	}

	/**
	 * Whether this site can make pictures with Plume credits.
	 *
	 * Only where its writing uses them too: other sites hold no site token. The service is asked
	 * last, and about once an hour.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function offers_plume_pictures(): bool {
		return Connection::allows_managed()
			&& CreditStatus::is_metered()
			&& WorkerConfig::get( TierManager::get_user_tier() )['switches']['pictures'];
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
	 * @since 2.7.0
	 * @return bool
	 */
	public function uses_connected_provider(): bool {
		return ! Connection::must_choose() && $this->lacks_own_key_when_connected( self::default_slug() );
	}

	/**
	 * Whether the site is on the `connected` route and holds no key for a provider that would
	 * otherwise be served by the managed service.
	 *
	 * @since 2.7.0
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
	 * provider. The kept answer is dropped first, so the next request on that route asks again.
	 *
	 * @since 2.7.0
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
	 * @since 2.7.0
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
	 * @since 2.5.0 Can return the WordPress AI Client provider.
	 * @since NEXT_VERSION Only on the `connected` route, so no other provider connected in
	 *                     WordPress ever writes.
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
	 * Where a one-shot text request for the default provider would be paid for, for a screen to say so.
	 *
	 * One-shot text is a drafted post, SEO text and image prompt ideas. It is written only by what
	 * an administrator chose: a provider that is merely connected in WordPress is never used.
	 *
	 * - `connected`: the `connected` route, written by Claude through WordPress, so it spends no
	 *   Plume credits.
	 * - `managed`: the request would go through the metered Plume service. This is the answer
	 *   whenever `is_managed_route()` is true, including a site that has a key for another provider
	 *   but not for this one.
	 * - `own`: the request goes straight to the provider with the site's own key (or Ollama).
	 *
	 * A display read: it reads options only and never asks core.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION No longer answers `connected` for a site that has not chosen that route.
	 * @param string $slug Provider slug, never empty.
	 * @param string $tier Site tier slug.
	 * @return string 'connected', 'managed' or 'own'.
	 */
	public function text_route( string $slug, string $tier ): string {
		if ( $this->lacks_own_key_when_connected( $slug ) ) {
			return 'connected';
		}

		return $this->is_managed_route( $slug, $tier ) ? 'managed' : 'own';
	}

	/**
	 * Read the stored text availability answer when its shape is valid and within $ttl seconds old.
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
	 * The image AI the site has chosen.
	 *
	 * A site that never chose keeps its own Gemini key. With nothing else that could make pictures,
	 * it uses Plume credits where they are offered. Otherwise it has chosen nothing: a connection
	 * in WordPress is never used without a choice. `auto`, which earlier versions
	 * stored for "whatever WordPress has connected", means Gemini where the site has a Gemini
	 * key or a Google connection, and otherwise nothing, so the owner is asked.
	 *
	 * @since NEXT_VERSION
	 * @return string `gemini`, `openai`, `plume`, `wp:<id>`, an older stored value, or '' for none.
	 */
	public function image_choice(): string {
		$stored = (string) get_option( 'plume_image_provider', '' );

		if ( 'auto' === $stored || self::AI_CLIENT_SLUG === $stored ) {
			$google = $this->settings->has_key( 'gemini' ) || $this->may_use_connection( Connectors::PROVIDERS['gemini'] );
			return $google ? 'gemini' : '';
		}

		if ( empty( $stored ) ) {
			if ( $this->settings->has_key( 'gemini' ) ) {
				return 'gemini';
			}

			$other_ai = $this->settings->has_key( 'openai' ) || ( new Connectors( $this ) )->has_other_provider();
			return ! $other_ai && self::offers_plume_pictures() ? self::PLUME_PICTURES : '';
		}

		return $stored;
	}

	/**
	 * The WordPress connector that stands for the chosen image AI.
	 *
	 * @since NEXT_VERSION
	 * @return string Connector id, or '' when the choice has none.
	 */
	public function image_connector(): string {
		$choice = $this->image_choice();

		if ( str_starts_with( $choice, self::CONNECTOR_PREFIX ) ) {
			return substr( $choice, strlen( self::CONNECTOR_PREFIX ) );
		}

		return in_array( $choice, [ 'gemini', 'openai' ], true ) ? Connectors::PROVIDERS[ $choice ] : '';
	}

	/**
	 * Resolve the provider slug used to *generate* an image.
	 *
	 * The site's own key for the chosen company wins, then its WordPress connection. Another
	 * AI is only ever reached through WordPress. Only `plume` goes through the Plume service.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Follows the chosen AI; `auto` is no longer a route of its own.
	 * @return string A native slug, `AI_CLIENT_SLUG`, `plume`, an unrecognised stored value (which
	 *                `make()` refuses), or '' when nothing is chosen.
	 */
	public function resolve_image_slug(): string {
		$choice = $this->image_choice();

		if ( str_starts_with( $choice, self::CONNECTOR_PREFIX ) ) {
			return self::AI_CLIENT_SLUG;
		}

		$connector = $this->image_connector();
		if ( '' !== $connector && ! $this->settings->has_key( $choice ) && $this->may_use_connection( $connector ) ) {
			return self::AI_CLIENT_SLUG;
		}

		return $choice;
	}

	/**
	 * Return the provider for the chosen image AI.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Resolution moved to resolve_image_slug(), so the slug can be
	 *                     read without building a provider.
	 * @since NEXT_VERSION Refuses when nothing is chosen.
	 * @return ProviderInterface
	 * @throws ProviderException With code 'image_ai_not_chosen', 'ai_client_unavailable' or 'pictures_off'.
	 * @throws \InvalidArgumentException For a stored slug make() does not recognise.
	 *                                   Declared here as well as on make(), because a
	 *                                   caller's catch is dead code to PHPStan unless
	 *                                   the method it calls says the throw escapes.
	 */
	public function make_image_provider(): ProviderInterface {
		$slug = $this->chosen_image_slug();

		return match ( $slug ) {
			self::PLUME_PICTURES => $this->make_plume_picture_provider(),
			self::AI_CLIENT_SLUG => $this->make_ai_client_provider(),
			default              => $this->make( $slug ),
		};
	}

	/**
	 * The provider that draws with Plume credits, refusing while they are not offered.
	 *
	 * @since NEXT_VERSION
	 * @return PlumePictureProvider
	 * @throws ProviderException With code 'pictures_off'.
	 */
	private function make_plume_picture_provider(): PlumePictureProvider {
		if ( ! self::offers_plume_pictures() ) {
			throw new ProviderException( self::plume_pictures_off_message(), self::PLUME_PICTURES, 422, [], null, 'pictures_off' ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Translated text, surfaced through JSON.
		}
		return new PlumePictureProvider();
	}

	/**
	 * What to say where Plume credits are saved for pictures but not offered.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function plume_pictures_off_message(): string {
		return Connection::allows_managed() && CreditStatus::is_metered()
			? __( 'Pictures can\'t be made with Plume credits right now. Try again later, or choose another AI.', 'plume' )
			: __( 'Choose another AI for pictures.', 'plume' );
	}

	/**
	 * The slug to generate with, refusing when nothing is chosen.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 * @throws ProviderException With code 'image_ai_not_chosen'.
	 */
	private function chosen_image_slug(): string {
		$slug = $this->resolve_image_slug();

		if ( '' === $slug ) {
			// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Translated text, surfaced through JSON.
			throw new ProviderException(
				__( 'No AI is chosen for pictures yet. Choose one in Plume AI → Settings.', 'plume' ),
				'',
				422,
				[],
				null,
				'image_ai_not_chosen'
			);
			// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		}

		return $slug;
	}

	/**
	 * Whether the chosen image AI has a key or a WordPress connection, or is Plume credits on offer,
	 * without asking it anything.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function image_set_up(): bool {
		$slug = $this->resolve_image_slug();

		if ( self::AI_CLIENT_SLUG === $slug ) {
			return $this->may_use_connection( $this->image_connector() );
		}
		if ( self::PLUME_PICTURES === $slug ) {
			return self::offers_plume_pictures();
		}

		return '' !== $slug && $this->settings->has_key( $slug );
	}

	/**
	 * Whether the chosen image AI has what it needs: a key, or a WordPress connection that
	 * makes pictures.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function image_ready(): bool {
		$slug = $this->resolve_image_slug();

		if ( self::AI_CLIENT_SLUG === $slug ) {
			return $this->connector_can_picture( $this->image_connector() );
		}
		if ( self::PLUME_PICTURES === $slug ) {
			return self::offers_plume_pictures();
		}

		return '' !== $slug && $this->settings->has_key( $slug );
	}

	/**
	 * The name of the chosen image AI, for messages.
	 *
	 * @since NEXT_VERSION
	 * @return string '' when nothing is chosen.
	 */
	public function image_label(): string {
		$choice = $this->image_choice();

		if ( '' === $choice ) {
			return '';
		}

		return str_starts_with( $choice, self::CONNECTOR_PREFIX )
			? ( new Connectors( $this ) )->name( $this->image_connector() )
			: $this->label( $choice );
	}

	/**
	 * Whether any AI connected in WordPress makes pictures. It may ask each one.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function has_connected_picture_ai(): bool {
		return [] !== ( new Connectors( $this ) )->picture_ais();
	}

	/**
	 * Whether a connected AI is set up and makes pictures.
	 *
	 * The answer about pictures is kept for five minutes, because asking may send a
	 * model-list request to the provider.
	 *
	 * @since NEXT_VERSION
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	public function connector_can_picture( string $connector_id ): bool {
		if ( ! $this->may_use_connection( $connector_id ) ) {
			return false;
		}

		$kept = get_transient( self::AI_CLIENT_IMAGE_TRANSIENT );
		$kept = is_array( $kept ) ? $kept : [];

		if ( ! isset( $kept[ $connector_id ] ) ) {
			$kept[ $connector_id ] = $this->probe_connector_image( $connector_id );
			set_transient( self::AI_CLIENT_IMAGE_TRANSIENT, $kept, self::AI_CLIENT_IMAGE_TTL );
		}

		return (bool) $kept[ $connector_id ];
	}

	/**
	 * Ask again about pictures on the next request, for someone who has just changed something.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function forget_image_support(): void {
		delete_transient( self::AI_CLIENT_IMAGE_TRANSIENT );
	}

	/**
	 * Whether pictures may go through this connection. Never where keys are kept local.
	 *
	 * @since NEXT_VERSION
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	private function may_use_connection( string $connector_id ): bool {
		return ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) && $this->image_connector_ready( $connector_id );
	}

	/**
	 * Whether a connector has what it needs to be asked, without asking it. A test seam.
	 *
	 * A site waiting for a choice of connection asks no provider anything.
	 *
	 * @since NEXT_VERSION
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	protected function image_connector_ready( string $connector_id ): bool {
		return ! Connection::must_choose() && ( new Connectors( $this ) )->has_ready_provider( $connector_id );
	}

	/**
	 * Ask core, uncached, whether one connected AI makes pictures. A test seam.
	 *
	 * @since NEXT_VERSION
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	protected function probe_connector_image( string $connector_id ): bool {
		// is_available() also honours a site's filter that stops AI prompts.
		return Client::is_available() && null !== Client::image_ratio( $connector_id, [] );
	}

	/**
	 * Whether the WordPress AI Client can serve a given capability on this site.
	 *
	 * Only `'text'` is asked this way, and the answer is about Claude only; pictures are
	 * asked about one connected AI at a time, in connector_can_picture().
	 *
	 * **Each answer is kept for five minutes, and that is the point of it.** The check ends in
	 * core's model directory, which for an API based provider sends a model-list request to the
	 * provider the site connected, cached only in the object cache. Without a persistent object
	 * cache that cache lives for one request, so an uncached check can cost a provider round trip
	 * (a few seconds) on every screen that asks.
	 *
	 * `protected` so the test suite can subclass it and return `true` to exercise the
	 * routing rows that need it, without a constructor change.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Answers for `'text'` too.
	 * @param string $capability Capability to test: 'text'.
	 * @return bool
	 */
	protected function ai_client_available( string $capability ): bool {
		return 'text' === $capability && $this->text_available_cached();
	}

	/**
	 * The kept answer to "can Claude write through WordPress", asking core when it is missing or old.
	 *
	 * Answers `false` without asking when core has no AI Client, so a 6.9 site never writes the
	 * option. The answer is site-wide, not per user: if a filter refuses prompts for one role,
	 * everyone is refused for up to five minutes. That fails closed, and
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

		$available = $this->probe_ai_client_text( Connectors::ROUTE_PROVIDER );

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
	 * Ask core, uncached, whether the AI Client can write text. Its own method so the tests can
	 * answer for core; only text_available_cached() and check_connected_provider() call it.
	 *
	 * @since 2.5.0
	 * @since 2.7.0 Can ask about one provider.
	 * @since NEXT_VERSION The provider is always named.
	 * @param string $provider Connector id to ask about.
	 * @return bool
	 */
	protected function probe_ai_client_text( string $provider ): bool {
		return Client::is_text_available( $provider );
	}

	/**
	 * Build the image provider backed by the WordPress AI Client, for the chosen AI.
	 *
	 * Called only from `make_image_provider()`, never from `make()`, so the factory stays closed
	 * against the slug. Text goes through make_connected_provider(), which pins Claude.
	 *
	 * Deliberately **not** a quiet fallback to another AI. Routing failure surfaces instead
	 * of re-routing, because generating an image on a provider the site did not choose is a
	 * billing surprise rather than a convenience.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Pinned to the chosen connector.
	 * @return ProviderInterface
	 * @throws ProviderException With code 'ai_client_unavailable' while that AI cannot make images.
	 */
	protected function make_ai_client_provider(): ProviderInterface {
		$connector = $this->image_connector();

		if ( $this->connector_can_picture( $connector ) ) {
			return new WordPressAiProvider( $connector );
		}

		// The message is plain translated text, surfaced through JSON REST responses, not HTML.
		// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped
		throw new ProviderException(
			sprintf(
				/* translators: %s: AI provider name, e.g. "OpenAI". */
				__( '%s cannot make pictures through WordPress right now. Check Settings → Connectors in WordPress, or choose another AI in Plume AI → Settings.', 'plume' ),
				$this->image_label()
			),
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
	 * `'auto'`, `'plume'` and another AI connected in WordPress (`wp:<id>`) read images through
	 * Gemini. The adapter cannot describe an image for them, so routing vision there would make
	 * `image_message()` return `null`, and `SeoModule::fallback_image_provider()` swallows
	 * every `\Throwable` into `null`, so alt text would switch off **silently** with nothing
	 * surfaced to the site owner. That is the whole reason this resolver is separate from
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

		// `empty()` rather than `'' === $stored` on purpose: a stored '0' is falsy in PHP,
		// and sending it to make() would throw, which fallback_image_provider() swallows,
		// so alt text would switch off silently.
		if ( empty( $stored ) || in_array( $stored, [ 'auto', self::PLUME_PICTURES, self::AI_CLIENT_SLUG ], true ) || str_starts_with( $stored, self::CONNECTOR_PREFIX ) ) {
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
			self::PLUME_PICTURES => __( 'Plume credits (FLUX)', 'plume' ),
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
