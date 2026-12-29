<?php
/**
 * What WordPress's Connectors screen has set up, for Plume's own settings screen.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

use Plume\Core\Connection;
use Plume\Modules\Images\ProviderPrompt;
use Plume\Providers\ProviderFactory;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Says which of Plume's providers are also connected in WordPress, and where the key lives.
 *
 * **Read only, and Plume holds no key.** Core's `init` hook authenticates the AI Client
 * registry itself, so `data()` asks the registry one question per provider
 * (`Client::provider_configured()`). Only `has_ready_provider()` looks at a `connectors_*`
 * option, and only to see whether it is empty, because it must not make a request. The only
 * things that leave this class are a yes or no and an enum: `env`, `constant` or
 * `connectors`. A key, a mask, an option name and an environment variable name never do.
 *
 * **A Connectors key is a key source, not a licence.** Nothing here reaches
 * `ProviderSettings`, `TierManager` or the routing rules, so it cannot make a site look
 * like it has its own key.
 *
 * **It can cost a provider round trip**, because `isProviderConfigured()` ends in a
 * model-list request for a provider that has a key, cached by core only in the object
 * cache. So the answers are kept for a minute (see `CACHE_OPTION`), and `data()` is only
 * for an administrator's screen, never a cron or a front-end request. A person who has
 * just connected a provider can therefore see the old answer for up to a minute.
 *
 * @since 2.5.0
 */
class Connectors {

	/**
	 * Plume's provider slugs mapped to core's connector ids.
	 *
	 * Ollama has no connector, so it is absent.
	 *
	 * @since 2.5.0
	 * @var array<string,string>
	 */
	public const PROVIDERS = [
		'claude' => 'anthropic',
		'openai' => 'openai',
		'gemini' => 'google',
	];

	/**
	 * The only connector the connected route uses, for chat and one-shot text.
	 *
	 * @since 2.7.0
	 * @var string
	 */
	public const ROUTE_PROVIDER = 'anthropic';

	/**
	 * Option holding the last answers: `at` (Unix time) and `ok` (slug => bool).
	 *
	 * An option and not a transient on purpose. `uninstall.php` removes `plume_%` options
	 * already but not `_transient_plume_*` rows, and that file is on the Merge Gate's
	 * sensitive list, so a transient would need an uninstall change for no benefit. Saved
	 * with autoload off.
	 *
	 * @since 2.5.0
	 * @var string
	 */
	public const CACHE_OPTION = 'plume_wp_ai_connected';

	/**
	 * How long an answer is kept, in seconds.
	 *
	 * Long enough that reloading the screen does not ask the providers again, short enough
	 * that a person back from the Connectors screen sees what they did. It is not a
	 * promise that the answer is live.
	 *
	 * @since 2.5.0
	 * @var int
	 */
	private const CACHE_TTL = 60;

	/**
	 * Inject the factory, whose `ai_client_present()` is the one test seam for "does this
	 * site have the AI Client".
	 *
	 * @since 2.5.0
	 * @param ProviderFactory $factory Factory that knows whether the AI Client is there.
	 */
	public function __construct( private readonly ProviderFactory $factory ) {}

	/**
	 * What the Providers tab may say about Connectors.
	 *
	 * `present` is false on WordPress 6.9, wherever `PLUME_FORCE_LOCAL_KEY_STORAGE` is
	 * defined (tested with `defined()` alone, as `ProviderPrompt` does) and while the site
	 * waits for a choice of connection, when no AI service is contacted. Then nothing else is
	 * asked. `url` is Core's Connectors screen, or '' for someone who cannot open it.
	 * `source` is '' unless the provider is connected.
	 *
	 * `image_ais` lists the other connected AIs that make pictures, so that one can be chosen
	 * for them. Google and OpenAI are not in it: they always have a choice of their own.
	 *
	 * @since 2.5.0
	 * @since NEXT_VERSION Adds `image_ais`.
	 * @return array{present: bool, url: string, providers: array<string,array{connected: bool, source: string}>, image_ais: list<array{value: string, label: string}>}
	 */
	public function data(): array {
		if ( ! $this->factory->ai_client_present() || defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) || Connection::must_choose() ) {
			return [
				'present'   => false,
				'url'       => '',
				'providers' => [],
				'image_ais' => [],
			];
		}

		$connected = $this->connected();
		$providers = [];
		foreach ( self::PROVIDERS as $slug => $connector_id ) {
			$providers[ $slug ] = [
				'connected' => $connected[ $slug ],
				'source'    => $connected[ $slug ] ? $this->source( $connector_id ) : '',
			];
		}

