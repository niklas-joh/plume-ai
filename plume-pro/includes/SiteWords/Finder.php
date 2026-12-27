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
	 * Core blocks whose words are also kept in the block's own comment => the attributes that hold them.
	 */
	private const COMMENT_WORDS = [
		'core/navigation-link'    => [ 'label', 'url' ],
		'core/navigation-submenu' => [ 'label', 'url' ],
		'core/social-link'        => [ 'url', 'label' ],
		'core/cover'              => [ 'alt' ],
		'core/media-text'         => [ 'mediaAlt' ],
		'core/image'              => [ 'alt' ],
	];

	/**
	 * Blocks whose content WordPress does not let anything rewrite safely.
	 */
	private const CLOSED_BLOCKS = [ 'core/html', 'core/shortcode', 'core/embed', 'core/freeform' ];

	/**
	 * Where page builders keep their own copy of a page.
	 */
	private const BUILDER_KEYS = [ '_elementor_data', '_fl_builder_data', '_bricks_page_content_2', '_breakdance_data', 'ct_builder_shortcodes' ];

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
	public function __construct( private Matcher $matcher ) {}

	/**
	 * Search the site.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, mixed> `items`, `places`, `read` and `hidden`.
	 */
	public function run(): array {
		$this->settings();
		$this->widgets();
		$this->posts();
		$this->media();
		$this->classic();
		$this->theme_files();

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
		return [] !== $this->places( 'title', $post->post_title, 'line' )
			|| [] !== $this->places( 'content', $post->post_content, 'html' )
			|| [] !== $this->places( 'excerpt', $post->post_excerpt, 'line' )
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
			$places = $this->places( 'value', $value, 'option' );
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
			$places = $this->places( 'content', $content, 'html' );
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
	 * @return void
	 */
	private function posts(): void {
		$paged = 1;
		do {
			$posts = \get_posts(
				[
					'post_type'              => self::TYPES,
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
		$theme  = ! in_array( $post->post_type, [ 'post', 'page' ], true );
		$places = array_merge(
			$this->places( 'title', $post->post_title, 'line' ),
			$this->places( 'content', $post->post_content, 'html' ),
			$this->places( 'excerpt', $post->post_excerpt, 'line' )
		);
		$meta   = [] === $places && ! $theme ? $this->builder_copy( $post ) : [];
		$seo    = $theme || ! \current_user_can( 'edit_post', $post->ID ) ? [] : Content::seo( $post->ID );
		$values = [];
		$found  = [];
		foreach ( [ 'meta_title', 'og_description' ] as $field ) {
			$values[ $field ] = (string) ( $seo[ $field ] ?? '' );
			$found            = array_merge( $found, $this->places( $field, $values[ $field ], 'plain' ) );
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
				null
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
			'wp_template'                       => \__( 'Template', 'plume-pro' ),
			'wp_block'                          => \__( 'Synced pattern', 'plume-pro' ),
			'page'                              => \__( 'Page', 'plume-pro' ),
			default                             => \__( 'Post', 'plume-pro' ),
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

		$url = \get_edit_post_link( $post->ID, 'raw' );
		if ( in_array( $post->post_type, [ 'wp_template_part', 'wp_template' ], true ) ) {
			$url = \admin_url( 'site-editor.php' );
		}

		return [
			'key'   => 'p' . $post->ID,
			'kind'  => 'post',
			'id'    => $post->ID,
			'title' => $title,
			'note'  => $note,
			'url'   => (string) $url,
			'date'  => (string) \get_the_date( 'Y-m-d', $post ),
			'view'  => in_array( $post->post_type, [ 'post', 'page' ], true ) ? $post->ID : self::front_id(),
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
			$places = $this->plain_places( self::strings( $value ) );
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
				$places = $this->plain_places( $words );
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
			$widgets = array_merge( $widgets, self::strings( \get_option( $option, [] ) ) );
		}

		$sources = [
			'classic_menu'   => [ $menus, \__( 'Menu', 'plume-pro' ), \__( 'Every page', 'plume-pro' ), \admin_url( 'nav-menus.php' ), 'menu' ],
			'classic_widget' => [ $widgets, \__( 'Widget', 'plume-pro' ), \__( 'Sidebar or footer', 'plume-pro' ), \admin_url( 'widgets.php' ), 'widget' ],
			'theme_settings' => [ self::strings( \get_theme_mods() ), \__( 'Theme settings', 'plume-pro' ), \__( 'Every page', 'plume-pro' ), \admin_url( 'customize.php' ), 'theme' ],
		];
		foreach ( $sources as $key => [ $words, $title, $note, $url, $reason ] ) {
			$places = $this->plain_places( $words );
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
				$places  = $this->places( 'content', $content, 'html' );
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
	 * Places in words that are only listed, one for the first of them that holds the detail.
	 *
	 * @param string[] $texts Words.
	 * @return array<int, array<string, mixed>>
	 */
	private function plain_places( array $texts ): array {
		foreach ( $texts as $text ) {
			$plain = trim( \wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5 ) ) );
			$hits  = '' === $plain ? [] : $this->matcher->find( $plain );
			if ( [] === $hits ) {
				continue;
			}
			[ $from, $until ] = self::sentence( $plain, $hits );

			return [
				[
					'field'   => '',
					'verdict' => 'person',
					'reason'  => '',
					'parts'   => self::parts( $plain, $from, $until, $hits ),
					'edits'   => [],
					'judge'   => null,
				],
			];
		}

		return [];
	}

	/**
	 * Places in one stored field.
	 *
	 * @param string $field Name of the field.
	 * @param string $raw   As stored.
	 * @param string $form  `html` for block content, `line` for a title or excerpt, `option` for a setting
	 *                      and `plain` for text kept without entities.
	 * @return array<int, array<string, mixed>>
	 */
	private function places( string $field, string $raw, string $form ): array {
		if ( '' === $raw ) {
			return [];
		}
		$read = Text::read( $raw );
		if ( null === $read ) {
			++$this->found['read']['unread'];
			return [];
		}
		$places = [];
		$maps   = false;
		foreach ( $read['segments'] as $id => $segment ) {
			$hits = $this->matcher->find( $segment['plain'] );
			if ( [] !== $hits ) {
				$places[ $id ] = self::text_place( $field, $raw, $form, $segment, $hits );
			}
		}
		$framed = false;
		foreach ( $read['attributes'] as $attribute ) {
			if ( 'src' === $attribute['name'] || 'href' === $attribute['name'] ) {
				$url = Text::decode( $attribute['value'] )['plain'];
				if ( $this->matcher->on_map( $url ) || ( 'iframe' === $attribute['tag'] && str_contains( $url, 'map' ) ) ) {
					$maps   = true;
					$framed = $framed || 'iframe' === $attribute['tag'];
				}
			}
		}
		foreach ( $read['attributes'] as $attribute ) {
			$id = $attribute['segment'];
			// A framed map's own name moves with the map, so it is not a second thing to do.
			if ( $framed && 'iframe' === $attribute['tag'] && 'title' === $attribute['name'] && Fact::ADDRESS === $this->matcher->kind() ) {
				continue;
			}
			if ( 'src' === $attribute['name'] || 'href' === $attribute['name'] ) {
				$url = Text::decode( $attribute['value'] )['plain'];
				if ( 'src' === $attribute['name'] || $this->matcher->on_map( $url ) ) {
					continue;
				}
			}
			$edits = $this->attribute_edits( $attribute, $form );
			if ( [] === $edits['edits'] ) {
				continue;
			}
			$places[ $id ] ??= [
				'field'    => $field,
				'verdict'  => 'change',
				'reason'   => '',
				'parts'    => $edits['parts'],
				'edits'    => [],
				'judge'    => null,
				'block_id' => $attribute['block_id'],
			];
			// A link or a picture's words: fine to change on their own, but never to write again.
			if ( null !== $places[ $id ]['judge'] ) {
				$places[ $id ]['judge']['rewrite'] = false;
			}
			$places[ $id ]['edits'] = array_merge( $places[ $id ]['edits'], $edits['edits'] );
			if ( '' !== $edits['reason'] ) {
				$places[ $id ]['verdict'] = 'person';
				$places[ $id ]['reason']  = $edits['reason'];
			}
		}
		foreach ( $read['comments'] as $comment ) {
			$places = $this->comment_places( $places, $comment, $field );
		}
		// A map or directions for the old address is the person's to move.
		if ( $maps && ( [] !== $places || 'html' === $form ) && Fact::ADDRESS === $this->matcher->kind() ) {
			$places['map'] = [
				'field'   => $field,
				'verdict' => 'person',
				'reason'  => 'map',
				'parts'   => [],
				'edits'   => [],
				'judge'   => null,
			];
		}
		foreach ( $places as &$place ) {
			if ( 'person' === $place['verdict'] ) {
				$place['edits'] = [];
				$place['judge'] = null;
			}
			// An old address may be history or another place: the sentence is judged before it is ticked.
			if ( Fact::ADDRESS !== $this->matcher->kind() ) {
				$place['judge'] = null;
			} elseif ( null !== $place['judge'] ) {
				$place['verdict'] = 'unjudged';
			}
			unset( $place['block_id'] );
		}

		return array_values( $places );
	}

	/**
	 * The place for one run of text.
	 *
	 * @param string                           $field   Field.
	 * @param string                           $raw     The field as stored.
	 * @param string                           $form      As for places().
	 * @param array<string, mixed>             $segment Run.
	 * @param array<int, array<string, mixed>> $hits    Hits in it.
	 * @return array<string, mixed>
	 */
	private static function text_place( string $field, string $raw, string $form, array $segment, array $hits ): array {
		$plain            = $segment['plain'];
		[ $from, $until ] = self::sentence( $plain, $hits );
		$reason           = self::closed( $segment );
		$edits            = [];
		foreach ( $hits as $hit ) {
			$range = Text::raw_range( $segment['map'], $hit['at'], $hit['length'] );
			$old   = null === $range ? '' : substr( $raw, $range[0], $range[1] );
			// Part of it in bold or in a link: the tags would be lost.
			if ( null === $range || str_contains( $old, '<' ) ) {
				$reason = '' === $reason ? 'formatting' : $reason;
				continue;
			}
			if ( self::in_shortcode( $plain, $hit['at'] ) ) {
				$reason = 'shortcode';
			}
			$edits[] = [ $range[0], $old, self::written( $hit['new'], $old, $form ) ];
		}

		$judge = null;
		$range = Text::raw_range( $segment['map'], $from, $until - $from );
		if ( '' === $reason && null !== $range ) {
			$sentence = substr( $raw, $range[0], $range[1] );
			$before   = substr( $plain, 0, $from );
			$after    = substr( $plain, $until );
			$judge    = [
				'at'       => $range[0],
				'sentence' => $sentence,
				'before'   => trim(
					'' === trim( $before ) ? '' : substr(
						$plain,
						self::sentence(
							$before,
							[
								[
									'at'     => strlen( rtrim( $before ) ) - 1,
									'length' => 1,
								],
							]
						)[0],
						$from
					)
				),
				'after'    => trim(
					'' === trim( $after ) ? '' : substr(
						$after,
						0,
						self::sentence(
							$after,
							[
								[
									'at'     => strlen( $after ) - strlen( ltrim( $after ) ),
									'length' => 1,
								],
							]
						)[1]
					)
				),
				// Only a whole sentence, short enough, whose tags open and close inside it.
				'rewrite'  => 'content' === $field && strlen( $sentence ) <= self::MAX_SENTENCE && self::balanced( $sentence ),
			];
		}

		return [
			'field'    => $field,
			'verdict'  => '' === $reason ? 'change' : 'person',
			'reason'   => $reason,
			'parts'    => self::parts( $plain, $from, $until, $hits ),
			'edits'    => $edits,
			'judge'    => $judge,
			'block_id' => $segment['block_id'],
		];
	}

	/**
	 * Why a run of text cannot be changed for the person.
	 *
	 * @param array<string, mixed> $run A segment or an attribute.
	 * @return string '' when it can.
	 */
	private static function closed( array $run ): string {
		if ( $run['code'] ) {
			return 'code';
		}
		$block         = $run['block'];
		$inside_closed = [] !== array_intersect( $run['stack'], [ 'core/html', 'core/shortcode', 'core/embed' ] );

		return $inside_closed || in_array( $block, self::CLOSED_BLOCKS, true ) || ( '' !== $block && ! str_starts_with( $block, 'core/' ) ) ? 'block' : '';
	}

	/**
	 * What to change inside one tag attribute.
	 *
	 * @param array<string, mixed> $attribute As Text::read() gives it.
	 * @param string               $form        As for places().
	 * @return array{edits: array<int, array{int, string, string}>, parts: array<int, array<string, string>>, reason: string}
	 */
	private function attribute_edits( array $attribute, string $form ): array {
		$decoded = Text::decode( $attribute['value'], $attribute['at'] );
		$hits    = $this->matcher->find( $decoded['plain'] );
		$edits   = [];
		$reason  = [] === $hits ? '' : self::closed( $attribute );
		// Only a link that calls or writes is changed. A page address with the detail in it is not.
		if ( [] !== $hits && 'href' === $attribute['name'] && 1 !== preg_match( '/^\s*(?:tel|mailto|sms):/i', $decoded['plain'] ) ) {
			$reason = 'link';
		}
		foreach ( $hits as $hit ) {
			$range = Text::raw_range( $decoded['map'], $hit['at'], $hit['length'] );
			if ( null === $range ) {
				$reason = 'formatting';
				continue;
			}
			$old     = substr( $attribute['value'], $range[0] - $attribute['at'], $range[1] );
			$new     = 'href' === $attribute['name'] && 'email' !== $hit['what'] ? (string) preg_replace( '/[\s\x{00A0}]+/u', '', $hit['new'] ) : $hit['new'];
			$edits[] = [ $range[0], $old, 'plain' === $form ? $new : htmlspecialchars( $new, ENT_QUOTES, 'UTF-8', false ) ];
		}

		return [
			'edits'  => $edits,
			'parts'  => [] === $hits ? [] : self::parts( $decoded['plain'], 0, strlen( $decoded['plain'] ), $hits ),
			'reason' => $reason,
		];
	}

	/**
	 * Add what a block keeps in its own comment to the places.
	 *
	 * @param array<int|string, array<string, mixed>> $places  Places so far, by run.
	 * @param array<string, mixed>                    $comment As Text::read() gives it.
	 * @param string                                  $field   Field.
	 * @return array<int|string, array<string, mixed>>
	 */
	private function comment_places( array $places, array $comment, string $field ): array {
		$attributes = json_decode( $comment['json'] );
		if ( ! is_object( $attributes ) ) {
			return $places;
		}
		// Written back exactly as read, or a change would rewrite more than the words.
		$faithful = \serialize_block_attributes( (array) $attributes ) === $comment['json'];
		$names    = self::COMMENT_WORDS[ $comment['block'] ] ?? [];
		$closed   = [] !== array_intersect( $comment['stack'], [ 'core/html', 'core/shortcode' ] ) || ! str_starts_with( $comment['block'], 'core/' );
		$changed  = false;
		$person   = '';
		$shown    = [];
		foreach ( get_object_vars( $attributes ) as $name => $value ) {
			$words = implode( "\n", self::strings( json_decode( (string) \wp_json_encode( $value ), true ) ) );
			$hits  = $this->matcher->find( \wp_strip_all_tags( $words ) );
			if ( [] === $hits ) {
				continue;
			}
			$shown = self::parts( \wp_strip_all_tags( $words ), 0, strlen( \wp_strip_all_tags( $words ) ), $hits );
			if ( $closed || ! $faithful || ! is_string( $value ) || ! in_array( $name, $names, true ) || \wp_strip_all_tags( $value ) !== $value ) {
				$person = 'block';
				continue;
			}
			$link = 'url' === $name;
			if ( $link && 1 !== preg_match( '/^(?:tel|mailto|sms):/i', $value ) ) {
				$person = 'link';
				continue;
			}
			for ( $index = count( $hits ) - 1; $index >= 0; $index-- ) {
				$new   = $link && 'email' !== $hits[ $index ]['what'] ? (string) preg_replace( '/[\s\x{00A0}]+/u', '', $hits[ $index ]['new'] ) : $hits[ $index ]['new'];
				$value = substr_replace( $value, $new, $hits[ $index ]['at'], $hits[ $index ]['length'] );
			}
			$attributes->$name = $value;
			$changed           = true;
		}
		if ( ! $changed && '' === $person ) {
			return $places;
		}

		$run = null;
		foreach ( $places as $id => $place ) {
			if ( ( $place['block_id'] ?? null ) === $comment['block_id'] ) {
				$run = $id;
				break;
			}
		}
		if ( null === $run ) {
			$run            = 'c' . $comment['block_id'];
			$places[ $run ] = [
				'field'    => $field,
				'verdict'  => 'change',
				'reason'   => '',
				'parts'    => $shown,
				'edits'    => [],
				'judge'    => null,
				'block_id' => $comment['block_id'],
			];
		}
		if ( null !== $places[ $run ]['judge'] ) {
			$places[ $run ]['judge']['rewrite'] = false;
		}
		if ( '' !== $person ) {
			$places[ $run ]['verdict'] = 'person';
			$places[ $run ]['reason']  = $person;
		} elseif ( $changed ) {
			$places[ $run ]['edits'][] = [ $comment['at'], $comment['json'], \serialize_block_attributes( (array) $attributes ) ];
		}

		return $places;
	}

	/**
	 * The new words as they are stored in place of the old ones.
	 *
	 * @param string $words Plain words.
	 * @param string $old What they replace, as stored.
	 * @param string $form  As for places().
	 * @return string
	 */
	private static function written( string $words, string $old, string $form ): string {
		if ( 'plain' === $form ) {
			return $words;
		}
		if ( 'option' === $form ) {
			$words = \esc_html( $words );
		} elseif ( 'html' === $form || str_contains( $old, '&amp;' ) ) {
			$words = htmlspecialchars( $words, ENT_NOQUOTES, 'UTF-8' );
		}

		return str_contains( $old, '&nbsp;' ) ? str_replace( "\u{00A0}", '&nbsp;', $words ) : $words;
	}

	/**
	 * The sentence, or sentences, the hits stand in.
	 *
	 * @param string                           $plain Run of text.
	 * @param array<int, array<string, mixed>> $hits  Hits, in order.
	 * @return array{int, int} Where it starts and ends, without the space around it.
	 */
	private static function sentence( string $plain, array $hits ): array {
		$first = $hits[0]['at'];
		$last  = $hits[ count( $hits ) - 1 ]['at'] + $hits[ count( $hits ) - 1 ]['length'];
		$from  = 0;
		$until = strlen( $plain );
		// A full stop before a capital, or a new line. "Mill Ln. Then" is read as two, which only shortens what is shown.
		preg_match_all( '/(?<=[.!?])[\s\x{00A0}]+(?=[\p{Lu}0-9“"‘\'])|\n+/u', $plain, $breaks, PREG_OFFSET_CAPTURE );
		foreach ( $breaks[0] as [ $break, $at ] ) {
			if ( $at + strlen( $break ) <= $first ) {
				$from = $at + strlen( $break );
			} elseif ( $at >= $last ) {
				$until = $at;
				break;
			}
		}
		$piece = substr( $plain, $from, $until - $from );
		$from += strlen( $piece ) - strlen( ltrim( $piece ) );
		$until = $from + strlen( rtrim( ltrim( $piece ) ) );

		return [ $from, max( $from, $until ) ];
	}

	/**
	 * A sentence to show, with each old word and its new one.
	 *
	 * @param string                           $plain Run of text.
	 * @param int                              $from  Sentence start.
	 * @param int                              $until Sentence end.
	 * @param array<int, array<string, mixed>> $hits  Hits, in order.
	 * @return array<int, array<string, string>>
	 */
	private static function parts( string $plain, int $from, int $until, array $hits ): array {
		$parts = [];
		$at    = $from;
		foreach ( $hits as $hit ) {
			if ( $hit['at'] < $at || $hit['at'] >= $until ) {
				continue;
			}
			$parts[] = [ 't' => substr( $plain, $at, $hit['at'] - $at ) ];
			$parts[] = [
				'o' => substr( $plain, $hit['at'], $hit['length'] ),
				'n' => $hit['new'],
			];
			$at      = $hit['at'] + $hit['length'];
		}
		$parts[] = [ 't' => substr( $plain, $at, max( 0, $until - $at ) ) ];

		// Long runs keep what is around the change.
		$ends = [ 0, count( $parts ) - 1 ];
		foreach ( $ends as $end ) {
			$text = $parts[ $end ]['t'];
			if ( mb_strlen( $text ) > 90 ) {
				$parts[ $end ]['t'] = 0 === $end ? '…' . mb_substr( $text, -80 ) : mb_substr( $text, 0, 80 ) . '…';
			}
		}

		return array_values( array_filter( $parts, static fn( array $part ): bool => '' !== ( $part['t'] ?? 'x' ) ) );
	}

	/**
	 * Whether a position is inside a shortcode's brackets.
	 *
	 * @param string $plain Run of text.
	 * @param int    $at    Position.
	 * @return bool
	 */
	private static function in_shortcode( string $plain, int $at ): bool {
		$before = substr( $plain, 0, $at );
		$open   = strrpos( $before, '[' );

		return false !== $open && false === strpos( $before, ']', $open ) && 1 === preg_match( '/^\[[A-Za-z_]/', substr( $before, $open ) );
	}

	/**
	 * Whether every tag in a piece of HTML opens and closes inside it.
	 *
	 * @param string $html Piece.
	 * @return bool
	 */
	private static function balanced( string $html ): bool {
		preg_match_all( '~<(/?)([A-Za-z][A-Za-z0-9]*)[^>]*?(/?)>~', $html, $tags, PREG_SET_ORDER );
		$open = [];
		foreach ( $tags as $tag ) {
			$name = strtolower( $tag[2] );
			if ( '/' === $tag[3] || in_array( $name, [ 'br', 'img', 'hr', 'wbr' ], true ) ) {
				continue;
			}
			if ( '' === $tag[1] ) {
				$open[] = $name;
			} elseif ( array_pop( $open ) !== $name ) {
				return false;
			}
		}

		return [] === $open && ! str_contains( $html, '<!--' );
	}

	/**
	 * Every string anywhere inside a value.
	 *
	 * @param mixed $value Value.
	 * @return string[]
	 */
	private static function strings( mixed $value ): array {
		if ( is_string( $value ) ) {
			return [ $value ];
		}
		$out = [];
		foreach ( is_array( $value ) ? $value : ( is_object( $value ) ? get_object_vars( $value ) : [] ) as $inner ) {
			$out = array_merge( $out, self::strings( $inner ) );
		}

		return $out;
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
