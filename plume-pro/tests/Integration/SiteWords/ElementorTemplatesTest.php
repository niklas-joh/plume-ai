<?php
/**
 * Integration tests: headers, footers and templates made with Elementor.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteWords;

use Plume\Pro\SiteWords\WordsState;

/**
 * Elementor is stood in for by its post types and the records it keeps.
 *
 * @group integration
 */
class ElementorTemplatesTest extends WordsTestCase {

	private const TYPES = [ 'elementor_library', 'elementor-hf' ];

	public function set_up(): void {
		parent::set_up();
		foreach ( self::TYPES as $type ) {
			register_post_type( $type, [ 'public' => false ] );
		}
	}

	public function tear_down(): void {
		foreach ( self::TYPES as $type ) {
			unregister_post_type( $type );
		}
		parent::tear_down();
	}

	/**
	 * A template as Elementor keeps it, with no copy of its words in the post itself.
	 */
	private function template( string $title, string $words, string $type = 'elementor_library', string $mode = 'builder' ): int {
		$id = $this->planted( $title, [], [ 'post_type' => $type ] );
		if ( '' !== $mode ) {
			update_post_meta( $id, '_elementor_edit_mode', $mode );
		}
		update_post_meta( $id, '_elementor_data', wp_slash( (string) wp_json_encode( [ [ 'settings' => [ 'editor' => "<p>{$words}</p>" ] ] ] ) ) );

		return $id;
	}

	public function test_a_template_holding_the_old_detail_is_the_persons_and_listed_before_the_pages(): void {
		$page = $this->planted( 'Weddings', [ 'Tastings at 14 Mill Lane.' ], [ 'post_type' => 'page' ] );
		update_post_meta( $page, '_elementor_edit_mode', 'builder' );
		$this->template( 'Footer', 'Visit 14 Mill Lane.' );
		$this->template( 'Header', 'Find us at 14 Mill Lane.', 'elementor-hf' );

		$rows = array_column( $this->reviewed()['rows'], null, 'title' );

		$this->assertEqualsCanonicalizing( [ 'Footer', 'Header' ], array_slice( array_keys( $rows ), 0, 2 ) );
		foreach ( [ 'Footer', 'Header' ] as $title ) {
			$this->assertSame(
				[ 'you', 'Made with Elementor', 'Template', 0, false ],
				[ $rows[ $title ]['group'], $rows[ $title ]['reason'], $rows[ $title ]['note'], $rows[ $title ]['view'], $rows[ $title ]['tickable'] ]
			);
		}
	}

	public function test_a_template_leaves_the_list_once_its_words_have_gone(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		$footer = $this->template( 'Footer', 'Visit 14 Mill Lane.' );
		$view   = $this->change( $this->reviewed() );
		$this->assertFalse( array_column( $view['rows'], 'done', 'title' )['Footer'] );

		update_post_meta( $footer, '_elementor_data', wp_slash( '[{"settings":{"editor":"Visit 3 Station Road."}}]' ) );

		$this->assertTrue( array_column( WordsState::view()['rows'], 'done', 'title' )['Footer'] );
	}

	public function test_what_elementor_did_not_make_and_what_is_switched_off_are_left_out(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		$this->template( 'Block header', 'Visit 14 Mill Lane.', 'elementor-hf', '' );
		$this->template( 'Footer', 'Visit 14 Mill Lane.' );
		unregister_post_type( 'elementor_library' );

		$view = $this->reviewed();
		register_post_type( 'elementor_library', [ 'public' => false ] );

		$this->assertSame( [ 'Orders' ], array_column( $view['rows'], 'title' ) );
	}

	public function test_a_person_who_may_not_change_a_template_is_told_and_shown_no_words(): void {
		$this->planted( 'Orders', [ 'Collect from 14 Mill Lane.' ] );
		$footer = $this->template( 'Footer', 'Visit 14 Mill Lane.' );
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'editor' ] ) );
		add_filter(
			'map_meta_cap',
			static fn( array $caps, string $cap, int $user, array $args ): array => 'edit_post' === $cap && ( $args[0] ?? 0 ) === $footer ? [ 'manage_options' ] : $caps,
			10,
			4
		);

		$view = $this->reviewed();

		$this->assertSame( [ 'Orders' ], array_column( $view['rows'], 'title' ) );
		$this->assertContains( 'Some places need an administrator.', $view['notes'] );
	}
}
