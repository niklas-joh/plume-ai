<?php
/**
 * Every place on the site that holds the old detail.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

use Plume\Extension\Content;
use WP_Post;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the site's words as the signed-in person, and sorts each place into one that can be changed
 * and one the person has to change. It changes nothing.
 *
 * Words of something the person may not edit are never kept: only that there is something.
 *
 * An item is what is saved in one go: `{key, kind, id, title, note, url, view, hash}`. A place is one
 * run of text in an item: `{key, item, field, verdict, reason, parts, edits, judge}`, where `edits`
 * is a list of `[at, old, new]` in the stored field and `parts` is a list of `{t}` and `{o, n}` to
 * show.
 *
 * @since NEXT_VERSION
 */
final class Finder {

	/**
	 * Most posts and pictures read.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_TEXTS = 5000;

	/**
	 * Most places kept.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_PLACES = 200;

	/**
	 * Longest sentence the AI may write again, in bytes.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_SENTENCE = 600;

	private const BATCH = 200;

	private const STATUSES = [ 'publish', 'future', 'draft', 'pending', 'private' ];

	private const TYPES = [ 'post', 'page', 'wp_block', 'wp_navigation', 'wp_template_part', 'wp_template' ];

	/**
	 * Where headers, footers and templates made with Elementor are kept: its own library, and the
	 * header and footer plugins Ultimate Addons and ElementsKit.
	 */
	private const ELEMENTOR_TYPES = [ 'elementor_library', 'elementor-hf', 'elementskit_template' ];

	/**
	 * Where page builders keep their own copy of a page.
	 */
	private const BUILDER_KEYS = [ '_elementor_data', '_fl_builder_data', '_bricks_page_content_2', '_breakdance_data', 'ct_builder_shortcodes' ];

	/**
	 * Reads each field.
	 *
	 * @var Reader
	 */
	private Reader $reader;

	/**
	 * What was found.
	 *
	 * @var array{items: array<string, array<string, mixed>>, places: array<string, array<string, mixed>>, read: array{texts: int, stopped: string, unread: int}, hidden: bool}
	 */
	private array $found = [
		'items'  => [],
		'places' => [],
		'read'   => [
			'texts'   => 0,
			'stopped' => '',
			'unread'  => 0,
		],
		'hidden' => false,
	];

	/**
	 * A search for one change.
	 *
	 * @since NEXT_VERSION
	 * @param Matcher $matcher What to look for.
	 */
	public function __construct( private Matcher $matcher ) {
		$this->reader = new Reader( $matcher );
	}

	/**
	 * Search the site.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed> `items`, `places`, `read` and `hidden`.
	 */
	public function run(): array {
		$this->settings();
		$this->widgets();
		// Before the pages: headers and footers stand on many of them, so they are listed first and not cut off.
		$this->posts( array_values( array_filter( self::ELEMENTOR_TYPES, 'post_type_exists' ) ) );
		$this->posts( self::TYPES );
		$this->media();
		$this->classic();
		$this->theme_files();
		$this->found['read']['unread'] = $this->reader->unread;

		return $this->found;
	}

	/**
	 * Whether a post still holds the old detail anywhere in its words.
	 *
	 * @since NEXT_VERSION
	 * @param WP_Post $post Post.
	 * @return bool
	 */
	public function still_holds( WP_Post $post ): bool {
		// The same reading as the search, so that a map or a link still counts.
		return [] !== $this->reader->places( 'title', $post->post_title, 'line' )
			|| [] !== $this->reader->places( 'content', $post->post_content, 'html' )
			|| [] !== $this->reader->places( 'excerpt', $post->post_excerpt, 'line' )
			|| [] !== $this->builder_copy( $post );
	}

