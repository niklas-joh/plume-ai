<?php
declare( strict_types=1 );

namespace Plume\Tests\Unit\Telemetry;

use Plume\Telemetry\ErrorCodes;
use Plume\Telemetry\EventSchema;
use Plume\Telemetry\Surface;
use Plume\Telemetry\Telemetry;
use PHPUnit\Framework\TestCase;

class EventSchemaTest extends TestCase {

	public function test_unknown_event_returns_null(): void {
		$this->assertNull( EventSchema::sanitise( 'page_view', [] ) );
	}

	public function test_unknown_keys_are_dropped_and_missing_keys_left_out(): void {
		$clean = EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'onboarding', 'url' => 'https://example.com' ] );
		$this->assertSame( [ 'placement' => 'onboarding' ], $clean );
	}

	public function test_invalid_enum_becomes_empty_string(): void {
		$clean = EventSchema::sanitise( 'onboarding_done', [ 'route' => 'byok' ] );
		$this->assertSame( [ 'route' => '' ], $clean );
		$clean = EventSchema::sanitise( 'onboarding_done', [ 'route' => 1 ] );
		$this->assertSame( [ 'route' => '' ], $clean );
	}

	public function test_ai_request_surface_is_an_allow_listed_enum(): void {
		$this->assertSame( [ 'surface' => 'editor_block' ], EventSchema::sanitise( 'ai_request', [ 'surface' => 'editor_block' ] ) );
		$this->assertSame( [ 'surface' => '' ], EventSchema::sanitise( 'ai_request', [ 'surface' => 'bogus' ] ) );
		$this->assertSame( [ 'surface' => '' ], EventSchema::sanitise( 'ai_request', [ 'surface' => [ 'editor_block' ] ] ) );
		$this->assertSame( 'surface', array_key_last( EventSchema::SPEC['ai_request'] ) );
	}

	public function test_upgrade_click_accepts_low_credits_placement_and_usage_screen(): void {
		$this->assertSame(
			[
				'placement' => 'low_credits',
				'screen'    => 'usage',
			],
			EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'low_credits', 'screen' => 'usage' ] )
		);
		$this->assertSame(
			[
				'placement' => 'out_of_credits',
				'screen'    => 'usage',
			],
			EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'out_of_credits', 'screen' => 'usage' ] )
		);
	}

	public function test_upgrade_click_accepts_the_line_about_a_contact_detail(): void {
		$this->assertSame(
			[
				'placement' => 'chat_contact',
				'screen'    => 'chat',
			],
			EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'chat_contact', 'screen' => 'chat' ] )
		);
	}

	public function test_upgrade_click_accepts_the_line_about_the_site_check(): void {
		$this->assertSame(
			[
				'placement' => 'seo_site_check',
				'screen'    => 'seo',
			],
			EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'seo_site_check', 'screen' => 'seo' ] )
		);
	}

	public function test_upgrade_click_accepts_the_line_under_a_page_in_chat(): void {
		$this->assertSame(
			[
				'placement' => 'chat_pages',
				'screen'    => 'chat',
			],
			EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'chat_pages', 'screen' => 'chat' ] )
		);
	}

	public function test_upgrade_click_still_blanks_unknown_placement_and_screen(): void {
		$this->assertSame(
			[
				'placement' => '',
				'screen'    => '',
			],
			EventSchema::sanitise( 'upgrade_click', [ 'placement' => 'sidebar_nag', 'screen' => 'billing' ] )
		);
	}

	public function test_ints_are_clamped_and_fall_back_to_the_default(): void {
		$clean = EventSchema::sanitise(
			'ai_request',
			[
				'http_status'   => 900,
				'latency_ms'    => -5,
				'attempts'      => 'two',
				'image_count'   => 2.0,
				'input_tokens'  => 1.5,
				'output_tokens' => INF,
			]
		);
		$this->assertSame( 599, $clean['http_status'] );
		$this->assertSame( 0, $clean['latency_ms'] );
		$this->assertSame( 1, $clean['attempts'] );
		$this->assertSame( 2, $clean['image_count'] );
		$this->assertSame( 0, $clean['input_tokens'] );
		$this->assertSame( 0, $clean['output_tokens'] );

		$clean = EventSchema::sanitise( 'heartbeat', [ 'days_since_activation' => null ] );
		$this->assertSame( -1, $clean['days_since_activation'] );
	}

	/**
	 * @dataProvider pattern_cases
	 */
	public function test_patterns( string $event, string $field, string $value, string $expected ): void {
		$this->assertSame( $expected, EventSchema::sanitise( $event, [ $field => $value ] )[ $field ] );
	}

	public static function pattern_cases(): array {
		return [
			'known model'          => [ 'ai_request', 'model', 'gpt-4.1', 'gpt-4.1' ],
			'model with space'     => [ 'ai_request', 'model', 'my model', '' ],
			'model too long'       => [ 'ai_request', 'model', str_repeat( 'a', 65 ), '' ],
			'wp version'           => [ 'heartbeat', 'wp_version', '6.7', '6.7' ],
			'wp patch version'     => [ 'heartbeat', 'wp_version', '6.7.1', '' ],
			'locale'               => [ 'heartbeat', 'locale', 'en_GB', 'en_GB' ],
			'locale with variant'  => [ 'heartbeat', 'locale', 'de_DE_formal', 'de_DE_formal' ],
			'locale invalid'       => [ 'heartbeat', 'locale', 'EN-gb', '' ],
			'uuid upper case'      => [ 'ai_request', 'turn_id', '3F2B6C1E-8D4A-4B7F-9A1C-2E5D7F9B0C13', '3f2b6c1e-8d4a-4b7f-9a1c-2e5d7f9b0c13' ],
			'uuid v1'              => [ 'ai_request', 'turn_id', '3f2b6c1e-8d4a-1b7f-9a1c-2e5d7f9b0c13', '' ],
		];
	}

	public function test_providers_are_normalised(): void {
		$clean = EventSchema::sanitise( 'heartbeat', [ 'providers' => 'openai, claude,openai,acme' ] );
		$this->assertSame( 'claude,openai', $clean['providers'] );
		$this->assertSame( '', EventSchema::sanitise( 'heartbeat', [ 'providers' => [ 'claude' ] ] )['providers'] );
		// The AI Client is not a heartbeat provider type: see EventSchema::PROVIDERS.
		$this->assertSame( '', EventSchema::sanitise( 'heartbeat', [ 'providers' => 'wp_ai' ] )['providers'] );
	}

	public function test_the_ai_client_is_a_provider_and_a_route(): void {
		$clean = EventSchema::sanitise(
			'ai_request',
			[
				'provider' => 'wp_ai',
				'route'    => 'wp_ai',
			]
		);
		$this->assertSame(
			[
				'provider' => 'wp_ai',
				'route'    => 'wp_ai',
			],
			$clean
		);
	}

	public function test_the_ai_client_is_not_an_onboarding_route(): void {
		// onboarding_done.route names what the site owner chose in the wizard, which
		// offers no AI Client path, so the value must not leak across from ai_request.
		$clean = EventSchema::sanitise( 'onboarding_done', [ 'route' => 'wp_ai' ] );
		$this->assertSame( [ 'route' => '' ], $clean );
	}

	public function test_is_uuid4(): void {
		$this->assertTrue( EventSchema::is_uuid4( '3f2b6c1e-8d4a-4b7f-9a1c-2e5d7f9b0c13' ) );
		$this->assertFalse( EventSchema::is_uuid4( 'not-a-uuid' ) );
	}

	public function test_client_events_are_in_the_spec(): void {
		foreach ( array_keys( EventSchema::CLIENT_EVENTS ) as $event ) {
			$this->assertArrayHasKey( $event, EventSchema::SPEC );
		}
	}

	public function test_error_enums_match_error_codes_list(): void {
		$this->assertSame( ErrorCodes::LIST, EventSchema::SPEC['ai_request']['error_code']['values'] );
		$this->assertSame( ErrorCodes::LIST, EventSchema::SPEC['ai_request']['first_error_code']['values'] );
	}

	/**
	 * Unknown values blank out and extra keys such as post IDs are dropped.
	 */
	public function test_next_step_click_keeps_known_values_and_blanks_unknown(): void {
		$this->assertSame(
			[ 'surface' => 'command_palette', 'step' => 'seo_list', 'trigger' => 'command' ],
			EventSchema::sanitise( 'next_step_click', [ 'surface' => 'command_palette', 'step' => 'seo_list', 'trigger' => 'command' ] )
		);
		$this->assertSame(
			[ 'surface' => '', 'step' => '', 'trigger' => '' ],
			EventSchema::sanitise( 'next_step_click', [ 'surface' => 'admin_settings', 'step' => 'foo', 'trigger' => 'x', 'post_id' => 42 ] )
		);
	}

	/**
	 * Click-only surfaces never become valid for ai_request.
	 */
	public function test_next_step_click_surfaces_extend_ai_request_surfaces(): void {
		$this->assertSame(
			[ ...Surface::VALUES, 'admin_dashboard', 'command_palette' ],
			EventSchema::SPEC['next_step_click']['surface']['values']
		);
		$this->assertNotContains( 'admin_dashboard', Surface::VALUES );
		$this->assertNotContains( 'command_palette', Surface::VALUES );
		$this->assertSame( '', EventSchema::sanitise( 'ai_request', [ 'surface' => 'admin_dashboard' ] )['surface'] );
	}

	/**
	 * Contract: the PHP copy and the Worker's JSON allowlist must be identical.
	 */
	public function test_spec_matches_worker_event_schema_json(): void {
		$path = dirname( __DIR__, 3 ) . '/plume-proxy/src/event-schema.json';
		$json = json_decode( (string) file_get_contents( $path ), true );

		$this->assertIsArray( $json );
		$this->assertSame( $json['events'], EventSchema::SPEC );
		$this->assertSame( Telemetry::SCHEMA_VERSION, $json['schema_version'] );
		$this->assertGreaterThanOrEqual( Telemetry::BATCH_SIZE, $json['max_events'] );
	}

	public function test_heartbeat_site_key_is_dropped(): void {
		$clean = EventSchema::sanitise(
			'heartbeat',
			[
				'tier'     => 'free',
				'site_key' => 'example.com/blog',
			]
		);
		$this->assertSame( [ 'tier' => 'free' ], $clean );
		$this->assertArrayNotHasKey( 'site_key', EventSchema::SPEC['heartbeat'] );
	}

	public function test_consent_given_source_accepts_dashboard_and_blanks_unknown_values(): void {
		$this->assertSame( [ 'source' => 'dashboard' ], EventSchema::sanitise( 'consent_given', [ 'source' => 'dashboard' ] ) );
		$this->assertSame( [ 'source' => '' ], EventSchema::sanitise( 'consent_given', [ 'source' => 'email' ] ) );
	}
}
