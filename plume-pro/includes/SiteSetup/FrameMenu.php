<?php
/**
 * The menu of a framed page of the new site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shows a framed page's site as it will be once the pages are published: the header's menu, the
 * lists of pages a theme draws by itself, the front page and Sample Page gone, so that the site can
 * be walked through before then.
 *
 * It only filters what is drawn in this one request: nothing is saved. FrameView hooks it in after
 * it has checked who is asking.
 *
 * @since NEXT_VERSION
 */
final class FrameMenu {

	/**
	 * Lowest ID of a stand-in classic menu item, far above what a site reaches.
	 */
	private const ITEM_ID = 1900000000;

	/**
	 * Lowest ID of a stand-in for a page that has no draft yet.
	 */
	private const PAGE_ID = 1950000000;

	/**
	 * ID of this request's first stand-in page. Random, so that nobody can guess where to look.
	 *
	 * @var int|null
	 */
	private static ?int $first_page = null;

	/**
	 * Draw this request as the site will be.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>  $setup  Set-up.
	 * @param string                $shown  Name of the page framed.
	 * @param int                   $framed ID of the page framed.
	 * @param array<string, string> $links  Page name => address, of the pages the site will hold.
	 * @return void
	 */
	public static function preview( array $setup, string $shown, int $framed, array $links ): void {
		$pages = self::pages( $setup, $links );
		$goes  = self::sample_that_goes( $setup );
		self::page_lists( $setup, $pages, $goes );
		self::front_page( $setup, $pages, $shown, $framed );
		self::without_links_to( $goes );

		$found = SiteMenu::find();
		// Adding to a menu is a choice, and takes a right. A list of pages grows by itself.
		if ( 'adds' !== $found['status'] || ! Publisher::menu_ticked( $setup ) || ! \current_user_can( 'edit_theme_options' ) ) {
			return;
		}
		if ( 'block' === $found['type'] ) {
			self::block( $setup, $pages, $shown );
		} else {
			self::classic( $setup, $pages, (int) $found['id'], $shown );
		}
	}

	/**
	 * Sample Page, where publishing will take it offline.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return int Its ID, or 0.
	 */
	private static function sample_that_goes( array $setup ): int {
		$sample = ( $setup['sample_page'] ?? true ) ? SiteSetup::sample_page_id() : 0;

		return $sample && Publisher::may_take_offline( $sample ) ? $sample : 0;
	}

	/**
	 * Have every list of pages hold what it will: the theme draws it, so that it looks right. This
	 * covers the Page List block and a classic header without a menu.
	 *
	 * @param array<string, mixed>                                                             $setup Set-up.
	 * @param array<int, array{name: string, id: int, title: string, url: string, home: bool}> $pages From pages().
	 * @param int                                                                              $goes  Sample Page to leave out, or 0.
	 * @return void
	 */
	private static function page_lists( array $setup, array $pages, int $goes ): void {
		$ours = [];
		$urls = [];
		foreach ( $pages as $index => $page ) {
			$draft = Drafts::post( $setup['pages'][ $page['name'] ] );
			$post  = null === $draft ? self::stand_in( $index, $page['title'] ) : clone $draft;

			$post->post_status = 'publish';
			// Lists of pages print a title as it is, and a title may hold markup.
			$post->post_title  = \esc_html( $page['title'] );
			$ours[]            = $post;
			$urls[ $post->ID ] = $page['url'];
		}
		\add_filter(
			'page_link',
			static fn( string $link, int $id ): string => $urls[ $id ] ?? $link,
			10,
			2
		);
		\add_filter(
			'get_pages',
			static function ( array $listed, array $args ) use ( $ours, $goes ): array {
				// Not the children of one page, nor a list by someone's or by a field.
				if ( 'page' !== $args['post_type'] || $args['child_of'] || $args['parent'] > 0 || $args['meta_key'] || $args['authors']
					|| ! \in_array( 'publish', \wp_parse_list( $args['post_status'] ), true )
				) {
					return $listed;
				}
				$include = \wp_parse_id_list( $args['include'] );
				$added   = $include ? array_filter( $ours, static fn( \WP_Post $post ): bool => \in_array( $post->ID, $include, true ) ) : $ours;
				$out     = array_merge( \wp_parse_id_list( $args['exclude'] ), \wp_parse_id_list( $args['exclude_tree'] ), [ $goes ] );
				$all     = self::merged( $listed, $added, $out, \str_contains( (string) $args['sort_column'], 'menu_order' ) );

				return $args['number'] ? \array_slice( $all, 0, (int) $args['number'] ) : $all;
			},
			10,
			2
		);
		// Kadence picks a header's pages with a query of its own before it lists them.
		\add_filter(
			'posts_results',
			static function ( array $found, \WP_Query $query ) use ( $ours, $goes ): array {
				$vars = $query->query_vars;
				if ( $query->is_main_query() || 'page' !== $vars['post_type'] || 'menu_order title' !== $vars['orderby']
					|| $vars['s'] || $vars['post__in'] || '' !== $vars['post_parent'] || $vars['meta_key'] || $vars['author']
				) {
					return $found;
				}
				$all = self::merged( $found, $ours, [ $goes ], true );

				return $vars['posts_per_page'] > 0 ? \array_slice( $all, 0, (int) $vars['posts_per_page'] ) : $all;
			},
			10,
			2
		);
	}

