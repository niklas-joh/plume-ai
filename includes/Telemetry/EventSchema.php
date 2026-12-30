<?php
/**
 * Allowlist of usage events and their fields.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Telemetry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Plume\Tiers\UsageBreakdown;

/**
 * The event allowlist shared with the Worker, and the sanitiser that enforces it.
 *
 * SPEC must stay identical to the `events` object in plume-proxy/src/event-schema.json.
 * The plugin zip excludes plume-proxy/, so the data is duplicated here and a PHPUnit
 * contract test (EventSchemaTest) fails when the two drift apart.
 *
 * @since 2.3.0
 */
final class EventSchema {

	/**
	 * Error codes shared by `error_code` and `first_error_code`.
	 *
	 * @since 2.3.0
	 */
	private const ERROR_ENUM = [
		'type'   => 'enum',
		'values' => ErrorCodes::LIST,
	];

	/**
	 * Screens a `next_step_click` may come from: every AI request surface plus two
	 * click-only screens. `admin_dashboard` and `command_palette` never send an AI
	 * request, so they are not in Surface::VALUES and are never valid for
	 * `ai_request.surface`.
	 *
	 * @since 2.4.0
	 */
	private const NEXT_STEP_SURFACES = [ ...Surface::VALUES, 'admin_dashboard', 'command_palette' ];

	/**
	 * Event name => field name => field spec.
	 *
	 * @since 2.3.0
	 * @since 2.4.0 Heartbeats no longer carry site_key. Adds 'dashboard' to consent_given.source.
	 * @var array<string, array<string, array<string, mixed>>>
	 */
	public const SPEC = [
		'consent_given'       => [
			'source' => [
				'type'   => 'enum',
				'values' => [ 'onboarding', 'settings', 'dashboard' ],
			],
		],
		'onboarding_step'     => [
			'step'   => [
				'type'   => 'enum',
				'values' => [ 'welcome', 'providers', 'done' ],
			],
			'action' => [
				'type'   => 'enum',
				'values' => [ 'viewed', 'completed' ],
			],
		],
		'onboarding_done'     => [
			'route' => [
				'type'   => 'enum',
				'values' => [ 'managed', 'connected', 'own_key', 'skipped', 'upgrade' ],
			],
		],
		'ai_request'          => [
			'feature'          => [
				'type'   => 'enum',
				'values' => [ ...UsageBreakdown::FEATURES, 'other' ],
			],
			'provider'         => [
				'type'   => 'enum',
				'values' => [ 'claude', 'openai', 'gemini', 'ollama', 'wp_ai', 'plume' ],
			],
			'model'            => [
				'type'      => 'pattern',
				'regex'     => '^[A-Za-z0-9._:/-]{1,64}$',
				'max_bytes' => 64,
			],
			// Ollama and wp_ai are each both a provider and a route: when neither the
			// proxy nor a Plume-held key is involved, the backend is the path to it.
			'route'            => [
				'type'   => 'enum',
				'values' => [ 'proxy', 'byok', 'ollama', 'wp_ai' ],
			],
			'outcome'          => [
				'type'   => 'enum',
				'values' => [ 'ok', 'error' ],
			],
			'error_code'       => self::ERROR_ENUM,
			'first_error_code' => self::ERROR_ENUM,
			'http_status'      => [
				'type'    => 'int',
				'min'     => 0,
				'max'     => 599,
				'default' => 0,
			],
			'latency_ms'       => [
				'type'    => 'int',
				'min'     => 0,
				'max'     => 600000,
				'default' => 0,
			],
			'input_tokens'     => [
				'type'    => 'int',
				'min'     => 0,
				'max'     => 10000000,
				'default' => 0,
			],
			'output_tokens'    => [
				'type'    => 'int',
				'min'     => 0,
				'max'     => 10000000,
				'default' => 0,
			],
			'image_count'      => [
				'type'    => 'int',
				'min'     => 0,
				'max'     => 10,
				'default' => 0,
			],
			'attempts'         => [
				'type'    => 'int',
				'min'     => 1,
				'max'     => 10,
				'default' => 1,
			],
			'turn_id'          => [ 'type' => 'uuid4' ],
			'surface'          => [
				'type'   => 'enum',
				'values' => Surface::VALUES,
			],
		],
		'upgrade_click'       => [
			'placement' => [
				'type'   => 'enum',
				'values' => [ 'onboarding', 'dashboard_banner', 'out_of_credits', 'upgrade_page', 'low_credits', 'chat_pages', 'chat_contact', 'seo_site_check' ],
			],
			'screen'    => [
				'type'   => 'enum',
				'values' => [ 'dashboard', 'chat', 'editor', 'images', 'generator', 'seo', 'upgrade', 'usage' ],
			],
			'plan'      => [
				'type'   => 'enum',
				'values' => [ 'pricing', 'monthly', 'annual' ],
			],
		],
		'next_step_click'     => [
			'surface' => [
				'type'   => 'enum',
				'values' => self::NEXT_STEP_SURFACES,
			],
			'step'    => [
				'type'   => 'enum',
				'values' => [ 'open_editor', 'seo', 'seo_list', 'images', 'generator', 'chat', 'settings', 'dashboard', 'generic' ],
			],
			'trigger' => [
				'type'   => 'enum',
				'values' => [ 'seo_applied', 'post_created', 'post_updated', 'briefing', 'first_result', 'command', 'chat_starter', 'post_read', 'chat_reply' ],
			],
		],
		'page_change'         => [
			'outcome'    => [
				'type'   => 'enum',
				'values' => [ 'published', 'saved_draft', 'discarded', 'opened', 'refused' ],
			],
			// Plume's own error code when refused, never its message.
			'reason'     => [
				'type'      => 'pattern',
				'regex'     => '^plume_[a-z_]{1,40}$',
				'max_bytes' => 46,
			],
			'left_alone' => [
				'type'   => 'enum',
				'values' => [ 'yes', 'no' ],
			],
		],
		// A suggestion from another AI app that the person approved.
		'suggestion_approved' => [
			'where' => [
				'type'   => 'enum',
				// 'card' is reserved for a future card-based approval path; only 'plume' is emitted today.
				'values' => [ 'plume', 'card' ],
			],
		],
		'heartbeat'           => [
			'tier'                  => [
				'type'   => 'enum',
				'values' => [ 'free', 'pro_managed', 'pro_byok' ],
			],
			'providers'             => [ 'type' => 'providers' ],
			'wp_version'            => [
				'type'      => 'pattern',
				'regex'     => '^\d{1,2}\.\d{1,2}$',
				'max_bytes' => 5,
			],
			'php_version'           => [
				'type'      => 'pattern',
				'regex'     => '^\d{1,2}\.\d{1,2}$',
				'max_bytes' => 5,
			],
			'locale'                => [
				'type'      => 'pattern',
				'regex'     => '^[a-z]{2,3}(_[A-Z]{2})?(_[a-z0-9]{1,10})?$',
				'max_bytes' => 16,
			],
			'days_since_activation' => [
				'type'    => 'int',
				'min'     => -1,
				'max'     => 36500,
				'default' => -1,
			],
			'days_since_last_ai'    => [
				'type'    => 'int',
				'min'     => -1,
				'max'     => 36500,
				'default' => -1,
			],
		],
		'deactivated'         => [],
	];

