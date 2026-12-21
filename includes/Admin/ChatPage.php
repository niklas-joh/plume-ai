<?php
/**
 * Admin page rendering the main AI chat interface.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Core\Connection;
use Plume\Core\ModuleRegistry;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ManagedDefaults;
use Plume\Providers\ModelLabels;
use Plume\Providers\ProviderFactory;
use Plume\Proxy\RegionRefusal;
use Plume\Proxy\SiteRegistration;
use Plume\Rest\StreamingCapability;
use Plume\Settings\ProviderSettings;
use Plume\Telemetry\Consent;
use Plume\Telemetry\Telemetry;
use Plume\Tiers\CreditStatus;
use Plume\Tiers\TierManager;
use Plume\Tiers\UsageTracker;
use Plume\Tools\PostTypeCaps;
use Plume\Tools\ToolRegistry;
use Plume\Voice\SiteVoice;

/**
 * Renders the Plume chat admin page.
 *
 * Outputs a React mount point and enqueues the shared admin bundle with
 * localised data that includes the default model label for the UI header.
 */
class ChatPage {

	/**
	 * Output the page markup and enqueue all required assets.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public static function render(): void {
		self::enqueue_assets();
		echo '<div id="plume-chat" class="plume-page"></div>';
	}

	/**
	 * Enqueue the admin script and stylesheet, and localise runtime data.
	 *
	 * Resolves the default model label via default_model_label(). While the first
	 * card is due, nothing that could ask the model catalogue is resolved, so no
	 * request leaves the site before an administrator has chosen.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Localises `streaming` (see StreamingCapability::for_client()).
	 * @since NEXT_VERSION Localises `connection`, `chatEnabled`, `voice`, `links` and `credits`.
	 * @return void
	 */
	private static function enqueue_assets(): void {
		$asset_file = PLUME_DIR . 'assets/admin/index.asset.php';
		$asset      = file_exists( $asset_file )
			? require $asset_file
			: [
				'dependencies' => [],
				'version'      => PLUME_VERSION,
			];

		wp_enqueue_script(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.js',
			array_merge( $asset['dependencies'], [ 'wp-element', 'wp-i18n', 'wp-api-fetch' ] ),
			$asset['version'],
			true
		);

		wp_set_script_translations( 'plume-admin', 'plume', PLUME_DIR . 'languages' );

		$settings = new ProviderSettings();
		$factory  = new ProviderFactory( $settings );
		$tier     = TierManager::get_user_tier();

		$stored_slug = (string) get_option( 'plume_default_provider', 'claude' );
		if ( '' === $stored_slug ) {
			$stored_slug = 'claude';
		}
		$connection = self::connection_data( $stored_slug, $factory, $settings, $tier );

		$default_slug        = $stored_slug;
		$default_model_label = '';
		$chat_model          = '';
		if ( ! $connection['showCard'] ) {
			// TEMPORARY(#1020): a stored default the managed service no longer serves
			// resolves to Claude here, as in send_message(), so the label and the
			// preselected provider describe what a chat really uses.
			// On removal: use the stored slug directly; resolve_text_slug() then returns it unchanged.
			$default_slug        = $factory->resolve_text_slug( $stored_slug, $tier );
			$default_model_label = self::default_model_label( $default_slug, $factory, $settings, $tier );

			$offered    = self::offered_models( $default_slug, $factory, $tier );
			$chat_model = (string) get_option( 'plume_chat_model', '' );
			if ( isset( $offered[ $chat_model ] ) ) {
				$default_model_label = $offered[ $chat_model ];
			} else {
				$chat_model = '';
			}
		}

		wp_localize_script(
			'plume-admin',
			'plumeData',
			[
				'nonce'             => wp_create_nonce( 'wp_rest' ),
				'restUrl'           => esc_url_raw( rest_url( 'plume/v1' ) ),
				'currentPostId'     => 0,
				'isPaid'            => TierManager::is_paid(),
				'siteTitle'         => get_bloginfo( 'name' ),
				'defaultModelLabel' => $default_model_label,
				'defaultProvider'   => $default_slug,
				'chatModel'         => $chat_model,
				'publishCaps'       => self::publish_caps(),
				'websiteUrl'        => PLUME_WEBSITE_URL,
				'settingsUrl'       => AdminMenu::settings_url(),
				'creditStatus'      => CreditStatus::for_user(),
				'credits'           => self::credits_left( $connection ),
				'flowUrls'          => AdminMenu::flow_urls(),
				'streaming'         => StreamingCapability::for_client(),
				'connection'        => $connection,
				'chatEnabled'       => ( new ModuleRegistry() )->is_enabled( 'chat' ),
				'voice'             => self::voice_data( get_current_user_id() ),
				'links'             => AdminMenu::home_links(),
			]
		);

		wp_enqueue_style(
			'plume-admin',
			PLUME_URL . 'assets/admin/index.css',
			[ 'wp-components' ],
			$asset['version']
		);
	}

