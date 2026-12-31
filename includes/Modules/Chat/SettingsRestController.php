<?php
/**
 * REST controller for reading and updating plugin settings.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Access;
use Plume\Core\Connection;
use Plume\Core\OwnKeyEnding;
use Plume\Core\RestApi;
use Plume\Modules\Images\ProviderPrompt;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Proxy\ProxyClient;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\TierManager;
use Plume\Tools\OutsideApps;
use Plume\Tools\OutsideServer;
use Plume\Tools\ToolPermissions;
use Plume\Voice\SiteVoice;

/**
 * REST controller for plugin settings. Registered by Core\Plugin.
 *
 * Routes:
 *   GET  /plume/v1/settings — returns all plugin settings (api_keys masked).
 *   POST /plume/v1/settings — saves plugin settings.
 *   GET  /plume/v1/settings/connectors — which providers WordPress's Connectors screen has set up.
 *
 * All routes require the `manage_options` capability.
 */
class SettingsRestController {

	/**
	 * Register the /settings REST routes.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function register_routes(): void {
		$can_manage = RestApi::require_cap( 'manage_options' );

		RestApi::register(
			'/settings',
			$can_manage,
			[
				[
					'methods'  => \WP_REST_Server::READABLE,
					'callback' => [ $this, 'get_settings' ],
				],
				[
					'methods'  => \WP_REST_Server::CREATABLE,
					'callback' => [ $this, 'save_settings' ],
					'args'     => [
						// No `default`, as below.
						'other_ai_apps'         => [ 'type' => 'boolean' ],
						// Application passwords of the person's apps that may approve on Plume's card.
						'other_ai_apps_allowed' => [
							'type'  => 'array',
							'items' => [ 'type' => 'string' ],
						],
						// Core refuses any other value with a 400. No `default`, as below.
						'who_can_use'           => [
							'type' => 'string',
							'enum' => Access::levels(),
						],
						// The choices include whichever AIs are connected in WordPress, so this is a
						// callback and not an `enum`. No `default`: save_settings() guards on null,
						// so a default would rewrite the option on every unrelated save.
						'image_provider'        => [
							'type'              => 'string',
							'validate_callback' => static fn( $value ) => is_string( $value ) && ProviderFactory::is_image_choice( $value )
								? true
								: new \WP_Error( 'rest_invalid_param', __( 'That AI cannot be chosen for pictures.', 'plume' ), [ 'status' => 400 ] ),
						],
						// What the assistant may do without asking, per action. The same schema
						// rules as above: a nested `enum` and no callbacks, so core refuses an
						// unknown action or mode with a 400 before save_settings() runs.
						'tool_permissions'      => [
							'type'                 => 'object',
							'properties'           => array_fill_keys(
								array_keys( ToolPermissions::actions() ),
								[
									'type' => 'string',
									'enum' => ToolPermissions::MODES,
								]
							),
							'additionalProperties' => false,
						],
					],
				],
			]
		);

		RestApi::register(
			'/settings/connectors',
			$can_manage,
			[
				'methods'  => \WP_REST_Server::READABLE,
				'callback' => [ $this, 'get_connectors' ],
			]
		);
	}

	// ── GET /settings/connectors ──────────────────────────────────────────────

	/**
	 * Which of Plume's providers are also connected in WordPress, and where each key lives.
	 *
	 * A route of its own, so that loading the Settings screen never waits on a provider:
	 * the answer can cost a model-list request per connected provider. It is a GET that
	 * writes one option (the answers, kept for a minute and not autoloaded), takes no
	 * arguments and returns booleans and an enum only, never a key.
	 *
	 * @since 2.5.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public function get_connectors( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP_REST_Server callback signature.
		return rest_ensure_response( $this->make_connectors()->data() );
	}

	// ── GET handler ───────────────────────────────────────────────────────────

	/**
	 * Returns all plugin settings. API key values are masked if set.
	 *
	 * Response includes `is_paid` (bool) indicating whether the site tier is
	 * anything other than free, and `managed_providers` (string[]|null), the providers
	 * the Plume service serves for this tier (null on pro_byok).
	 *
	 * @since 2.3.0 Adds `telemetry_consent` and `telemetry_available`; `enabled_modules`
	 *                     includes modules enabled by default.
	 * @since 2.4.0 Adds `api_key_sources` ('env', 'stored' or '' per provider).
	 * @since 2.7.0 A key a choice of connection set aside still reads as set.
	 * @since NEXT_VERSION Adds `who_can_use`, `other_ai_apps`, `other_ai_apps_server`, `other_ai_apps_list` and `other_ai_apps_allowed`.
	 * @since 2.4.0 Adds `image_route` (`automatic`, `show`, `url`), which says whether
	 *                     to offer Automatic as the image provider and a link to WordPress's
	 *                     Connectors screen.
	 * @since NEXT_VERSION `image_route` is (`show`, `url`), and `image_provider` is '' when
	 *                     nothing is chosen.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response
	 */
	public function get_settings( \WP_REST_Request $request ): \WP_REST_Response { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Required by WP_REST_Server callback signature.
		$provider_settings = $this->make_provider_settings();
		$tier              = TierManager::get_user_tier();

		$image_factory = new ProviderFactory( $provider_settings );

		$api_keys        = [];
		$api_key_sources = [];
		foreach ( ProviderFactory::PROXY_CAPABLE as $p ) {
			// key_source(), so that a saved key the site no longer writes with can still be
			// replaced or removed.
			$api_key_sources[ $p ] = $provider_settings->key_source( $p );
			$api_keys[ $p ]        = $this->mask_key( '' !== $api_key_sources[ $p ] );
		}
		$api_keys['ollama_url'] = sanitize_text_field( (string) get_option( 'plume_ollama_url', '' ) );

		$other_ai_apps = OutsideServer::is_on();

		$data = [
			'default_provider'     => sanitize_text_field( (string) get_option( 'plume_default_provider', 'claude' ) ),
			// The model chat asks the default provider for; '' is that provider's default.
			'chat_model'           => sanitize_text_field( (string) get_option( 'plume_chat_model', '' ) ),
			// The choice that is really used, so the Settings select never shows another.
			'image_provider'       => sanitize_text_field( $image_factory->image_choice() ),
			'image_provider_label' => $image_factory->image_label(),
			'image_route'          => ProviderPrompt::data( $image_factory ),
			'site_voice'           => sanitize_textarea_field( SiteVoice::get_free_text() ),
			// From the registry, so modules never saved report their default state.
			'enabled_modules'      => array_keys( array_filter( ( new \Plume\Core\ModuleRegistry() )->get_all() ) ),
			'api_keys'             => $api_keys,
			// Where each key comes from: 'env', 'stored' or ''. The screen hides Remove
			// for an 'env' key, which only the server can change.
			'api_key_sources'      => $api_key_sources,
			'allowed_post_types'   => \get_option( 'plume_allowed_post_types', [ 'post', 'page' ] ),
			'available_post_types' => $this->get_public_post_types(),
			'enable_write_tools'   => (bool) \get_option( 'plume_enable_write_tools', true ),
			// The assistant's permission list: one row per action with its mode (never, ask or allow).
			'tool_permissions'     => $this->tool_permission_rows(),
			// Who may use Plume: one of Access::levels().
			'who_can_use'          => Access::level(),
			// Whether other AI apps may read this site and suggest changes, and how one connects.
			'other_ai_apps'        => $other_ai_apps,
			'other_ai_apps_server' => OutsideServer::how_to_connect(),
			'share_usage_stats'    => ProxyClient::shares_usage_stats(),
			// Note: intentionally snake_case to match WP REST convention; JS reads this as `settings.is_paid`.
			'is_paid'              => TierManager::is_paid(),
			// Providers the Plume service serves; null on pro_byok (no restriction). The
			// settings screen disables the others unless the site has its own key.
			'managed_providers'    => 'pro_byok' === $tier ? null : ManagedCatalogue::get( $tier )['enabled_providers'],
			// Usage sharing: 'unset', 'yes' or 'no', and whether it can be turned on here.
			'telemetry_consent'    => Consent::get(),
			'telemetry_available'  => Telemetry::is_available(),
		];

		// The person's own apps only: nobody allows an app for someone else.
		$apps = $other_ai_apps ? OutsideApps::listed( get_current_user_id() ) : [
			'apps'    => [],
			'allowed' => [],
		];

		$data['other_ai_apps_list']    = $apps['apps'];
		$data['other_ai_apps_allowed'] = $apps['allowed'];

		return rest_ensure_response( $data );
	}

