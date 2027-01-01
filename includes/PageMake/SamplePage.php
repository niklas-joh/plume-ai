<?php
/**
 * The sample pages the designer previews each design with.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\PageKit\DesignSettings;
use Plume\PageKit\SectionKit;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Draws a fixed page through the site's own front end, so that it has the theme's header, fonts and
 * colours. The page exists for that one request: nothing is saved, nothing is sent and no AI is called.
 * Where a site switches it on, the first screen shows it too, once for each design.
 *
 * @since NEXT_VERSION
 */
final class SamplePage {

	/**
	 * Query argument that asks for the sample in a look, and the action its nonce is for.
	 *
	 * @since NEXT_VERSION
	 */
	public const QUERY = 'plume_sample';

	/**
	 * The picture that ships with the plugin, and its size. A CC0 photo: https://wordpress.org/photos/photo/4856abf5d4/.
	 *
	 * @since NEXT_VERSION
	 */
	public const PICTURE      = 'assets/samples/cafe.webp';
	private const PICTURE_BOX = [ 960, 720 ];

	/**
	 * Themes that draw the sections in a column too narrow to make a fair first picture.
	 */
	private const NARROW_THEMES = [ 'twentytwentyone' ];

	/**
	 * Arguments of the admin address that mean the person came to do something else.
	 */
	private const OTHER_ERRANDS = [ 'connect', 'plume_prompt', 'plume_starter', 'schedule_at' ];

	/**
	 * Register the front end handler.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_hooks(): void {
		add_action( 'parse_request', [ self::class, 'serve' ] );
	}

	/**
	 * Addresses of the sample for the first screen, one for each design.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $connection Result of ChatPage::connection_data().
	 * @return array<int, array{look: string, url: string}> Empty where the connection card should show straight away.
	 */
	public static function urls( array $connection ): array {
		if ( ! self::is_offered( $connection ) ) {
			return [];
		}
		$urls = [];
		foreach ( self::addresses() as $look => $url ) {
			$urls[] = [
				'look' => $look,
				'url'  => $url,
			];
		}

		return $urls;
	}

	/**
	 * Addresses of the sample in each design, for someone who may make pages. The designer shows
	 * them as previews.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string> Design => address. Empty where the sample cannot be drawn.
	 */
	public static function addresses(): array {
		if ( null !== PageCreation::refusal( get_current_user_id() ) || ! self::can_draw() ) {
			return [];
		}
		$nonce = wp_create_nonce( self::QUERY );
		$urls  = [];
		foreach ( self::looks() as $look ) {
			$urls[ $look ] = add_query_arg(
				[
					self::QUERY => $look,
					'_wpnonce'  => $nonce,
				],
				home_url( '/' )
			);
		}

		return $urls;
	}