	/**
	 * The details of one kind written on the site, the most used first.
	 *
	 * @since NEXT_VERSION
	 * @param string $kind One of Fact::KINDS.
	 * @return string[] At most five.
	 */
	public static function candidates( string $kind ): array {
		$texts = [ (string) \get_option( 'blogdescription' ) ];
		foreach ( self::widget_contents() as $content ) {
			$texts[] = $content;
		}
		$query = [
			'post_type'        => self::TYPES,
			'post_status'      => self::STATUSES,
			'numberposts'      => 1000, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- Read once, when the person is asked which detail.
			'orderby'          => 'modified',
			'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Every language and status, as stored.
		];
		foreach ( \get_posts( $query ) as $post ) {
			if ( \current_user_can( 'edit_post', $post->ID ) ) {
				$texts[] = $post->post_title . "\n" . $post->post_content . "\n" . $post->post_excerpt;
			}
		}

		$seen = [];
		foreach ( $texts as $text ) {
			$read = Text::read( $text );
			foreach ( (array) ( $read['segments'] ?? [] ) as $segment ) {
				foreach ( Fact::candidates( $kind, $segment['plain'] ) as $value ) {
					$key            = Fact::key( $kind, $value );
					$seen[ $key ] ??= [
						'value' => $value,
						'count' => 0,
					];
					++$seen[ $key ]['count'];
				}
			}
		}
		usort( $seen, static fn( array $a, array $b ): int => $b['count'] <=> $a['count'] );

		return array_column( array_slice( $seen, 0, 5 ), 'value' );
	}

	/**
	 * The site title and tagline.
	 *
	 * @return void
	 */
	private function settings(): void {
		foreach ( [
			Content::SITE_TITLE => \__( 'Site title', 'plume-pro' ),
			Content::TAGLINE    => \__( 'Tagline', 'plume-pro' ),
		] as $option => $title ) {
			$value  = (string) \get_option( $option );
			$places = $this->reader->places( 'value', $value, 'option' );
			if ( [] === $places ) {
				continue;
			}
			if ( ! \current_user_can( 'manage_options' ) ) {
				$this->found['hidden'] = true;
				continue;
			}
			$this->add(
				[
					'key'   => 'o_' . $option,
					'kind'  => 'option',
					'id'    => $option,
					'title' => $title,
					'note'  => \__( 'Every page', 'plume-pro' ),
					'url'   => \admin_url( 'options-general.php' ),
					'view'  => self::front_id(),
					'hash'  => md5( $value ),
				],
				$places,
				Content::refusal( $option )
			);
		}
	}

	/**
	 * Block widgets in a sidebar.
	 *
	 * @return void
	 */
	private function widgets(): void {
		foreach ( self::widget_contents() as $number => $content ) {
			$places = $this->reader->places( 'content', $content, 'html' );
			if ( [] === $places ) {
				continue;
			}
			if ( ! \current_user_can( 'edit_theme_options' ) ) {
				$this->found['hidden'] = true;
				continue;
			}
			$this->add(
				[
					'key'   => 'w' . $number,
					'kind'  => 'widget',
					'id'    => $number,
					'title' => \__( 'Widget', 'plume-pro' ),
					'note'  => \__( 'Sidebar or footer', 'plume-pro' ),
					'url'   => \admin_url( 'widgets.php' ),
					'view'  => self::front_id(),
					'spot'  => 'end',
					'hash'  => md5( $content ),
				],
				$places,
				Content::refusal( Content::WIDGETS )
			);
		}
	}

	/**
	 * The content of each block widget that is in a sidebar.
	 *
	 * @return array<int, string>
	 */
	private static function widget_contents(): array {
		$stored = (array) \get_option( Content::WIDGETS, [] );
		$out    = [];
		foreach ( \wp_get_sidebars_widgets() as $sidebar => $widgets ) {
			if ( 'wp_inactive_widgets' === $sidebar ) {
				continue;
			}
			foreach ( (array) $widgets as $widget ) {
				if ( 1 === preg_match( '/^block-(\d+)$/', (string) $widget, $match ) && isset( $stored[ (int) $match[1] ]['content'] ) ) {
					$out[ (int) $match[1] ] = (string) $stored[ (int) $match[1] ]['content'];
				}
			}
		}

		return $out;
	}

	/**
	 * Posts, pages and what themes and menus are made of, newest change first.
	 *
	 * @param string[] $types Post types.
	 * @return void
	 */
	private function posts( array $types ): void {
		// Asking for no type would be answered with posts.
		if ( [] === $types ) {
			return;
		}
		$paged = 1;
		do {
			$posts = \get_posts(
				[
					'post_type'              => $types,
					'post_status'            => self::STATUSES,
					'posts_per_page'         => self::BATCH,
					'paged'                  => $paged,
					'orderby'                => [
						'modified' => 'DESC',
						'ID'       => 'DESC',
					],
					'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Every language and status, as stored.
					'update_post_term_cache' => false,
				]
			);
			foreach ( $posts as $post ) {
				if ( $this->full() ) {
					return;
				}
				++$this->found['read']['texts'];
				$this->post( $post );
			}
			++$paged;
			$full = self::BATCH === count( $posts );
		} while ( $full );
	}

