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

use Plume\Content\PostDrafting;
use Plume\Core\Connection;
use Plume\Core\ModuleRegistry;
use Plume\Core\OwnKeyEnding;
use Plume\Modules\Chat\StarterRunner;
use Plume\PageMake\PageCreation;
use Plume\PageMake\SamplePage;
use Plume\Providers\ManagedCatalogue;
use Plume\Providers\ProviderFactory;
use Plume\Providers\WordPressAi\Connectors;
use Plume\Providers\WordPressAi\ModelChoice;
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
use Plume\Tiers\WorkerConfig;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;
use Plume\Voice\SiteVoice;

/**
 * Renders the Plume chat admin page.
 *
 * Outputs a React mount point and enqueues the chat (`admin`) bundle with the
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
	 * Address of the chat home with the "Write a post" starter chosen.
	 *
	 * Every link that offers to write a post uses this, so they all appear and disappear together.
	 *
	 * @since 2.6.0
	 * @return string '' unless chat is on and the current user may have a post drafted.
	 */
	public static function write_url(): string {
		$allowed = ( new ModuleRegistry() )->is_enabled( 'chat' ) && PostDrafting::is_allowed( new ToolRegistry() );

		return $allowed ? esc_url_raw( admin_url( 'admin.php?page=plume&plume_starter=' . StarterRunner::WRITE_POST ) ) : '';
	}

	/**
	 * Enqueue the admin script and stylesheet, and localise runtime data.
	 *
	 * While the first card is due, nothing that could ask the model catalogue is
	 * resolved, so no request leaves the site before an administrator has chosen.
	 *
	 * @since 1.0.0
	 * @since 2.4.0 Localises `streaming` (see StreamingCapability::for_client()).
	 * @since 2.6.0 Localises `connection`, `chatEnabled`, `voice`, `links`, `credits`, `canDraftPosts` and `draftCredits`.
	 * @since NEXT_VERSION Localises `canMakePage` and `sampleUrl`.
	 * @return void
	 */
	private static function enqueue_assets(): void {
		ScreenAssets::enqueue_script( 'admin' );

		$settings = new ProviderSettings();
		$factory  = new ProviderFactory( $settings );
		$tier     = TierManager::get_user_tier();

		$stored_slug = ProviderFactory::default_slug();
		$connection  = self::connection_data();

		$default_slug = $stored_slug;
		$chat_model   = '';
		if ( ! $connection['showCard'] ) {
			// On the connected route Claude answers whatever the default provider is.
			if ( $connection['usesConnected'] ) {
				$offered = ModelChoice::offered();
			} else {
				// A stored default the managed service does not serve resolves to Claude
				// here, as in send_message(), so the preselected provider is the one a
				// chat really uses.
				$default_slug = $factory->resolve_text_slug( $stored_slug, $tier );
				$offered      = self::offered_models( $default_slug, $factory, $tier );
			}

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
				'sampleUrl'       => SamplePage::url( $connection ),
				'ownKeyEnding'    => OwnKeyEnding::for_credit_actions(),
				'chatEnabled'     => ( new ModuleRegistry() )->is_enabled( 'chat' ),
				'voice'           => self::voice_data( get_current_user_id() ),
				'links'           => AdminMenu::home_links(),
				'canDraftPosts'   => PostDrafting::is_allowed( new ToolRegistry() ),
				'canMakePage'     => null === PageCreation::refusal( get_current_user_id() ),
				// No price is stated for a draft that a provider connected in WordPress writes.
				'draftCredits'    => 'connected' === $factory->default_text_route( $tier ) ? 0 : WorkerConfig::known( $tier )['prices']['generator'],
			]
		);

		ScreenAssets::enqueue_style( 'admin', [ 'wp-components' ] );
	}

	/**
	 * Credits left this month, for the badge on the chat home.
	 *
	 * Null when chat does not spend Plume credits, when there is no limit, and
	 * while the first card is due.
	 *
	 * @since 2.6.0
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
	 * @since 2.6.0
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
	 * `ownWriter` is the default provider where its own key or Ollama writes, else ''.
	 * `keySetAside` is 'claude' or 'ollama' where a choice keeps it saved and unused.
	 * `textOnCredits` and `textToProvider` say where one-shot text on Plume credits goes:
	 * only to the credits, or to a provider connected in WordPress where one is.
	 *
	 * @since 2.6.0
	 * @since 2.7.0 Adds the provider keys, and what became of a saved key.
	 * @since 2.7.0 Adds `ownKeyNotice`, `ownKeyLines`, `newKeys` and `newKeysClosed`.
	 * @return array{route: string, showCard: bool, canChoose: bool, usesPlume: bool, ownWriter: string, mustChoose: bool, keySetAside: string, textOnCredits: bool, textToProvider: bool, creditsRefused: bool, paidPlan: bool, hasOwnKey: bool, hasAiClient: bool, askUsage: bool, freeCredits: int, problem: string, regionBlocked: bool, regionMessage: string, providerReady: bool, anyProviderReady: bool, connectorsUrl: string, usesConnected: bool, usesOllama: bool, isPro: bool, ownKeyNotice: ?array{kind: string, message: string, choose: bool}, ownKeyLines: array{claude: string, ollama: string}, newKeys: array{claude: bool, ollama: bool}, newKeysClosed: bool}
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
		$waiting    = Connection::must_choose();
		$uses_plume = ! $connected && ! $waiting && $factory->is_managed_route( $slug, $tier );
		$own_writer = Connection::writes_own_route() ? $slug : '';
		$has_key    = $settings->has_any_key();
		$auto_text  = 'auto' === get_option( ProviderFactory::TEXT_ROUTE_OPTION, 'auto' );

		$failure = ( $uses_plume && ! SiteRegistration::is_registered() ) ? SiteRegistration::get_permanent_failure() : null;

		$region_blocked = RegionRefusal::is_flagged();
		$connectors     = new Connectors( $factory );

		return [
			'route'            => $route,
			'showCard'         => Connection::needs_choice() || ( '' === $route && $can_choose && $asked ),
			'canChoose'        => $can_choose,
			'usesPlume'        => $uses_plume,
			'ownWriter'        => $own_writer,
			'mustChoose'       => $waiting,
			'keySetAside'      => self::key_set_aside( $settings ),
			'textOnCredits'    => Connection::MANAGED === $route && '' === $own_writer && ! $waiting && ! $auto_text,
			'textToProvider'   => $auto_text && ! $has_key && ! $waiting,
			// The Worker refuses this plan on Plume credits.
			'creditsRefused'   => 'pro_byok' === $tier,
			// Pro can be active before its licence is linked, and the site still gets the free allowance.
			'paidPlan'         => 'free' !== $tier,
			'hasOwnKey'        => $has_key,
			'hasAiClient'      => $factory->ai_client_present(),
			'askUsage'         => Telemetry::is_available() && Consent::UNSET === Consent::get(),
			// known(), never get(): this card is shown before consent, when nothing may be contacted.
			'freeCredits'      => WorkerConfig::known( 'free' )['credit_limit'],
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
			// Null for anyone but an administrator, and once they dismissed it.
			'ownKeyNotice'     => OwnKeyEnding::notice_for_current_user(),
			'ownKeyLines'      => [
				'claude' => OwnKeyEnding::settings_line( 'claude' ),
				'ollama' => OwnKeyEnding::settings_line( 'ollama' ),
			],
			// Only Settings reads these, and it is for administrators: others are told nothing
			// about which keys are saved.
			'newKeys'          => [
				'claude' => ! $can_choose || OwnKeyEnding::accepts( 'claude' ),
				'ollama' => ! $can_choose || OwnKeyEnding::accepts( 'ollama' ),
			],
			'newKeysClosed'    => OwnKeyEnding::closes_new_keys(),
		];
	}

	/**
	 * What a choice of connection keeps saved and unused, if anything can still be gone back to.
	 *
	 * @since 2.7.0
	 * @param ProviderSettings $settings   Saved keys.
	 * @return string 'claude', 'ollama' or ''.
	 */
	private static function key_set_aside( ProviderSettings $settings ): string {
		$unused = Connection::unused_key();
		return 'claude' === $unused && '' === $settings->key_source( 'claude' ) ? '' : $unused;
	}

	/**
	 * What the line about voice and language needs.
	 *
	 * @since 2.6.0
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
	 * @since 2.6.0 Public, so the block editor sidebar gets the same list.
	 * @return array<string, bool> Post type slug => whether publishing is permitted.
	 */
	public static function publish_caps(): array {
		$caps = [];

		foreach ( ( new ToolRegistry() )->allowed_post_types() as $post_type ) {
			if ( null === get_post_type_object( (string) $post_type ) ) {
				continue;
			}
			$caps[ (string) $post_type ] = ToolPermissions::may_publish( (string) $post_type );
		}

		return $caps;
	}
}