	/**
	 * Turn this request into the sample page, for someone who may make pages and has a valid
	 * link. Any other request is left alone.
	 *
	 * @since NEXT_VERSION
	 * @param \WP $wp The request.
	 * @return void
	 */
	public static function serve( \WP $wp ): void {
		if ( is_admin() || ! isset( $_GET[ self::QUERY ] ) ) {
			return;
		}
		$nonce = isset( $_GET['_wpnonce'] ) ? sanitize_key( wp_unslash( $_GET['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::QUERY ) || null !== PageCreation::refusal( get_current_user_id() ) ) {
			return;
		}

		$look = sanitize_key( wp_unslash( $_GET[ self::QUERY ] ) );
		if ( ! in_array( $look, self::looks(), true ) ) {
			return;
		}

		// The designer's adjustments to the look. The nonce does not cover them: each is one of a few
		// fixed values, and anything else counts as empty.
		$design = [ 'style' => $look ];
		foreach ( array_merge( [ 'colour' ], array_keys( DesignSettings::CHOICES ) ) as $setting ) {
			$design[ $setting ] = isset( $_GET[ 'plume_' . $setting ] ) ? sanitize_text_field( wp_unslash( $_GET[ 'plume_' . $setting ] ) ) : '';
		}

		$feel = isset( $_GET['plume_feel'] ) ? sanitize_key( wp_unslash( $_GET['plume_feel'] ) ) : '';
		if ( DesignFeels::THEME === $feel || ! in_array( $feel, DesignFeels::ids(), true ) ) {
			$feel = '';
		}
		$own_colours = ! empty( $_GET['plume_own_colours'] );
		if ( '' !== $feel ) {
			$own_fonts = ! empty( $_GET['plume_own_fonts'] );
			self::style_feel( DesignFeels::sample_css( $feel, $own_colours, $own_fonts ) );
		}

		$page = self::stand_in( DesignSettings::clean( $design ), $feel, $own_colours );
		if ( null === $page ) {
			return;
		}

		FrontFrame::serve( $wp, $page );
	}

	/**
	 * Add a look's styling to the sample page.
	 *
	 * @param string $css Styling.
	 * @return void
	 */
	private static function style_feel( string $css ): void {
		add_action(
			'wp_enqueue_scripts',
			static function () use ( $css ): void {
				wp_register_style( 'plume-sample-feel', false, [], PLUME_VERSION );
				wp_enqueue_style( 'plume-sample-feel' );
				wp_add_inline_style( 'plume-sample-feel', $css );
			},
			PHP_INT_MAX
		);
	}

	/**
	 * The looks the sample is shown in: the first only, where the choice of looks is switched off.
	 *
	 * @return array<int, string> From SectionKit::LOOKS.
	 */
	private static function looks(): array {
		return PageLooks::enabled() ? SectionKit::LOOKS : [ SectionKit::LOOKS[0] ];
	}

	/**
	 * The sections of the sample: an invented cafe, with no prices, names or quotes.
	 *
	 * @param int $picture_id Attachment to show in the opening.
	 * @return array<int, array<string, mixed>> A list in SectionList's shape.
	 */
	private static function sections( int $picture_id ): array {
		return [
			[
				'type'    => 'hero',
				'tone'    => 'plain',
				'title'   => __( 'Good coffee and fresh bakes, every morning', 'plume' ),
				'detail'  => __( 'Your neighbourhood café', 'plume' ),
				'text'    => __( 'We roast in small batches and bake before the doors open. Come in for breakfast and stay for a second cup.', 'plume' ),
				'buttons' => [
					[
						'label' => __( 'See the menu', 'plume' ),
						'link'  => '/',
					],
				],
				'layout'  => 'picture_right',
				'picture' => [
					'id'  => $picture_id,
					'alt' => __( 'A cup of coffee on a wooden tray', 'plume' ),
				],
			],
			[
				'type'    => 'cards',
				'tone'    => 'soft',
				'title'   => __( 'What we make', 'plume' ),
				'columns' => 3,
				'items'   => [
					[
						'title' => __( 'Breakfast', 'plume' ),
						'text'  => __( 'Eggs on sourdough, porridge and warm pastries until noon.', 'plume' ),
					],
					[
						'title' => __( 'Coffee', 'plume' ),
						'text'  => __( 'Espresso, filter and flat whites, made the way you like them.', 'plume' ),
					],
					[
						'title' => __( 'Cakes', 'plume' ),
						'text'  => __( 'Baked each morning, with something without gluten every day.', 'plume' ),
					],
				],
			],
			[
				'type'    => 'call_to_action',
				'tone'    => 'accent',
				'title'   => __( 'Bringing a group?', 'plume' ),
				'text'    => __( 'Tell us when and we will keep a table for you.', 'plume' ),
				'buttons' => [
					[
						'label' => __( 'Get in touch', 'plume' ),
						'link'  => '/',
					],
				],
			],
		];
	}

	/**
	 * Whether the first screen shows the sample.
	 *
	 * @param array<string, mixed> $connection Result of ChatPage::connection_data().
	 * @return bool
	 */
	private static function is_offered( array $connection ): bool {
		// Only for a site that is new to Plume: nothing chosen, and no key or Ollama writing.
		if ( ! $connection['showCard'] || ! $connection['canChoose'] || '' !== $connection['route']
			|| $connection['mustChoose'] || '' !== $connection['ownWriter']
		) {
			return false;
		}
		foreach ( self::OTHER_ERRANDS as $argument ) {
			if ( isset( $_GET[ $argument ] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only display argument.
				return false;
			}
		}

		if ( null !== PageCreation::refusal( get_current_user_id() ) ) {
			return false;
		}

		/**
		 * Filters whether the first screen shows a sample page.
		 *
		 * Off by default, so a new site starts on the connection card. Return true to show the
		 * sample first.
		 *
		 * @since NEXT_VERSION
		 * @param bool $enabled Default false.
		 */
		return self::can_draw() && (bool) apply_filters( 'plume_first_screen_sample_enabled', false );
	}

	/**
	 * Whether this site can show the sample fairly: in a theme that gives wide sections room, on
	 * a front end the admin screens can read.
	 *
	 * @return bool
	 */
	private static function can_draw(): bool {
		$theme_fits = ! in_array( get_template(), self::NARROW_THEMES, true )
			&& ( wp_is_block_theme() || current_theme_supports( 'align-wide' ) || [] !== ThemePages::for_page()['meta'] );

		return $theme_fits && FrontFrame::same_origin();
	}

	/**
	 * The page and its picture, as posts that last for this request only.
	 *
	 * The picture is a post as well, so that the theme draws it like any other. Nothing reaches the
	 * database.
	 *
	 * @param array<string, string> $design      As DesignSettings::clean() leaves it.
	 * @param string                $feel        A look of DesignFeels other than the theme's, or ''.
	 * @param bool                  $own_colours Whether the theme's colours stay.
	 * @return \WP_Post|null The page, or null when the words cannot be built, as a translation might cause.
	 */
	private static function stand_in( array $design, string $feel, bool $own_colours ): ?\WP_Post {
		$page_id    = FrontFrame::new_id();
		$picture_id = $page_id + 1;
		$theme      = ThemePages::for_page();

		FrontFrame::hold_meta( $picture_id, [ '_wp_attached_file' => basename( self::PICTURE ) ] );
		add_filter(
			'image_downsize',
			static fn( mixed $size, int $id ): mixed => $id === $picture_id
				? [ plugins_url( self::PICTURE, PLUME_FILE ), self::PICTURE_BOX[0], self::PICTURE_BOX[1], false ]
				: $size,
			10,
			2
		);

		$picture = FrontFrame::post(
			$picture_id,
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/webp',
			]
		);
		$sample  = '' === $feel ? null : DesignFeels::all()[ $feel ]['sample'];
		if ( null !== $sample ) {
			$design['corners'] = $sample['corners'];
		}
		$kit = SectionKit::for_look( $design['style'], $design );
		if ( null !== $sample && ! $own_colours ) {
			$kit = $kit->with_surfaces( DesignFeels::surfaces( $sample['colours'] ) );
		}
		$content = $kit->page( [ 'sections' => self::sections( $picture->ID ) ], $theme['shows_title'] );

		return is_wp_error( $content ) ? null : FrontFrame::page( $page_id, __( 'Home', 'plume' ), $content, $theme );
	}
}