	/**
	 * One post.
	 *
	 * @param WP_Post $post Post.
	 * @return void
	 */
	private function post( WP_Post $post ): void {
		$elementor = in_array( $post->post_type, self::ELEMENTOR_TYPES, true );
		// A header plugin also keeps ones made in the block editor, which are not Elementor's.
		if ( $elementor && 'builder' !== \get_post_meta( $post->ID, '_elementor_edit_mode', true ) ) {
			return;
		}
		$theme  = ! in_array( $post->post_type, [ 'post', 'page' ], true );
		$places = array_merge(
			$this->reader->places( 'title', $post->post_title, 'line' ),
			$this->reader->places( 'content', $post->post_content, 'html' ),
			$this->reader->places( 'excerpt', $post->post_excerpt, 'line' )
		);
		$meta   = [] === $places && ( ! $theme || $elementor ) ? $this->builder_copy( $post ) : [];
		$seo    = $theme || ! \current_user_can( 'edit_post', $post->ID ) ? [] : Content::seo( $post->ID );
		$values = [];
		$found  = [];
		foreach ( [ 'meta_title', 'og_description' ] as $field ) {
			$values[ $field ] = (string) ( $seo[ $field ] ?? '' );
			$found            = array_merge( $found, $this->reader->places( $field, $values[ $field ], 'plain' ) );
		}
		if ( [] === $places && [] === $meta && [] === $found ) {
			return;
		}
		if ( ! \current_user_can( 'edit_post', $post->ID ) ) {
			$this->found['hidden'] = true;
			return;
		}

		$item = $this->item_for( $post );
		if ( [] !== $places || [] !== $meta ) {
			$refusal = Content::refusal( $post->ID );
			if ( '' !== $post->post_password ) {
				$refusal = [ 'code' => 'protected' ];
			}
			// Never written, whatever else is true of it.
			if ( $elementor ) {
				$refusal = [
					'code'    => 'page_builder',
					'builder' => 'Elementor',
				];
			}
			$state = Content::state( $post->ID );
			$this->add( $item + [ 'hash' => (string) ( $state['hash'] ?? '' ) ], [] === $places ? $meta : $places, $refusal );
		}
		if ( [] !== $found ) {
			$this->add(
				[
					'key'  => 's' . $post->ID,
					'kind' => 'seo',
					'note' => \__( 'Search result', 'plume-pro' ),
					'hash' => $values,
				] + $item,
				$found,
				'' !== $post->post_password ? [ 'code' => 'protected' ] : null
			);
		}
	}

	/**
	 * What a post's item says whatever is changed in it.
	 *
	 * @param WP_Post $post Post.
	 * @return array<string, mixed>
	 */
	private function item_for( WP_Post $post ): array {
		$title = '' === trim( $post->post_title ) ? \__( '(no title)', 'plume-pro' ) : \wp_strip_all_tags( html_entity_decode( $post->post_title, ENT_QUOTES | ENT_HTML5 ) );
		$note  = match ( $post->post_type ) {
			'wp_template_part', 'wp_navigation' => \__( 'Every page', 'plume-pro' ),
			'wp_block'                          => \__( 'Synced pattern', 'plume-pro' ),
			'page'                              => \__( 'Page', 'plume-pro' ),
			'post'                              => \__( 'Post', 'plume-pro' ),
			default                             => \__( 'Template', 'plume-pro' ),
		};
		if ( 'future' === $post->post_status ) {
			/* translators: %s: a date, such as 1 January. */
			$note = sprintf( \__( 'Goes live %s', 'plume-pro' ), (string) \wp_date( \__( 'j F', 'plume-pro' ), (int) \get_post_time( 'U', true, $post ) ) );
		} elseif ( 'draft' === $post->post_status ) {
			$note = \__( 'Draft', 'plume-pro' );
		} elseif ( 'pending' === $post->post_status ) {
			$note = \__( 'Waiting for review', 'plume-pro' );
		} elseif ( 'private' === $post->post_status ) {
			$note = \__( 'Private', 'plume-pro' );
		}

		// Where on a page the preview looks: in its own words, or at its foot.
		$spot = in_array( $post->post_type, [ 'post', 'page' ], true ) ? 'content' : '';
		if ( 'wp_template_part' === $post->post_type && \has_term( 'footer', 'wp_template_part_area', $post ) ) {
			$spot = 'end';
		}

		$url = \get_edit_post_link( $post->ID, 'raw' );
		if ( in_array( $post->post_type, [ 'wp_template_part', 'wp_template' ], true ) ) {
			$url = \admin_url( 'site-editor.php' );
		}

		$view = in_array( $post->post_type, [ 'post', 'page' ], true ) ? $post->ID : self::front_id();
		// An Elementor template may be shown anywhere or nowhere, so no page is offered as its own.
		if ( in_array( $post->post_type, self::ELEMENTOR_TYPES, true ) ) {
			$view = 0;
		}

		return [
			'key'   => 'p' . $post->ID,
			'kind'  => 'post',
			'id'    => $post->ID,
			'title' => $title,
			'note'  => $note,
			'url'   => (string) $url,
			'date'  => (string) \get_the_date( 'Y-m-d', $post ),
			'view'  => $view,
			'spot'  => $spot,
		];
	}