	// ── POST handler ──────────────────────────────────────────────────────────

	/**
	 * Saves plugin settings from the request body.
	 *
	 * @since 2.3.0 Accepts `telemetry_consent` ('yes' or 'no') and `telemetry_source`.
	 * @since 2.4.0 An empty `api_keys` entry removes that provider's stored key.
	 * @since 2.4.0 Accepts telemetry_source 'dashboard'.
	 * @since 2.6.0 Accepts `chat_model`; a new default provider clears it.
	 * @since 2.7.0 Kept while chat stays on Claude connected in WordPress.
	 * @since 2.7.0 Refuses a first Claude key or Ollama address with `own_key_closed`
	 *                     where WordPress can connect Claude, and saves nothing then.
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_settings( \WP_REST_Request $request ): \WP_REST_Response|\WP_Error {
		$provider_settings = $this->make_provider_settings();
		$json_params       = $request->get_json_params();
		$params            = ! empty( $json_params ) ? $json_params : [];

		// Before anything is written, so that a refused request changes nothing.
		$refusal = $this->refuse_new_own_key( $request );
		if ( null !== $refusal ) {
			return $refusal;
		}

		// Scalar options. Provider/model choice and API keys are deliberately
		// not tier-gated (WP.org Guideline 5) — the managed proxy enforces which
		// models each plan may use, service-side.
		$default_provider = $request->get_param( 'default_provider' );
		if ( null !== $default_provider ) {
			$default_provider = sanitize_text_field( (string) $default_provider );
			$changed          = (string) get_option( 'plume_default_provider', 'claude' ) !== $default_provider;
			update_option( 'plume_default_provider', $default_provider );
			// A model belongs to one provider, so another provider starts from its default. On a
			// connected Claude account Claude still answers, so the choice stays.
			if ( $changed && ! ( new ProviderFactory( $provider_settings ) )->uses_connected_provider() ) {
				update_option( 'plume_chat_model', '' );
			}
		}

		$chat_model = $request->get_param( 'chat_model' );
		if ( null !== $chat_model && is_scalar( $chat_model ) ) {
			update_option( 'plume_chat_model', sanitize_text_field( (string) $chat_model ) );
		}

		$image_provider = $request->get_param( 'image_provider' );
		if ( null !== $image_provider ) {
			update_option( 'plume_image_provider', sanitize_text_field( (string) $image_provider ) );
			// Someone who has just connected an AI must not wait out a kept "no".
			ProviderFactory::forget_image_support();
		}

		$site_voice = $request->get_param( 'site_voice' );
		// A non-scalar value (malformed client) is ignored rather than coerced.
		if ( null !== $site_voice && is_scalar( $site_voice ) ) {
			SiteVoice::save_free_text( (string) $site_voice );
		}

		// Module toggles — convert string list to boolean map matching ModuleRegistry.
		$enabled_modules = $request->get_param( 'enabled_modules' );
		if ( null !== $enabled_modules ) {
			$enabled_list = array_map( 'sanitize_text_field', (array) $enabled_modules );
			$all_slugs    = array_keys( ( new \Plume\Core\ModuleRegistry() )->get_all() );
			$bool_map     = [];
			foreach ( $all_slugs as $slug ) {
				$bool_map[ $slug ] = in_array( $slug, $enabled_list, true );
			}
			update_option( 'plume_modules', $bool_map );
		}

		// API keys — skip any that are the mask placeholder (i.e. unchanged). A value
		// that is empty after sanitising removes the stored key.
		$api_keys = $request->get_param( 'api_keys' );
		if ( is_array( $api_keys ) ) {
			$provider_map = ProviderFactory::PROXY_CAPABLE;

			foreach ( $provider_map as $provider ) {
				if ( ! isset( $api_keys[ $provider ] ) || '••••••' === $api_keys[ $provider ] ) {
					continue;
				}
				$key = sanitize_text_field( (string) $api_keys[ $provider ] );
				if ( '' === $key ) {
					$provider_settings->delete_api_key( $provider );
				} else {
					$provider_settings->set_api_key( $provider, $key );
				}
			}

			if ( isset( $api_keys['ollama_url'] ) && '••••••' !== $api_keys['ollama_url'] ) {
				update_option( 'plume_ollama_url', esc_url_raw( (string) $api_keys['ollama_url'] ) );
			}
		}

		if ( isset( $params['allowed_post_types'] ) && \is_array( $params['allowed_post_types'] ) ) {
			$sanitised = \array_map( 'sanitize_key', $params['allowed_post_types'] );
			$valid     = \array_keys( \get_post_types( [ 'public' => true ] ) );
			$sanitised = \array_values( \array_intersect( $sanitised, $valid ) );
			\update_option( 'plume_allowed_post_types', $sanitised );
		}

		if ( isset( $params['enable_write_tools'] ) ) {
			\update_option( 'plume_enable_write_tools', rest_sanitize_boolean( $params['enable_write_tools'] ) );
		}

		if ( isset( $params['tool_permissions'] ) && \is_array( $params['tool_permissions'] ) ) {
			foreach ( $params['tool_permissions'] as $action => $mode ) {
				ToolPermissions::set( (string) $action, (string) $mode );
			}
		}

		$who_can_use = $request->get_param( 'who_can_use' );
		if ( null !== $who_can_use ) {
			Access::set( (string) $who_can_use );
		}

		$other_ai_apps = $request->get_param( 'other_ai_apps' );
		if ( null !== $other_ai_apps ) {
			OutsideServer::set( rest_sanitize_boolean( $other_ai_apps ) );
		}
		$allowed_apps = $request->get_param( 'other_ai_apps_allowed' );
		if ( is_array( $allowed_apps ) ) {
			OutsideApps::allow( get_current_user_id(), array_map( 'sanitize_key', $allowed_apps ) );
		}

		if ( isset( $params['share_usage_stats'] ) ) {
			// Stored as 1/0, not true/false: on sites where the option was never saved,
			// get_option() returns false, so update_option( ..., false ) would return
			// early without writing and the opt-out would silently not take effect.
			\update_option( ProxyClient::OPTION_SHARE_USAGE_STATS, rest_sanitize_boolean( $params['share_usage_stats'] ) ? 1 : 0 );
		}

		$this->save_telemetry_consent( $request );

		// Note a new key or server at once, so that losing it is asked about.
		Connection::remember_own_route();

		return rest_ensure_response( [ 'saved' => true ] );
	}

	/**
	 * The error for a request that would add a Claude key or Ollama where none is taken any more.
	 *
	 * @since 2.7.0
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return \WP_Error|null Null when the request may be saved.
	 */
	private function refuse_new_own_key( \WP_REST_Request $request ): ?\WP_Error {
		$api_keys = $request->get_param( 'api_keys' );
		$api_keys = is_array( $api_keys ) ? $api_keys : [];

		$claude = isset( $api_keys['claude'] ) && '••••••' !== $api_keys['claude']
			&& '' !== sanitize_text_field( (string) $api_keys['claude'] );
		if ( $claude && ! OwnKeyEnding::accepts( 'claude' ) ) {
			return new \WP_Error(
				'own_key_closed',
				sprintf(
					/* translators: %s: Plume version, e.g. "3.0". */
					__( 'Plume takes no new Claude keys, because saved ones stop working in version %s, which is still to come. Connect Claude in WordPress instead.', 'plume' ),
					OwnKeyEnding::VERSION
				),
				[ 'status' => 400 ]
			);
		}

		// Choosing Ollama without an address would start using its default one.
		$ollama = 'ollama' === sanitize_text_field( (string) $request->get_param( 'default_provider' ) )
			|| ( isset( $api_keys['ollama_url'] ) && '••••••' !== $api_keys['ollama_url']
				&& '' !== esc_url_raw( (string) $api_keys['ollama_url'] ) );
		if ( $ollama && ! OwnKeyEnding::accepts( 'ollama' ) ) {
			return new \WP_Error(
				'own_key_closed',
				sprintf(
					/* translators: %s: Plume version, e.g. "3.0". */
					__( 'Plume takes no new Ollama addresses, because Ollama stops working in version %s, which is still to come.', 'plume' ),
					OwnKeyEnding::VERSION
				),
				[ 'status' => 400 ]
			);
		}

		return null;
	}