	/**
	 * Credits left this month, for the badge on the chat home.
	 *
	 * Null when chat does not spend Plume credits, when there is no limit, and
	 * while the first card is due.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $connection Result of connection_data().
	 * @return array{left: int, limit: int}|null
	 */
	private static function credits_left( array $connection ): ?array {
		if ( $connection['showCard'] || ! $connection['usesPlume'] ) {
			return null;
		}

		$usage = UsageTracker::get_usage();
		$limit = (int) ( $usage['limit'] ?? 0 );

		return $limit > 0
			? [
				'left'  => (int) $usage['remaining'],
				'limit' => $limit,
			]
			: null;
	}

	/**
	 * The models chat may ask a provider for, as `GET /providers` lists them.
	 *
	 * A saved model that is no longer on the list stays saved and is not sent.
	 *
	 * @since NEXT_VERSION
	 * @param string          $slug    Provider slug.
	 * @param ProviderFactory $factory Provider factory.
	 * @param string          $tier    Current site tier slug.
	 * @return array<string, string> Model id => label.
	 */
	private static function offered_models( string $slug, ProviderFactory $factory, string $tier ): array {
		if ( '' === (string) get_option( 'plume_chat_model', '' ) ) {
			return [];
		}

		try {
			$models = $factory->make( $slug )->get_models();
			if ( ! $factory->is_managed_route( $slug, $tier ) ) {
				return $models;
			}
			return ManagedCatalogue::is_enabled( $slug, $tier )
				? ManagedCatalogue::labelled_models( $slug, $tier, $models )
				: [];
		} catch ( \Throwable $e ) {
			return [];
		}
	}