	/**
	 * A list of pages with the new ones in it, in order.
	 *
	 * @param object[]   $listed   Pages listed now.
	 * @param \WP_Post[] $added    New pages to list.
	 * @param int[]      $out      IDs to leave out.
	 * @param bool       $by_order Sort by menu order before title.
	 * @return object[]
	 */
	private static function merged( array $listed, array $added, array $out, bool $by_order ): array {
		$all = array_column( $listed, null, 'ID' );
		foreach ( $added as $post ) {
			$all[ $post->ID ] = $post;
		}
		$all = array_values( array_filter( $all, static fn( object $post ): bool => ! \in_array( $post->ID, $out, true ) ) );
		usort(
			$all,
			static fn( object $a, object $b ): int => [ $by_order ? $a->menu_order : 0, $a->post_title ] <=> [ $by_order ? $b->menu_order : 0, $b->post_title ]
		);

		return $all;
	}

	/**
	 * A page that has no draft yet, for the lists to name. It is in the object cache until the
	 * request ends, and never in the database. There it is a draft, which nobody else may read
	 * where the cache is shared between requests.
	 *
	 * @param int    $index Place in the order of the site.
	 * @param string $title Title.
	 * @return \WP_Post
	 */
	private static function stand_in( int $index, string $title ): \WP_Post {
		$id   = self::page_id( $index );
		$post = new \WP_Post(
			(object) [
				'ID'          => $id,
				'post_type'   => 'page',
				'post_status' => 'draft',
				'post_title'  => $title,
				'post_name'   => "plume-page-{$index}",
				'post_parent' => 0,
				'menu_order'  => $index + 1,
				'filter'      => 'raw',
			]
		);
		\wp_cache_set( $id, $post, 'posts', MINUTE_IN_SECONDS );
		\add_action(
			'shutdown',
			static function () use ( $id ): void {
				\wp_cache_delete( $id, 'posts' );
			}
		);

		return $post;
	}

	/**
	 * The ID of a page's stand-in.
	 *
	 * @param int $index Place in the order of the site.
	 * @return int
	 */
	private static function page_id( int $index ): int {
		self::$first_page ??= self::PAGE_ID + 100 * \wp_rand( 0, 1000000 );

		return self::$first_page + $index;
	}

	/**
	 * With the front page ticked, frame the homepage as the front page, and let themes that treat
	 * the front page apart, such as with a "Home" link of their own, do so on the other pages.
	 *
	 * @param array<string, mixed>                                                             $setup  Set-up.
	 * @param array<int, array{name: string, id: int, title: string, url: string, home: bool}> $pages  From pages().
	 * @param string                                                                           $shown  Name of the page framed.
	 * @param int                                                                              $framed ID of the page framed.
	 * @return void
	 */
	private static function front_page( array $setup, array $pages, string $shown, int $framed ): void {
		$home = array_search( true, array_column( $pages, 'home' ), true );
		if ( false === $home || ! Publisher::front( $setup )['ticked'] ) {
			return;
		}
		$id = $framed;
		if ( $pages[ $home ]['name'] !== $shown ) {
			$id = $pages[ $home ]['id'] ? $pages[ $home ]['id'] : self::page_id( $home );
		}
		\add_filter( 'pre_option_show_on_front', static fn(): string => 'page' );
		\add_filter( 'pre_option_page_on_front', static fn(): int => $id );
	}

	/**
	 * Leave the menu links to a page out.
	 *
	 * @param int $page_id Page, or 0.
	 * @return void
	 */
	private static function without_links_to( int $page_id ): void {
		if ( ! $page_id ) {
			return;
		}
		\add_filter(
			'wp_nav_menu_objects',
			static fn( array $items ): array => array_filter(
				$items,
				static fn( object $item ): bool => 'post_type' !== $item->type || (int) $item->object_id !== $page_id
			)
		);
		\add_filter(
			'pre_render_block',
			static fn( ?string $html, array $block ): ?string => 'core/navigation-link' === $block['blockName'] && (int) ( $block['attrs']['id'] ?? 0 ) === $page_id ? '' : $html,
			10,
			2
		);
	}

	/**
	 * Add the new pages to the first navigation block drawn, which is the header's.
	 *
	 * @param array<string, mixed>                                                             $setup Set-up.
	 * @param array<int, array{name: string, id: int, title: string, url: string, home: bool}> $pages From pages().
	 * @param string                                                                           $shown Name of the page framed.
	 * @return void
	 */
	private static function block( array $setup, array $pages, string $shown ): void {
		$drawn = false;
		\add_filter(
			'block_core_navigation_render_inner_blocks',
			static function ( \WP_Block_List $inner ) use ( $setup, $pages, $shown, &$drawn ): \WP_Block_List {
				if ( $drawn ) {
					return $inner;
				}
				$drawn  = true;
				$blocks = [];
				foreach ( $inner as $block ) {
					$blocks[] = $block->parsed_block;
				}
				// Appended in place, as only this list knows the context its blocks are drawn in.
				foreach ( self::missing( $setup, $pages, $blocks ) as $page ) {
					$inner[] = self::link( $page, $page['name'] === $shown );
				}

				return $inner;
			}
		);
	}