	/**
	 * Places in a page builder's own copy of a page, where its content shows none.
	 *
	 * @param WP_Post $post Post.
	 * @return array<int, array<string, mixed>>
	 */
	private function builder_copy( WP_Post $post ): array {
		foreach ( self::BUILDER_KEYS as $key ) {
			$value = \get_post_meta( $post->ID, $key, true );
			if ( empty( $value ) ) {
				continue;
			}
			if ( is_string( $value ) ) {
				$decoded = json_decode( $value, true );
				$value   = is_array( $decoded ) ? $decoded : $value;
			}
			$places = $this->reader->plain_places( Reader::strings( $value ) );
			if ( [] !== $places ) {
				return $places;
			}
		}

		return [];
	}

	/**
	 * Places in pictures' descriptions, captions and alternative text. All are the person's to change.
	 *
	 * @return void
	 */
	private function media(): void {
		$paged = 1;
		do {
			$pictures = \get_posts(
				[
					'post_type'              => 'attachment',
					'post_status'            => 'inherit',
					'posts_per_page'         => self::BATCH,
					'paged'                  => $paged,
					'suppress_filters'       => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- As stored.
					'update_post_term_cache' => false,
				]
			);
			foreach ( $pictures as $picture ) {
				if ( $this->full() ) {
					return;
				}
				++$this->found['read']['texts'];
				$words  = [ $picture->post_title, $picture->post_excerpt, $picture->post_content, (string) \get_post_meta( $picture->ID, '_wp_attachment_image_alt', true ) ];
				$places = $this->reader->plain_places( $words );
				if ( [] === $places ) {
					continue;
				}
				if ( ! \current_user_can( 'edit_post', $picture->ID ) ) {
					$this->found['hidden'] = true;
					continue;
				}
				$this->read_only( 'a' . $picture->ID, $picture->post_title, \__( 'Picture description', 'plume-pro' ), (string) \get_edit_post_link( $picture->ID, 'raw' ), 'media', $places );
			}
			++$paged;
			$full = self::BATCH === count( $pictures );
		} while ( $full );
	}

	/**
	 * Classic menus, classic widgets and theme settings, which are not changed for the person.
	 *
	 * @return void
	 */
	private function classic(): void {
		$menus = [];
		foreach ( \get_posts(
			[
				'post_type'        => 'nav_menu_item',
				'post_status'      => 'publish',
				'numberposts'      => 500, // phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_numberposts -- Every menu link, once a search.
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- As stored.
			]
		) as $link ) {
			array_push( $menus, $link->post_title, $link->post_excerpt, $link->post_content, (string) \get_post_meta( $link->ID, '_menu_item_url', true ) );
		}
		$widgets = [];
		foreach ( [ 'widget_text', 'widget_custom_html' ] as $option ) {
			$widgets = array_merge( $widgets, Reader::strings( \get_option( $option, [] ) ) );
		}

		$sources = [
			'classic_menu'   => [ $menus, \__( 'Menu', 'plume-pro' ), \__( 'Every page', 'plume-pro' ), \admin_url( 'nav-menus.php' ), 'menu' ],
			'classic_widget' => [ $widgets, \__( 'Widget', 'plume-pro' ), \__( 'Sidebar or footer', 'plume-pro' ), \admin_url( 'widgets.php' ), 'widget' ],
			'theme_settings' => [ Reader::strings( \get_theme_mods() ), \__( 'Theme settings', 'plume-pro' ), \__( 'Every page', 'plume-pro' ), \admin_url( 'customize.php' ), 'theme' ],
		];
		foreach ( $sources as $key => [ $words, $title, $note, $url, $reason ] ) {
			$places = $this->reader->plain_places( $words );
			if ( [] === $places ) {
				continue;
			}
			if ( ! \current_user_can( 'edit_theme_options' ) ) {
				$this->found['hidden'] = true;
				continue;
			}
			$this->read_only( $key, $title, $note, $url, $reason, $places );
		}
	}