	/**
	 * Events the browser may send through POST /plume/v1/telemetry/event, mapped to the
	 * capability the current user needs for each.
	 *
	 * @since 2.3.0
	 * @var array<string, string>
	 */
	public const CLIENT_EVENTS = [
		'onboarding_step' => 'manage_options',
		'upgrade_click'   => 'edit_posts',
		'next_step_click' => 'edit_posts',
		'page_change'     => 'edit_pages',
	];

	/**
	 * Provider types the `providers` field type accepts.
	 *
	 * The WordPress AI Client is deliberately absent. A heartbeat reports a type when
	 * the site has it set up, and for the AI Client that question means asking
	 * `WordPressAi\Client::is_available()`, which may call the configured provider to
	 * list its models. A daily cron is not the place to spend a site owner's provider
	 * quota on a statistic, so adoption is read from `ai_request.provider` instead,
	 * which also says the route was used rather than merely offered. Add `wp_ai` here
	 * only once that check is shown to be local, with no request to the provider.
	 *
	 * @since 2.3.0
	 * @var string[]
	 */
	public const PROVIDERS = [ 'claude', 'openai', 'gemini', 'ollama' ];

	/**
	 * Clean an event's properties against the allowlist.
	 *
	 * Unknown keys are dropped. A known key with an invalid value becomes '' (string
	 * types) or the field default (int types). Keys that were not supplied are left out.
	 *
	 * @since 2.3.0
	 * @param string               $event Event name.
	 * @param array<string, mixed> $props Raw properties.
	 * @return array<string, string|int>|null Clean properties, or null for an unknown event.
	 */
	public static function sanitise( string $event, array $props ): ?array {
		if ( ! isset( self::SPEC[ $event ] ) ) {
			return null;
		}
		$clean = [];
		foreach ( self::SPEC[ $event ] as $field => $spec ) {
			if ( ! array_key_exists( $field, $props ) ) {
				continue;
			}
			$clean[ $field ] = self::sanitise_value( $spec, $props[ $field ] );
		}
		return $clean;
	}

	/**
	 * Whether a string is a version 4 UUID (any letter case).
	 *
	 * @since 2.3.0
	 * @param string $value Candidate value.
	 * @return bool
	 */
	public static function is_uuid4( string $value ): bool {
		return 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/iD', $value );
	}

	/**
	 * Clean a single value against its field spec.
	 *
	 * @since 2.3.0
	 * @param array<string, mixed> $spec  Field spec.
	 * @param mixed                $value Raw value.
	 * @return string|int
	 */
	private static function sanitise_value( array $spec, mixed $value ): string|int {
		switch ( $spec['type'] ) {
			case 'enum':
				return is_string( $value ) && in_array( $value, $spec['values'], true ) ? $value : '';

			case 'int':
				if ( is_float( $value ) && is_finite( $value ) && floor( $value ) === $value ) {
					$value = (int) $value;
				}
				if ( ! is_int( $value ) ) {
					return $spec['default'];
				}
				return max( $spec['min'], min( $spec['max'], $value ) );

			case 'pattern':
				if ( ! is_string( $value ) || strlen( $value ) > $spec['max_bytes'] ) {
					return '';
				}
				return 1 === preg_match( '~' . $spec['regex'] . '~D', $value ) ? $value : '';

			case 'uuid4':
				return is_string( $value ) && self::is_uuid4( $value ) ? strtolower( $value ) : '';

			case 'providers':
				if ( ! is_string( $value ) ) {
					return '';
				}
				$list = array_values( array_unique( array_intersect( array_map( 'trim', explode( ',', $value ) ), self::PROVIDERS ) ) );
				sort( $list );
				return implode( ',', $list );
		}
		return '';
	}
}