	/**
	 * Add the new pages to the classic menu of the header as it is drawn.
	 *
	 * @param array<string, mixed>                                                             $setup   Set-up.
	 * @param array<int, array{name: string, id: int, title: string, url: string, home: bool}> $pages   From pages().
	 * @param int                                                                              $menu_id The header's menu.
	 * @param string                                                                           $shown   Name of the page framed.
	 * @return void
	 */
	private static function classic( array $setup, array $pages, int $menu_id, string $shown ): void {
		\add_filter(
			'wp_nav_menu_objects',
			static function ( array $items, object $args ) use ( $setup, $pages, $menu_id, $shown ): array {
				if ( ! \in_array( $args->theme_location ?? '', SiteMenu::HEADER_LOCATIONS, true )
					|| (int) ( \get_nav_menu_locations()[ $args->theme_location ] ?? 0 ) !== $menu_id
				) {
					return $items;
				}
				$home = Publisher::front( $setup )['ticked'] && SiteMenu::has_home_item( $menu_id );
				foreach ( $pages as $index => $page ) {
					if ( ( $page['home'] && $home ) || ( $page['id'] && SiteMenu::item_for( $menu_id, $page['id'] ) ) ) {
						continue;
					}
					$id = self::ITEM_ID + $index;
					// Themes mark the link to the page being read, as they will once it is live.
					$current = $page['name'] === $shown;
					$items[] = (object) [
						'ID'                    => $id,
						'db_id'                 => $id,
						'menu_item_parent'      => '0',
						'object_id'             => 0,
						'object'                => 'custom',
						'type'                  => 'custom',
						'post_type'             => 'nav_menu_item',
						'post_status'           => 'publish',
						'post_parent'           => 0,
						'title'                 => \esc_html( $page['title'] ),
						'url'                   => $page['url'],
						'target'                => '',
						'attr_title'            => '',
						'description'           => '',
						'xfn'                   => '',
						'classes'               => array_merge( [ 'menu-item', 'menu-item-type-custom' ], $current ? [ 'current-menu-item' ] : [] ),
						'current'               => $current,
						'current_item_parent'   => false,
						'current_item_ancestor' => false,
					];
				}

				return $items;
			},
			10,
			2
		);
	}

	/**
	 * The new pages in the order of the site, Home first.
	 *
	 * @param array<string, mixed>  $setup Set-up.
	 * @param array<string, string> $links As for preview().
	 * @return array<int, array{name: string, id: int, title: string, url: string, home: bool}>
	 */
	private static function pages( array $setup, array $links ): array {
		$pages = [];
		foreach ( SitePlan::ordered( $setup['pages'] ) as $name => $page ) {
			// A page written again is in the menus and lists as its owner has it.
			if ( isset( $links[ $name ] ) && ! Drafts::replaces( $page ) ) {
				$pages[] = [
					'name'  => $name,
					'id'    => Drafts::post( $page ) ? (int) $page['post_id'] : 0,
					'title' => Drafts::title( $page ),
					'url'   => $links[ $name ],
					'home'  => 'home' === $page['kind'],
				];
			}
		}

		return $pages;
	}

	/**
	 * The new pages a menu does not link to yet.
	 *
	 * @param array<string, mixed>                                                             $setup  Set-up.
	 * @param array<int, array{name: string, id: int, title: string, url: string, home: bool}> $pages  From pages().
	 * @param array<int, array<string, mixed>>                                                 $blocks The menu's blocks.
	 * @return array<int, array{name: string, id: int, title: string, url: string, home: bool}>
	 */
	private static function missing( array $setup, array $pages, array $blocks ): array {
		[ $linked, $home ] = SiteMenu::linked( $blocks );
		$home              = $home && Publisher::front( $setup )['ticked'];

		return array_values(
			array_filter(
				$pages,
				static fn( array $page ): bool => ! ( $page['home'] && $home ) && ! ( $page['id'] && \in_array( $page['id'], $linked, true ) )
			)
		);
	}

	/**
	 * A menu link: its words and its address only, as a link with the ID of a draft is not drawn.
	 *
	 * @param array{title: string, url: string} $page    Page.
	 * @param bool                              $current Whether it is the page framed.
	 * @return array<string, mixed> A parsed block.
	 */
	private static function link( array $page, bool $current ): array {
		return [
			'blockName'    => 'core/navigation-link',
			'attrs'        => [
				'label' => \esc_html( $page['title'] ),
				'url'   => $page['url'],
			] + ( $current ? [ 'className' => 'current-menu-item' ] : [] ),
			'innerBlocks'  => [],
			'innerHTML'    => '',
			'innerContent' => [],
		];
	}
}
