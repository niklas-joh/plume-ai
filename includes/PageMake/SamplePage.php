<?php
/**
 * The sample pages the designer previews each design with.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\PageMake;

use Plume\Core\ModuleRegistry;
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
	 * The picture that ships with the plugin, and its size. A CC0 photo, see readme.txt.
	 *
	 * @since NEXT_VERSION
	 */
	public const PICTURE      = 'assets/samples/cafe.webp';
	private const PICTURE_BOX = [ 960, 720 ];

	/**
	 * Lowest ID used for the sample's stand-in posts, far above what a site reaches.
	 *
	 * @since NEXT_VERSION
	 */
	private const ID_FLOOR = 1500000000;

	/**
	 * Span of the ID range, keeping concurrent requests apart without reaching into reserved territory.
	 *
	 * @since NEXT_VERSION
	 */
	private const ID_SPAN = 400000000;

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

		$page = self::stand_in( DesignSettings::clean( $design ) );
		if ( null === $page ) {
			return;
		}

		nocache_headers();
		if ( ! headers_sent() ) {
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Read by page cache plugins.
		}

		add_filter( 'show_admin_bar', '__return_false' );
		// A wide frame on a phone or tablet: draw what a wide screen gets, as some themes choose their header by device.
		if ( isset( $_GET['plume_wide'] ) ) {
			add_filter( 'wp_is_mobile', '__return_false' );
		}
		// Themes print an "Edit" link for a signed in person, and this page cannot be edited.
		add_filter( 'get_edit_post_link', '__return_empty_string' );
		remove_action( 'template_redirect', 'redirect_canonical' );
		add_action( 'wp_head', [ self::class, 'marker' ] );
		add_filter(
			'posts_pre_query',
			static fn( ?array $posts, \WP_Query $query ): ?array => $query->is_main_query() ? [ $page ] : $posts,
			10,
			2
		);

		$wp->query_vars = [ 'page_id' => $page->ID ];
	}

	/**
	 * Lets the first screen tell the sample from anything else its frame might load.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function marker(): void {
		echo '<meta name="plume-sample" content="1">' . "\n";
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

		if ( ! ( new ModuleRegistry() )->is_enabled( 'chat' ) || null !== PageCreation::refusal( get_current_user_id() ) ) {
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

		return $theme_fits && self::same_origin();
	}

	/**
	 * Whether the admin screens can read a frame holding a front end page.
	 *
	 * @return bool
	 */
	private static function same_origin(): bool {
		$origin = static function ( string $url ): string {
			$parts = (array) wp_parse_url( $url );

			return strtolower( ( $parts['scheme'] ?? '' ) . '://' . ( $parts['host'] ?? '' ) . ':' . ( $parts['port'] ?? '' ) );
		};

		return $origin( home_url() ) === $origin( admin_url() );
	}

	/**
	 * The page and its picture, as posts that last for this request only.
	 *
	 * They sit in the object cache so that the theme's own lookups find them, and their meta is
	 * answered here. Nothing reaches the database, and writes to their meta are refused.
	 *
	 * @param array<string, string> $design As DesignSettings::clean() leaves it.
	 * @return \WP_Post|null The page, or null when the words cannot be built, as a translation might cause.
	 */
	private static function stand_in( array $design ): ?\WP_Post {
		// Different on every request, so that one request never removes another's posts.
		$page_id    = wp_rand( self::ID_FLOOR, self::ID_FLOOR + self::ID_SPAN );
		$picture_id = $page_id + 1;
		$theme      = ThemePages::for_page();

		$meta = [
			$page_id    => $theme['meta'],
			$picture_id => [ '_wp_attached_file' => basename( self::PICTURE ) ],
		];
		if ( '' !== $theme['template'] ) {
			$meta[ $page_id ]['_wp_page_template'] = $theme['template'];
		}
		// As on a made page, for themes whose title is turned off while the page is shown.
		$meta[ $page_id ][ PageMaker::META ] = [ 'shows_title' => $theme['shows_title'] ];

		add_filter(
			'get_post_metadata',
			static function ( mixed $value, int $id, string $key, bool $single ) use ( $meta ): mixed {
				if ( ! isset( $meta[ $id ] ) ) {
					return $value;
				}
				if ( '' === $key ) {
					// Every value of a post is read back as stored, so an array comes serialised.
					return array_map( static fn( string|array $stored ): array => [ maybe_serialize( $stored ) ], $meta[ $id ] );
				}
				if ( ! isset( $meta[ $id ][ $key ] ) ) {
					return $single ? '' : [];
				}

				// WordPress takes the first entry when one value was asked for.
				return [ $meta[ $id ][ $key ] ];
			},
			10,
			4
		);
		$refuse = static fn( mixed $check, int $id ): mixed => isset( $meta[ $id ] ) ? false : $check;
		add_filter( 'add_post_metadata', $refuse, 10, 2 );
		add_filter( 'update_post_metadata', $refuse, 10, 2 );

		add_filter(
			'image_downsize',
			static fn( mixed $size, int $id ): mixed => $id === $picture_id
				? [ plugins_url( self::PICTURE, PLUME_FILE ), self::PICTURE_BOX[0], self::PICTURE_BOX[1], false ]
				: $size,
			10,
			2
		);

		$picture = self::post(
			$picture_id,
			[
				'post_type'      => 'attachment',
				'post_status'    => 'inherit',
				'post_mime_type' => 'image/webp',
			]
		);
		$content = SectionKit::for_look( $design['style'], $design )->page( [ 'sections' => self::sections( $picture->ID ) ], $theme['shows_title'] );
		if ( is_wp_error( $content ) ) {
			return null;
		}

		return self::post(
			$page_id,
			[
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => __( 'Home', 'plume' ),
				'post_name'    => 'plume-sample',
				'post_content' => $content,
			]
		);
	}

	/**
	 * A post that is in the object cache until the request ends, and never in the database.
	 *
	 * @param int                   $id     ID.
	 * @param array<string, string> $fields Post fields.
	 * @return \WP_Post
	 */
	private static function post( int $id, array $fields ): \WP_Post {
		$post = new \WP_Post(
			(object) ( $fields + [
				'ID'             => $id,
				'post_author'    => (string) get_current_user_id(),
				'post_parent'    => 0,
				'comment_status' => 'closed',
				'ping_status'    => 'closed',
				'filter'         => 'raw',
			] )
		);

		// The expiry covers a request that dies before shutdown on a site with a persistent cache.
		wp_cache_add( $id, $post, 'posts', MINUTE_IN_SECONDS );
		add_action(
			'shutdown',
			static function () use ( $id ): void {
				wp_cache_delete( $id, 'posts' );
				wp_cache_delete( $id, 'post_meta' );
			}
		);

		return $post;
	}
}
