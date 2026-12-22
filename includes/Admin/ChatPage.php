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
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Modules\Images\ProviderPrompt;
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
 * Outputs a React mount point and enqueues the shared admin bundle with the
 * localised data the chat screen starts from.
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
	 * While the first card is due, nothing that could ask the model catalogue is
	 * resolved, so no request leaves the site before an administrator has chosen.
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

		$stored_slug = ProviderFactory::default_slug();
		$connection  = self::connection_data();

		$default_slug = $stored_slug;
		$chat_model   = '';
		// On the connected route neither means anything, and the catalogue is the service's.
		if ( ! $connection['showCard'] && ! $connection['usesConnected'] ) {
			// TEMPORARY(#1020): a stored default the managed service no longer serves
			// resolves to Claude here, as in send_message(), so the preselected
			// provider is the one a chat really uses.
			// On removal: use the stored slug directly; resolve_text_slug() then returns it unchanged.
			$default_slug = $factory->resolve_text_slug( $stored_slug, $tier );

			$offered    = self::offered_models( $default_slug, $factory, $tier );
			$chat_model = (string) get_option( 'plume_chat_model', '' );
			if ( ! isset( $offered[ $chat_model ] ) ) {
				$chat_model = '';
			}
		}

		wp_localize_script(
			'plume-admin',
			'plumeData',
			[
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'restUrl'         => esc_url_raw( rest_url( 'plume/v1' ) ),
				'currentPostId'   => 0,
				'isPaid'          => TierManager::is_paid(),
				'siteTitle'       => get_bloginfo( 'name' ),
				'defaultProvider' => $default_slug,
				'chatModel'       => $chat_model,
				'publishCaps'     => self::publish_caps(),
				'websiteUrl'      => PLUME_WEBSITE_URL,
				'settingsUrl'     => AdminMenu::settings_url(),
				'creditStatus'    => CreditStatus::for_user(),
				'credits'         => self::credits_left( $connection ),
				'flowUrls'        => AdminMenu::flow_urls(),
				'streaming'       => StreamingCapability::for_client(),
				'connection'      => $connection,
				'chatEnabled'     => ( new ModuleRegistry() )->is_enabled( 'chat' ),
				'voice'           => self::voice_data( get_current_user_id() ),
				'links'           => AdminMenu::home_links(),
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
	 * How the site reaches a model, for the first card, the notices on the home, Settings and
	 * "Plan and usage".
	 *
	 * Reads options and core's connector list only, so nothing leaves the site.
	 *
	 * @since NEXT_VERSION
	 * @return array{route: string, showCard: bool, canChoose: bool, usesPlume: bool, hasOwnKey: bool, hasAiClient: bool, askUsage: bool, freeCredits: int, problem: string, regionBlocked: bool, regionMessage: string, providerReady: bool, anyProviderReady: bool, connectorsUrl: string, usesConnected: bool, usesOllama: bool, isPro: bool}
	 */
	public static function connection_data(): array {
		$settings   = new ProviderSettings();
		$factory    = new ProviderFactory( $settings );
		$tier       = TierManager::get_user_tier();
		$slug       = ProviderFactory::default_slug();
		$route      = Connection::get();
		$can_choose = current_user_can( 'manage_options' );
		// `connect` only asks for the card to be drawn; choosing goes through a REST route.
		$asked      = isset( $_GET['connect'] ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display argument.
		$connected  = $factory->uses_connected_provider();
		$uses_plume = ! $connected && $factory->is_managed_route( $slug, $tier );

		$failure = ( $uses_plume && ! SiteRegistration::is_registered() ) ? SiteRegistration::get_permanent_failure() : null;

		$region_blocked = RegionRefusal::is_flagged();
		$connectors     = new Connectors( $factory );

		return [
			'route'            => $route,
			'showCard'         => Connection::needs_choice() || ( '' === $route && $can_choose && $asked ),
			'canChoose'        => $can_choose,
			'usesPlume'        => $uses_plume,
			'hasOwnKey'        => $settings->has_any_key(),
			'hasAiClient'      => $factory->ai_client_present(),
			'askUsage'         => Telemetry::is_available() && Consent::UNSET === Consent::get(),
			'freeCredits'      => UsageTracker::FREE_CREDITS,
			'problem'          => null === $failure ? '' : (string) $failure['message'],
			'regionBlocked'    => $region_blocked,
			'regionMessage'    => $region_blocked ? RegionRefusal::message() : '',
			// Whether Claude is ready, which draws the second choice.
			'providerReady'    => $connectors->has_ready_provider( Connectors::ROUTE_PROVIDER ),
			// Whether any provider is, which one-shot text on Plume credits uses.
			'anyProviderReady' => $connectors->has_ready_provider(),
			'connectorsUrl'    => $factory->ai_client_present() && ! defined( 'PLUME_FORCE_LOCAL_KEY_STORAGE' ) && current_user_can( ProviderPrompt::CONNECTORS_CAP )
				? admin_url( ProviderPrompt::CONNECTORS_PAGE )
				: '',
			'usesConnected'    => $connected,
			'usesOllama'       => 'ollama' === $slug,
			'isPro'            => LicencePanel::pro_is_active(),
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
	 * Map each writable post type to whether the current user may publish it.
	 *
	 * The plan review uses this to offer only the statuses the user can act on:
	 * a Contributor holds edit_posts but not publish_posts, so offering them
	 * "Published" would only produce a 403 when they confirmed the plan.
	 *
	 * @since 1.13.2
	 * @since NEXT_VERSION Public, so the block editor sidebar gets the same list.
	 * @return array<string, bool> Post type slug => whether publishing is permitted.
	 */
	public static function publish_caps(): array {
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