	/**
	 * How the site reaches a model, for the first card and the notices on the home.
	 *
	 * Reads options only.
	 *
	 * @since NEXT_VERSION
	 * @param string           $slug     Stored default provider slug.
	 * @param ProviderFactory  $factory  Provider factory.
	 * @param ProviderSettings $settings Provider settings holding the API keys.
	 * @param string           $tier     Current site tier slug.
	 * @return array{route: string, showCard: bool, canChoose: bool, usesPlume: bool, hasOwnKey: bool, hasAiClient: bool, askUsage: bool, freeCredits: int, problem: string, regionBlocked: bool, regionMessage: string}
	 */
	private static function connection_data( string $slug, ProviderFactory $factory, ProviderSettings $settings, string $tier ): array {
		$route      = Connection::get();
		$can_choose = current_user_can( 'manage_options' );
		// `connect` only asks for the card to be drawn; choosing goes through a REST route.
		$asked      = isset( $_GET['connect'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display argument.
		$uses_plume = $factory->is_managed_route( $slug, $tier );

		$failure = ( $uses_plume && ! SiteRegistration::is_registered() ) ? SiteRegistration::get_permanent_failure() : null;

		$region_blocked = RegionRefusal::is_flagged();

		return [
			'route'         => $route,
			'showCard'      => Connection::needs_choice() || ( '' === $route && $can_choose && $asked ),
			'canChoose'     => $can_choose,
			'usesPlume'     => $uses_plume,
			'hasOwnKey'     => $settings->has_any_key(),
			'hasAiClient'   => $factory->ai_client_present(),
			'askUsage'      => Telemetry::is_available() && Consent::UNSET === Consent::get(),
			'freeCredits'   => UsageTracker::FREE_CREDITS,
			'problem'       => null === $failure ? '' : (string) $failure['message'],
			'regionBlocked' => $region_blocked,
			'regionMessage' => $region_blocked ? RegionRefusal::message() : '',
		];
	}

	/**
	 * What the line about voice and language needs.
	 *
	 * @since NEXT_VERSION
	 * @param int $user_id Current user ID.
	 * @return array{saved: bool, language: string, locale: string} `language` is what the owner typed, or empty.
	 */
	private static function voice_data( int $user_id ): array {
		$voice = SiteVoice::get();
		foreach ( SiteVoice::normalise( get_user_meta( $user_id, 'plume_voice', true ) ) as $key => $value ) {
			if ( '' !== $value ) {
				$voice[ $key ] = $value;
			}
		}

		return [
			'saved'    => [] !== array_filter( $voice, static fn( string $value ): bool => '' !== trim( $value ) ),
			'language' => trim( $voice['language'] ?? '' ),
			'locale'   => (string) get_locale(),
		];
	}

	/**
	 * Resolve the label shown for the "Plugin default" model choice.
	 *
	 * Reflects the model a request with no explicit model really uses. With an own API
	 * key (or Ollama) the plugin calls the provider directly and uses its default model.
	 * Without a key the request goes through the managed proxy, whose default depends
	 * on the tier (see ManagedDefaults). Falls back to a readable name for the model id
	 * (never the raw id), then the provider name, and to a translated 'AI' if the
	 * provider cannot be created.
	 *
	 * @since 2.0.0
	 * @param string           $slug     Default provider slug.
	 * @param ProviderFactory  $factory  Provider factory.
	 * @param ProviderSettings $settings Provider settings holding the API keys.
	 * @param string           $tier     Current site tier slug.
	 * @return string Human-readable model label.
	 */
	private static function default_model_label( string $slug, ProviderFactory $factory, ProviderSettings $settings, string $tier ): string {
		try {
			$provider = $factory->make( $slug );

			if ( 'ollama' !== $slug && ! $settings->has_key( $slug ) ) {
				$managed_id = ManagedDefaults::model_id( $slug, $tier );
				if ( null !== $managed_id ) {
					return ManagedDefaults::label( $managed_id ) ?? ModelLabels::for_id( $managed_id );
				}
			}

			$model_id = $provider->get_default_model();
			if ( '' === $model_id ) {
				return ucfirst( $slug );
			}

			// A provider that lists a model under its own id (Ollama) has no display name for it.
			$label = $provider->get_models()[ $model_id ] ?? $model_id;
			return $label === $model_id ? ModelLabels::for_id( $model_id ) : $label;
		} catch ( \Throwable $e ) {
			return __( 'AI', 'plume' );
		}
	}

	/**
	 * Map each writable post type to whether the current user may publish it.
	 *
	 * The plan review card uses this to offer only the statuses the user can act on:
	 * a Contributor holds edit_posts but not publish_posts, so offering them
	 * "Published" would only produce a 403 when they confirmed the plan.
	 *
	 * @since 1.13.2
	 * @return array<string, bool> Post type slug => whether publishing is permitted.
	 */
	private static function publish_caps(): array {
		$caps = [];

		foreach ( ( new ToolRegistry() )->allowed_post_types() as $post_type ) {
			$type_caps = PostTypeCaps::resolve( (string) $post_type );
			if ( null === $type_caps ) {
				continue;
			}
			$caps[ (string) $post_type ] = current_user_can( $type_caps['publish'] );
		}

		return $caps;
	}
}