	/**
	 * Apply a usage-sharing choice from the request.
	 *
	 * Withdrawal ('no') is always accepted, even where telemetry is not available, so
	 * a site can always delete its install ID. 'yes' is accepted only where available.
	 * Any other value is ignored.
	 *
	 * @param \WP_REST_Request $request Incoming REST request.
	 * @return void
	 */
	private function save_telemetry_consent( \WP_REST_Request $request ): void {
		$consent = $request->get_param( 'telemetry_consent' );
		if ( ! is_string( $consent ) ) {
			return;
		}
		$source = $request->get_param( 'telemetry_source' );
		$source = is_string( $source ) && in_array( $source, Consent::SOURCES, true ) ? $source : 'settings';

		if ( Consent::NO === $consent ) {
			Consent::set( Consent::NO, $source );
		} elseif ( Consent::YES === $consent && Telemetry::is_available() ) {
			Consent::set( Consent::YES, $source );
		}
	}

	// ── Permission callback ───────────────────────────────────────────────────

	/**
	 * The permission list as rows for the Settings screen.
	 *
	 * @since 2.5.0
	 * @return array<int,array{action:string,label:string,description:string,mode:string}>
	 */
	private function tool_permission_rows(): array {
		$rows = [];
		foreach ( ToolPermissions::actions() as $action => $text ) {
			$rows[] = [
				'action'      => $action,
				'label'       => $text['label'],
				'description' => $text['description'],
				'mode'        => ToolPermissions::mode( $action ),
			];
		}
		return $rows;
	}

