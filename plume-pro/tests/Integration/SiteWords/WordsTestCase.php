<?php
/**
 * What the tests of changing a detail across a site share.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteWords;

use Plume\Core\Connection;
use Plume\Pro\SiteWords\Review;
use Plume\Pro\SiteWords\SiteWords;
use Plume\Pro\SiteWords\WordsState;
use Plume\Proxy\SiteRegistration;
use Plume\Tiers\WorkerConfig;

/**
 * A small bakery that has moved, an administrator with a licence, and the managed service faked.
 */
abstract class WordsTestCase extends \WP_UnitTestCase {

	protected const OLD = '14 Mill Lane, Hopton ZZ1 4AB';

	protected const NEW = '3 Station Road, Hopton ZZ1 2CD';

	/**
	 * Sentences the fake AI leaves as they are, or passes to the person: part of the sentence => verdict.
	 *
	 * @var array<string, array<string, string>>
	 */
	protected array $verdicts = [];

	/**
	 * Numbers of the sentences sent to the AI, one list a call.
	 *
	 * @var array<int, array<int, array<string, mixed>>>
	 */
	protected array $calls = [];

	protected int $admin = 0;

	public function set_up(): void {
		parent::set_up();
		global $wp_rest_server;
		$wp_rest_server = null;
		WorkerConfig::reset_memo();
		update_option( Connection::OPTION, Connection::MANAGED );
		update_option( SiteRegistration::OPTION_TOKEN, 'test-site-token' );
		SiteWords::check_licence_with( static fn(): bool => true );
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		foreach ( get_posts(
			[
				'post_type'   => [ 'post', 'page' ],
				'post_status' => 'any',
				'numberposts' => -1,
			]
		) as $post ) {
			wp_delete_post( $post->ID, true );
		}
		update_option( 'blogname', 'Hopper and Daughters' );
		update_option( 'blogdescription', 'A family bakery' );
		update_option( 'widget_block', [ '_multiwidget' => 1 ] );
		wp_set_sidebars_widgets( [ 'wp_inactive_widgets' => [] ] );
		$this->verdicts = [
			'on 14 May 1962' => [
				'verdict' => 'leave',
				'reason'  => 'history',
			],
			'built in 1790'  => [
				'verdict' => 'leave',
				'reason'  => 'other_place',
			],
			'past the church' => [
				'verdict' => 'person',
				'reason'  => 'directions',
			],
		];
		$this->calls    = [];
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	public function tear_down(): void {
		global $wp_rest_server;
		$wp_rest_server = null;
		SiteWords::check_licence_with( null );
		parent::tear_down();
	}

	/**
	 * The managed service: each sentence gets the verdict set for it, else it is to be changed.
	 */
	public function service( $preempt, array $args, string $url ): array {
		$reply = [];
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			$sent          = self::sent_places( (array) json_decode( (string) $args['body'], true ) );
			$this->calls[] = $sent;
			$rows          = [];
			foreach ( $sent as $place ) {
				$row = [ 'verdict' => 'change' ];
				foreach ( $this->verdicts as $part => $verdict ) {
					if ( str_contains( $place['sentence'], $part ) ) {
						$row = $verdict;
					}
				}
				$rows[] = [ 'n' => $place['n'] ] + $row;
			}
			$reply = [
				'tool_calls'      => [
					[
						'id'        => 'call_' . count( $this->calls ),
						'name'      => 'answer',
						'arguments' => [ 'places' => $rows ],
					],
				],
				'credits_charged' => 3,
			];
		}

		return [
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode( $reply ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * The sentences in a request to the AI.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function sent_places( array $body ): array {
		$places = [];
		array_walk_recursive(
			$body,
			static function ( $value ) use ( &$places ): void {
				if ( is_string( $value ) && 1 === preg_match( '#<site_data>\n(.+)\n</site_data>#s', $value, $match ) ) {
					$places = json_decode( $match[1], true )['places'] ?? $places;
				}
			}
		);

		return $places;
	}

	/**
	 * A published post or page holding some paragraphs.
	 *
	 * @param string[]             $paragraphs Inner HTML of each.
	 * @param array<string, mixed> $fields     Post fields.
	 */
	protected function planted( string $title, array $paragraphs, array $fields = [] ): int {
		return (int) wp_insert_post(
			wp_slash(
				$fields + [
					'post_title'   => $title,
					'post_content' => self::paragraphs( $paragraphs ),
					'post_status'  => 'publish',
					'post_type'    => 'post',
				]
			),
			true
		);
	}

	/**
	 * @param string[] $paragraphs Inner HTML of each.
	 */
	protected static function paragraphs( array $paragraphs ): string {
		return implode(
			"\n\n",
			array_map( static fn( string $text ): string => "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->", $paragraphs )
		);
	}

	/**
	 * The review of the bakery's move, with every sentence judged.
	 *
	 * @return array<string, mixed> The view.
	 */
	protected function reviewed( string $from = self::OLD, string $to = self::NEW, string $kind = 'address' ): array {
		$review = Review::start( $kind, $from, $to );
		$this->assertNotWPError( $review );
		for ( $i = 0; $i < 10; $i++ ) {
			$view = WordsState::view();
			if ( empty( $view['unjudged'] ) ) {
				return $view;
			}
			$this->assertNotWPError( Review::judge( (int) $view['version'] ) );
		}
		$this->fail( 'Judging did not finish.' );
	}

	/**
	 * Keys of the rows the screen ticks to begin with.
	 *
	 * @param array<string, mixed> $view View.
	 * @return string[]
	 */
	protected static function ticked( array $view ): array {
		return array_values(
			array_column(
				array_filter( $view['rows'], static fn( array $row ): bool => 'change' === $row['group'] && $row['tickable'] ),
				'key'
			)
		);
	}

	/**
	 * Change what is ticked, to the end.
	 *
	 * @param array<string, mixed> $view View.
	 * @return array<string, mixed> The view after.
	 */
	protected function change( array $view ): array {
		for ( $i = 0; $i < 30; $i++ ) {
			$this->assertNotWPError( Review::change( (int) $view['version'], self::ticked( $view ) ) );
			$after = WordsState::view();
			if ( 'done' === $after['step'] ) {
				return $after;
			}
		}
		$this->fail( 'Changing did not finish.' );
	}

	/**
	 * Put the last change back, to the end.
	 */
	protected function put_back(): array {
		$id = (string) WordsState::view()['record']['id'];
		for ( $i = 0; $i < 30; $i++ ) {
			$this->assertNotWPError( Review::put_back( $id ) );
			$view = WordsState::view();
			if ( empty( $view['record']['unfinished'] ) ) {
				return $view;
			}
		}
		$this->fail( 'Putting back did not finish.' );
	}

	/**
	 * The titles of the rows of one group.
	 *
	 * @param array<string, mixed> $view View.
	 * @return string[]
	 */
	protected static function titles( array $view, string $group ): array {
		return array_values(
			array_column(
				array_filter( $view['rows'], static fn( array $row ): bool => $row['group'] === $group ),
				'title'
			)
		);
	}
}