	/**
	 * Templates still as the theme ships them, which nothing changes.
	 *
	 * @return void
	 */
	private function theme_files(): void {
		foreach ( [ 'wp_template_part', 'wp_template' ] as $type ) {
			foreach ( \get_block_templates( [], $type ) as $template ) {
				if ( 'theme' !== $template->source || $template->wp_id ) {
					continue;
				}
				$content = \serialize_blocks( \resolve_pattern_blocks( \parse_blocks( $template->content ) ) );
				$places  = $this->reader->places( 'content', $content, 'html' );
				if ( [] === $places ) {
					continue;
				}
				if ( ! \current_user_can( 'edit_theme_options' ) ) {
					$this->found['hidden'] = true;
					continue;
				}
				$this->read_only( 'f_' . $template->slug, $template->title ? $template->title : $template->slug, \__( 'In your theme’s files', 'plume-pro' ), \admin_url( 'site-editor.php' ), 'file', $places );
			}
		}
	}

	/**
	 * An item the person has to change, with its first place to show.
	 *
	 * @param string                           $key    Item.
	 * @param string                           $title  Its name.
	 * @param string                           $note   Where it is.
	 * @param string                           $url    Where to change it.
	 * @param string                           $reason Why it is the person's.
	 * @param array<int, array<string, mixed>> $places Places.
	 * @return void
	 */
	private function read_only( string $key, string $title, string $note, string $url, string $reason, array $places ): void {
		$this->add(
			[
				'key'   => $key,
				'kind'  => 'other',
				'id'    => 0,
				'title' => $title,
				'note'  => $note,
				'url'   => $url,
				'view'  => 0,
				'hash'  => '',
			],
			array_slice( $places, 0, 1 ),
			[ 'code' => $reason ]
		);
	}

	/**
	 * Keep an item and its places.
	 *
	 * @param array<string, mixed>             $item    Item.
	 * @param array<int, array<string, mixed>> $places  Its places.
	 * @param array<string, mixed>|null        $refusal Why it cannot be changed, if it cannot.
	 * @return void
	 */
	private function add( array $item, array $places, ?array $refusal ): void {
		$code = (string) ( $refusal['code'] ?? '' );
		// Somebody else's editor or a publish about to happen passes: checked again at the change.
		$wait = in_array( $code, [ 'locked', 'unsaved', 'due' ], true );
		foreach ( $places as $place ) {
			if ( count( $this->found['places'] ) >= self::MAX_PLACES ) {
				$this->found['read']['stopped'] = 'places';
				return;
			}
			if ( '' !== $code && ! $wait ) {
				$place['verdict'] = 'person';
				$place['reason']  = 'page_builder' === $code ? 'builder' : $code;
				$place['edits']   = [];
				$place['judge']   = null;
			}
			$item['builder'] = (string) ( $refusal['builder'] ?? '' );
			$place['key']    = 'n' . ( count( $this->found['places'] ) + 1 );
			$place['item']   = $item['key'];

			$this->found['items'][ $item['key'] ]   = $item;
			$this->found['places'][ $place['key'] ] = $place;
		}
	}

	/**
	 * Whether enough has been read.
	 *
	 * @return bool
	 */
	private function full(): bool {
		if ( $this->found['read']['texts'] >= self::MAX_TEXTS ) {
			$this->found['read']['stopped'] = 'texts';
		}

		return '' !== $this->found['read']['stopped'];
	}

	/**
	 * A page to show the site's header, footer and settings on.
	 *
	 * @return int The front page, else the newest page or post, else 0.
	 */
	private static function front_id(): int {
		$front = 'page' === \get_option( 'show_on_front' ) ? (int) \get_option( 'page_on_front' ) : 0;
		if ( $front ) {
			return $front;
		}
		$newest = \get_posts(
			[
				'post_type'   => [ 'page', 'post' ],
				'post_status' => 'publish',
				'numberposts' => 1,
				'fields'      => 'ids',
			]
		);

		return (int) ( $newest[0] ?? 0 );
	}
}