		return [
			'present'   => true,
			'url'       => current_user_can( ProviderPrompt::CONNECTORS_CAP ) ? admin_url( ProviderPrompt::CONNECTORS_PAGE ) : '',
			'providers' => $providers,
			'image_ais' => $this->image_ais(),
		];
	}

	/**
	 * The name a connector gives itself. The text comes from another plugin.
	 *
	 * @since NEXT_VERSION
	 * @param string $id Connector id.
	 * @return string The name, or the id when it has none.
	 */
	public function name( string $id ): string {
		$connector = $this->connectors()[ $id ] ?? null;
		$name      = is_array( $connector ) ? sanitize_text_field( (string) ( $connector['name'] ?? '' ) ) : '';

		return '' === $name ? $id : $name;
	}

	/**
	 * Every connected AI that makes pictures, by name. It may ask each one.
	 *
	 * @since NEXT_VERSION
	 * @return array<string,string> Connector id => name.
	 */
	public function picture_ais(): array {
		$found = [];
		foreach ( $this->ready_providers() as $id ) {
			if ( $this->factory->connector_can_picture( $id ) ) {
				$found[ $id ] = $this->name( $id );
			}
		}

		return $found;
	}

	/**
	 * The other connected AIs that make pictures, as choices.
	 *
	 * @since NEXT_VERSION
	 * @return list<array{value: string, label: string}>
	 */
	private function image_ais(): array {
		$choices = [];
		foreach ( array_diff_key( $this->picture_ais(), array_flip( self::PROVIDERS ) ) as $id => $name ) {
			$choices[] = [
				'value' => ProviderFactory::CONNECTOR_PREFIX . $id,
				'label' => $name,
			];
		}

		return $choices;
	}

	/**
	 * Whether an AI provider has what it needs to be asked, without asking it.
	 *
	 * Any `ai_provider` connector counts, not only Plume's three: it has to be registered with
	 * the AI Client and either need no key or have one in an environment variable, a constant
	 * or the setting core saves it in. Nothing is requested, so a screen may call this before
	 * anyone has pressed a button. It says nothing about whether the key works.
	 *
	 * @since 2.7.0
	 * @param string $id Connector id to ask about.
	 * @return bool
	 */
	public function has_ready_provider( string $id ): bool {
		return in_array( $id, $this->ready_providers(), true );
	}

	/**
	 * Whether an AI other than Claude is ready to be asked, which might make pictures.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function has_other_provider(): bool {
		return [] !== array_diff( $this->ready_providers(), [ self::ROUTE_PROVIDER ] );
	}

	/**
	 * The connector ids that are ready to be asked.
	 *
	 * @since 2.7.0
	 * @return string[]
	 */
	private function ready_providers(): array {
		if ( ! $this->factory->ai_client_present() || defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) ) {
			return [];
		}

		$ready = [];
		foreach ( $this->connectors() as $id => $connector ) {
			$id = (string) $id;
			if ( ! is_array( $connector ) || 'ai_provider' !== ( $connector['type'] ?? '' ) || ! $this->registered( $id ) ) {
				continue;
			}

			$auth    = is_array( $connector['authentication'] ?? null ) ? $connector['authentication'] : [];
			$setting = $auth['setting_name'] ?? '';
			if ( 'none' === ( $auth['method'] ?? '' )
				|| 'connectors' !== $this->source( $id )
				|| ( is_string( $setting ) && '' !== $setting && '' !== (string) get_option( $setting, '' ) ) ) {
				$ready[] = $id;
			}
		}

		return $ready;
	}

	/**
	 * Cached result of wp_get_connectors() for this instance's lifetime.
	 *
	 * @since 2.7.0
	 * @var array<mixed>|null
	 */
	private ?array $connectors_cache = null;

	/**
	 * Every connector core knows. Its own method so the tests can answer for core.
	 *
	 * The result is kept for the lifetime of this object: wp_get_connectors() may read
	 * options once per connector when source() is called, so a single cache prevents the
	 * list from being read several times within ready_providers() and connector_auth().
	 *
	 * @since 2.7.0
	 * @return array<mixed>
	 */
	protected function connectors(): array {
		if ( null === $this->connectors_cache ) {
			$this->connectors_cache = function_exists( 'wp_get_connectors' ) ? wp_get_connectors() : [];
		}
		return $this->connectors_cache;
	}

	/**
	 * Whether the AI Client has a provider under this id. A seam for the tests.
	 *
	 * @since 2.7.0
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	protected function registered( string $connector_id ): bool {
		return Client::provider_registered( $connector_id );
	}

	/**
	 * Which providers are connected, from the kept answer or a fresh one.
	 *
	 * A probe that fails counts as "not connected" and is kept like any other answer, so a
	 * broken provider cannot be asked again on every load. The stored value is checked
	 * strictly and a malformed one is ignored, so nothing but a fresh, well-formed answer
	 * is ever trusted.
	 *
	 * @since 2.5.0
	 * @return array<string,bool>
	 */
	private function connected(): array {
		$now  = time();
		$kept = $this->kept_answers( get_option( self::CACHE_OPTION, [] ), $now );
		if ( null !== $kept ) {
			return $kept;
		}

		$fresh = [];
		foreach ( self::PROVIDERS as $slug => $connector_id ) {
			$fresh[ $slug ] = $this->probe( $connector_id );
		}

		update_option(
			self::CACHE_OPTION,
			[
				'at' => $now,
				'ok' => $fresh,
			],
			false
		);

		return $fresh;
	}

	/**
	 * The stored answers, if they are well formed and still fresh.
	 *
	 * @since 2.5.0
	 * @param mixed $stored Whatever the option holds.
	 * @param int   $now    Current Unix time.
	 * @return array<string,bool>|null Null when there is nothing trustworthy to use.
	 */
	private function kept_answers( $stored, int $now ): ?array {
		if ( ! is_array( $stored ) || ! isset( $stored['at'], $stored['ok'] ) || ! is_int( $stored['at'] ) || ! is_array( $stored['ok'] ) ) {
			return null;
		}

		$age = $now - $stored['at'];
		if ( $age < 0 || $age >= self::CACHE_TTL ) {
			return null;
		}

		$kept = [];
		foreach ( array_keys( self::PROVIDERS ) as $slug ) {
			if ( ! isset( $stored['ok'][ $slug ] ) || ! is_bool( $stored['ok'][ $slug ] ) ) {
				return null;
			}
			$kept[ $slug ] = $stored['ok'][ $slug ];
		}

		return $kept;
	}

	/**
	 * Ask core, uncached, whether one connector is configured.
	 *
	 * Its own method so the tests answer for core without defining a global function or
	 * class that would outlive the test. Only `connected()` should call it.
	 *
	 * @since 2.5.0
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	protected function probe( string $connector_id ): bool {
		return Client::provider_configured( $connector_id );
	}

	/**
	 * Where a connected provider's key comes from, as an enum.
	 *
	 * Core's order, which `_wp_connectors_get_api_key_source()` uses: an environment
	 * variable, then a constant, then the rest. That function is `@access private`, so the
	 * names are re-derived from what `wp_get_connectors()` publishes. A name is looked up
	 * only if it is a plain upper case identifier, and a value is only tested for being
	 * empty. It is never stored, returned or logged.
	 *
	 * `connectors` means "configured, and not from the server": a key saved on core's
	 * Connectors screen, or a registry authenticated some other way.
	 *
	 * @since 2.5.0
	 * @param string $connector_id Core's connector id.
	 * @return string 'env', 'constant' or 'connectors'.
	 */
	private function source( string $connector_id ): string {
		$auth = $this->connector_auth( $connector_id );

		$env_var = $auth['env_var_name'] ?? null;
		if ( is_string( $env_var ) && $this->is_plain_name( $env_var ) ) {
			$env_value = getenv( $env_var );
			if ( is_string( $env_value ) && '' !== $env_value ) {
				return 'env';
			}
		}

		$constant = $auth['constant_name'] ?? null;
		if ( is_string( $constant ) && $this->is_plain_name( $constant ) && defined( $constant ) ) {
			$const_value = constant( $constant );
			if ( is_string( $const_value ) && '' !== $const_value ) {
				return 'constant';
			}
		}

		return 'connectors';
	}

	/**
	 * The `authentication` array core publishes for a connector, or an empty one.
	 *
	 * Its own method so the tests can name the variable and constant without stubbing
	 * `wp_get_connectors()`, whose Brain Monkey stub would outlive the test.
	 *
	 * @since 2.5.0
	 * @param string $connector_id Core's connector id.
	 * @return array<mixed>
	 */
	protected function connector_auth( string $connector_id ): array {
		$connectors = $this->connectors();
		$auth       = $connectors[ $connector_id ]['authentication'] ?? [];

		return is_array( $auth ) ? $auth : [];
	}

	/**
	 * Whether a name is a plain upper case identifier, safe to look up as it stands.
	 *
	 * @since 2.5.0
	 * @param string $name Candidate environment variable or constant name.
	 * @return bool
	 */
	private function is_plain_name( string $name ): bool {
		return 1 === preg_match( '/\A[A-Z][A-Z0-9_]*\z/', $name );
	}
}