	// ── Helpers ───────────────────────────────────────────────────────────────

	/**
	 * Returns a mask placeholder if the key is set, or an empty string if not.
	 *
	 * @param bool $has_key Whether the provider has a key stored.
	 * @return string
	 */
	private function mask_key( bool $has_key ): string {
		return $has_key ? '••••••' : '';
	}

	/**
	 * Factory method for Connectors, overridable in tests.
	 *
	 * @since 2.5.0
	 * @return Connectors
	 */
	protected function make_connectors(): Connectors {
		return new Connectors( new ProviderFactory( $this->make_provider_settings() ) );
	}

	/**
	 * Factory method for ProviderSettings — overridable in tests.
	 *
	 * @return ProviderSettings
	 */
	protected function make_provider_settings(): ProviderSettings {
		return new ProviderSettings();
	}

	/**
	 * Returns all public post types as slug/label pairs.
	 *
	 * @return array<int, array{slug: string, label: string}>
	 */
	private function get_public_post_types(): array {
		$post_types = \get_post_types( [ 'public' => true ], 'objects' );
		$result     = [];
		foreach ( $post_types as $slug => $obj ) {
			$result[] = [
				'slug'  => $slug,
				'label' => $obj->labels->singular_name,
			];
		}
		return $result;
	}
}
