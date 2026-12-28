<?php
/**
 * The menu at the top of the site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds the one menu the header shows, and adds and removes links in it, in a block theme and in a
 * classic one. Where it cannot be sure which menu that is, it says so and changes nothing.
 *
 * Nothing here checks a right or keeps a record: Publisher does both.
 *
 * @since NEXT_VERSION
 */
final class SiteMenu {

	/**
	 * Names themes give the classic menu location of their header.
	 *
	 * @since NEXT_VERSION
	 */
	public const HEADER_LOCATIONS = [ 'primary', 'menu-1', 'main', 'header', 'header-menu', 'main-menu', 'main_menu', 'primary-menu', 'primary_menu' ];

	/**
	 * Patterns and template parts followed this deep.
	 */
	private const DEPTH = 4;

	/**
	 * Find the header's menu. Changes nothing, and never makes one.
	 *
	 * `status` is `adds` when links can be added to menu `id`, `none` when nothing needs adding
	 * because the theme lists pages by itself, and `screen` when the person has to do it on the
	 * WordPress screen at `url`.
	 *
	 * @since NEXT_VERSION
	 * @return array{status: string, type: string, id: int, reason: string, url: string}
	 */
	public static function find(): array {
		return \wp_is_block_theme() ? self::find_block() : self::find_classic();
	}

	/**
	 * The pages the header's menu links to, in its order.
	 *
	 * @since NEXT_VERSION
	 * @return int[] Page IDs. Empty where find() names no menu.
	 */
	public static function page_ids(): array {
		$found = self::find();
		if ( 'adds' !== $found['status'] ) {
			return [];
		}
		$ids = [];
		if ( 'classic' === $found['type'] ) {
			foreach ( self::items( $found['id'] ) as $item ) {
				if ( 'post_type' === $item->type && 'page' === $item->object ) {
					$ids[] = (int) $item->object_id;
				}
			}
		} else {
			foreach ( self::flat( \parse_blocks( (string) \get_post_field( 'post_content', $found['id'], 'raw' ) ) ) as $block ) {
				if ( 'page' === ( $block['attrs']['type'] ?? '' ) && ! empty( $block['attrs']['id'] ) ) {
					$ids[] = (int) $block['attrs']['id'];
				}
			}
		}

		return array_values( array_unique( $ids ) );
	}

	/**
	 * Whether the footer of a block theme still holds the theme's example links, which lead nowhere.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public static function footer_has_examples(): bool {
		$part = \wp_is_block_theme() ? \get_block_template( \get_stylesheet() . '//footer', 'wp_template_part' ) : null;
		if ( null === $part ) {
			return false;
		}
		foreach ( self::flat( self::expand( \parse_blocks( (string) $part->content ), 0 ) ) as $block ) {
			if ( '#' === ( $block['attrs']['url'] ?? '' ) || \str_contains( (string) ( $block['innerHTML'] ?? '' ), 'href="#"' ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Classic menus to which WordPress adds every new page by itself.
	 *
	 * @since NEXT_VERSION
	 * @return int[]
	 */
	public static function auto_menus(): array {
		$options = \get_option( 'nav_menu_options' );
		$ids     = \is_array( $options ) && \is_array( $options['auto_add'] ?? null ) ? $options['auto_add'] : [];

		return array_values( array_filter( array_map( 'intval', $ids ), static fn( int $id ): bool => (bool) \wp_get_nav_menu_object( $id ) ) );
	}

	/**
	 * The link to a page in a classic menu.
	 *
	 * @since NEXT_VERSION
	 * @param int $menu_id Menu.
	 * @param int $page_id Page.
	 * @return int The item's ID, or 0.
	 */
	public static function item_for( int $menu_id, int $page_id ): int {
		foreach ( self::items( $menu_id ) as $item ) {
			if ( 'post_type' === $item->type && (int) $item->object_id === $page_id ) {
				return (int) $item->ID;
			}
		}

		return 0;
	}

	/**
	 * The published links to a page in every classic menu.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id Page.
	 * @return int[] Item IDs.
	 */
	public static function links_to( int $page_id ): array {
		$url   = \untrailingslashit( (string) \get_permalink( $page_id ) );
		$found = [];
		foreach ( \wp_get_nav_menus() as $menu ) {
			foreach ( self::items( (int) $menu->term_id ) as $item ) {
				$links = 'post_type' === $item->type
					? (int) $item->object_id === $page_id
					: 'custom' === $item->type && \untrailingslashit( (string) $item->url ) === $url;
				if ( $links && 'publish' === $item->post_status ) {
					$found[] = (int) $item->ID;
				}
			}
		}

		return $found;
	}

	/**
	 * Whether a classic menu holds a link of the person's own to the site's address.
	 *
	 * @since NEXT_VERSION
	 * @param int $menu_id Menu.
	 * @return bool
	 */
	public static function has_home_item( int $menu_id ): bool {
		foreach ( self::items( $menu_id ) as $item ) {
			if ( 'custom' === $item->type && self::is_home( (string) $item->url ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Add a link to a page at the end of a classic menu.
	 *
	 * @since NEXT_VERSION
	 * @param int $menu_id Menu.
	 * @param int $page_id Page.
	 * @return int The item's ID, or 0.
	 */
	public static function add_item( int $menu_id, int $page_id ): int {
		$item = \wp_update_nav_menu_item(
			$menu_id,
			0,
			[
				'menu-item-object-id' => $page_id,
				'menu-item-object'    => 'page',
				'menu-item-type'      => 'post_type',
				'menu-item-status'    => 'publish',
			]
		);

		return \is_wp_error( $item ) ? 0 : (int) $item;
	}

	/**
	 * Put items in the given order, in the places those items hold now.
	 *
	 * @since NEXT_VERSION
	 * @param int[] $item_ids Items in the order wanted.
	 * @return void
	 */
	public static function order_items( array $item_ids ): void {
		$item_ids = array_values( array_filter( $item_ids, static fn( int $id ): bool => null !== \get_post( $id ) ) );
		$places   = array_map( static fn( int $id ): int => (int) \get_post_field( 'menu_order', $id ), $item_ids );
		sort( $places );
		foreach ( $item_ids as $index => $id ) {
			if ( (int) \get_post_field( 'menu_order', $id ) !== $places[ $index ] ) {
				\wp_update_post(
					[
						'ID'         => $id,
						'menu_order' => $places[ $index ],
					]
				);
			}
		}
	}

	/**
	 * Whether an item is still the link that was added.
	 *
	 * @since NEXT_VERSION
	 * @param int    $menu_id Menu.
	 * @param int    $item_id Item.
	 * @param int    $page_id Page it linked to.
	 * @param string $title   Its own label when added.
	 * @return bool|null Null when it is gone.
	 */
	public static function item_unchanged( int $menu_id, int $item_id, int $page_id, string $title ): ?bool {
		$post = \get_post( $item_id );
		if ( null === $post || 'nav_menu_item' !== $post->post_type ) {
			return null;
		}

		// Links the person has put beneath it would lose their place.
		foreach ( self::items( $menu_id ) as $item ) {
			if ( (int) $item->menu_item_parent === $item_id ) {
				return false;
			}
		}

		return self::item_for( $menu_id, $page_id ) === $item_id && $post->post_title === $title;
	}

	/**
	 * A block menu with links added at its end. Saves nothing.
	 *
	 * @since NEXT_VERSION
	 * @param string                                                   $content   The `wp_navigation` post's content.
	 * @param array<string, array{id: int, title: string, home: bool}> $pages     Name => page, in order.
	 * @param bool                                                     $keep_home Whether a link to the site's address already there stands for the homepage.
	 * @return array{content: string, items: array<string, array<string, mixed>>} `items` holds the attributes added.
	 */
	public static function with_links( string $content, array $pages, bool $keep_home ): array {
		$blocks            = \parse_blocks( $content );
		[ $linked, $home ] = self::linked( self::flat( $blocks ) );

		$items = [];
		foreach ( $pages as $name => $page ) {
			if ( \in_array( $page['id'], $linked, true ) || ( $page['home'] && $keep_home && $home ) ) {
				continue;
			}
			$items[ $name ] = [
				'label' => $page['title'],
				'type'  => 'page',
				'id'    => $page['id'],
				'url'   => (string) \get_permalink( $page['id'] ),
				'kind'  => 'post-type',
			];
			$blocks[]       = [
				'blockName'    => 'core/navigation-link',
				'attrs'        => $items[ $name ],
				'innerBlocks'  => [],
				'innerHTML'    => '',
				'innerContent' => [],
			];
		}

		return [
			'content' => $items ? \serialize_blocks( $blocks ) : $content,
			'items'   => $items,
		];
	}

	/**
	 * What a block menu already links to.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array<string, mixed>> $blocks The menu's blocks.
	 * @return array{0: int[], 1: bool} The IDs linked, and whether some link leads to the site's address.
	 */
	public static function linked( array $blocks ): array {
		$linked = [];
		$home   = false;
		foreach ( $blocks as $block ) {
			$linked[] = (int) ( $block['attrs']['id'] ?? 0 );
			$home     = $home || 'core/home-link' === $block['blockName'] || self::is_home( (string) ( $block['attrs']['url'] ?? '' ) );
		}

		return [ $linked, $home ];
	}

	/**
	 * A block menu without the links that were added and are still as added. Saves nothing.
	 *
	 * @since NEXT_VERSION
	 * @param string                              $content Present content.
	 * @param array<string, array<string, mixed>> $items   Name => attributes added.
	 * @return array{content: string, left: string[]} `left` names the links that were changed and so stay.
	 */
	public static function without_links( string $content, array $items ): array {
		$blocks = \parse_blocks( $content );
		$kept   = [];
		$gone   = [];
		foreach ( $blocks as $block ) {
			// phpcs:ignore WordPress.PHP.StrictInArray.FoundNonStrictFalse -- The same attributes, in any order.
			$name = 'core/navigation-link' === $block['blockName'] && ! $block['innerBlocks'] ? array_search( $block['attrs'], $items, false ) : false;
			if ( false === $name ) {
				$kept[] = $block;
			} else {
				$gone[] = $name;
			}
		}
		$linked = array_map( static fn( array $block ): int => (int) ( $block['attrs']['id'] ?? 0 ), self::flat( $kept ) );
		$left   = [];
		foreach ( $items as $name => $attrs ) {
			if ( ! \in_array( $name, $gone, true ) && \in_array( (int) $attrs['id'], $linked, true ) ) {
				$left[] = $name;
			}
		}

		return [
			'content' => $gone ? \serialize_blocks( $kept ) : $content,
			'left'    => $left,
		];
	}

	/**
	 * Save a block menu, and put the old content back if the site altered the new on the way in.
	 *
	 * @since NEXT_VERSION
	 * @param int    $nav_id  The `wp_navigation` post.
	 * @param string $content New content.
	 * @return bool
	 */
	public static function save_block( int $nav_id, string $content ): bool {
		$before = (string) \get_post( $nav_id )->post_content;
		$save   = static fn( string $body ): mixed => \wp_update_post(
			\wp_slash(
				[
					'ID'           => $nav_id,
					'post_content' => $body,
				]
			)
		);
		$save( $content );
		if ( \get_post( $nav_id )->post_content === $content ) {
			return true;
		}
		$save( $before );

		return false;
	}

	/**
	 * The header's menu in a block theme.
	 *
	 * @return array{status: string, type: string, id: int, reason: string, url: string}
	 */
	private static function find_block(): array {
		$header = self::header_blocks();
		$blocks = self::expand( $header, 0 );
		$menus  = array_values( array_filter( $blocks, static fn( array $block ): bool => 'core/navigation' === $block['blockName'] ) );
		if ( ! $menus ) {
			return self::holds_page_list( $blocks )
				? self::answer( 'none', 'block' )
				: self::answer( 'screen', 'block', \__( 'The top of your site has no menu that Plume can add to.', 'plume-pro' ) );
		}
		if ( \count( $menus ) > 1 ) {
			return self::answer( 'screen', 'block', \__( 'The top of your site has more than one menu, so Plume leaves them to you.', 'plume-pro' ) );
		}
		$written = \__( 'The links at the top of your site are written into the header itself, so Plume leaves them to you.', 'plume-pro' );
		$attrs   = $menus[0]['attrs'];
		if ( isset( $attrs['__unstableLocation'] ) ) {
			return self::answer( 'screen', 'block', $written );
		}
		if ( ! empty( $attrs['ref'] ) ) {
			$nav = \get_post( (int) $attrs['ref'] );
			if ( null === $nav || 'wp_navigation' !== $nav->post_type || 'publish' !== $nav->post_status ) {
				return self::answer( 'screen', 'block', \__( 'The menu at the top of your site cannot be found.', 'plume-pro' ) );
			}
		} elseif ( $menus[0]['innerBlocks'] ) {
			return self::holds_page_list( $menus[0]['innerBlocks'] ) ? self::answer( 'none', 'block' ) : self::answer( 'screen', 'block', $written );
		} else {
			// What WordPress shows for an empty menu block: the newest published menu.
			$nav = \get_posts(
				[
					'post_type'   => 'wp_navigation',
					'post_status' => 'publish',
					'numberposts' => 1,
					'orderby'     => 'date',
					'order'       => 'DESC',
				]
			)[0] ?? null;
			if ( null === $nav ) {
				// WordPress makes one on the next visit: from a classic menu if there is one, else a list of pages.
				return \wp_get_nav_menus()
					? self::answer( 'screen', 'block', \__( 'Your site has not made its menu yet.', 'plume-pro' ) )
					: self::answer( 'none', 'block' );
			}
		}

		return self::holds_page_list( self::expand( \parse_blocks( $nav->post_content ), 0 ) )
			? self::answer( 'none', 'block' )
			: self::answer( 'adds', 'block', '', (int) $nav->ID );
	}

	/**
	 * The header's menu in a classic theme.
	 *
	 * @return array{status: string, type: string, id: int, reason: string, url: string}
	 */
	private static function find_classic(): array {
		$registered = array_keys( (array) \get_registered_nav_menus() );
		if ( ! $registered ) {
			return self::answer( 'none', 'classic' );
		}
		$header = array_values( array_intersect( $registered, self::HEADER_LOCATIONS ) );
		if ( 1 !== \count( $header ) ) {
			return self::answer( 'screen', 'classic', \__( 'Plume cannot tell which of your menus is at the top of the site.', 'plume-pro' ) );
		}
		$menu = \wp_get_nav_menu_object( (int) ( \get_nav_menu_locations()[ $header[0] ] ?? 0 ) );

		return $menu
			? self::answer( 'adds', 'classic', '', (int) $menu->term_id )
			: self::answer( 'none', 'classic', \__( 'No menu is set for the top of your site, so your theme decides what is listed there.', 'plume-pro' ) );
	}

	/**
	 * The blocks of the header the pages of the site use.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	private static function header_blocks(): array {
		$theme = \get_stylesheet();
		$slug  = 'header';
		foreach ( [ 'page', 'singular', 'index' ] as $name ) {
			$template = \get_block_template( "{$theme}//{$name}" );
			if ( null === $template ) {
				continue;
			}
			foreach ( self::flat( \parse_blocks( (string) $template->content ) ) as $block ) {
				$part = (string) ( $block['attrs']['slug'] ?? '' );
				if ( 'core/template-part' === $block['blockName'] && ( 'header' === ( $block['attrs']['tagName'] ?? '' ) || \str_contains( $part, 'header' ) ) ) {
					$slug = $part;
					break;
				}
			}
			break;
		}
		$part = \get_block_template( "{$theme}//{$slug}", 'wp_template_part' );

		return null === $part ? [] : \parse_blocks( (string) $part->content );
	}

	/**
	 * Every block, with what patterns and template parts hold in their place.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @param int                              $depth  How many patterns and parts deep.
	 * @return array<int, array<string, mixed>>
	 */
	private static function expand( array $blocks, int $depth ): array {
		$all = [];
		foreach ( $blocks as $block ) {
			if ( null === ( $block['blockName'] ?? null ) ) {
				continue;
			}
			$all[]  = $block;
			$inside = null;
			if ( $depth < self::DEPTH && 'core/pattern' === $block['blockName'] ) {
				$pattern = \WP_Block_Patterns_Registry::get_instance()->get_registered( (string) ( $block['attrs']['slug'] ?? '' ) );
				$inside  = $pattern ? \parse_blocks( (string) $pattern['content'] ) : null;
			} elseif ( $depth < self::DEPTH && 'core/template-part' === $block['blockName'] ) {
				$part   = \get_block_template( \get_stylesheet() . '//' . ( $block['attrs']['slug'] ?? '' ), 'wp_template_part' );
				$inside = $part ? \parse_blocks( (string) $part->content ) : null;
			}
			if ( null !== $inside ) {
				$all = array_merge( $all, self::expand( $inside, $depth + 1 ) );
			} elseif ( 'core/navigation' !== $block['blockName'] ) {
				$all = array_merge( $all, self::expand( $block['innerBlocks'], $depth ) );
			}
		}

		return $all;
	}

	/**
	 * Every named block with those inside it.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return array<int, array<string, mixed>>
	 */
	private static function flat( array $blocks ): array {
		$all = [];
		foreach ( $blocks as $block ) {
			if ( null !== ( $block['blockName'] ?? null ) ) {
				$all = array_merge( $all, [ $block ], self::flat( $block['innerBlocks'] ) );
			}
		}

		return $all;
	}

	/**
	 * Whether some block lists the site's pages.
	 *
	 * @param array<int, array<string, mixed>> $blocks Parsed blocks.
	 * @return bool
	 */
	private static function holds_page_list( array $blocks ): bool {
		return \in_array( 'core/page-list', array_column( self::flat( $blocks ), 'blockName' ), true );
	}

	/**
	 * Whether an address is the site's own front.
	 *
	 * @since NEXT_VERSION
	 * @param string $url Address.
	 * @return bool
	 */
	public static function is_home( string $url ): bool {
		return '' !== $url && ( '/' === $url || \untrailingslashit( $url ) === \untrailingslashit( \home_url() ) );
	}

	/**
	 * The items of a classic menu, drafts included.
	 *
	 * @param int $menu_id Menu.
	 * @return object[]
	 */
	private static function items( int $menu_id ): array {
		return (array) \wp_get_nav_menu_items( $menu_id, [ 'post_status' => 'publish,draft' ] );
	}

	/**
	 * What find() answers.
	 *
	 * @param string $status `adds`, `none` or `screen`.
	 * @param string $type   `block` or `classic`.
	 * @param string $reason Plain sentence.
	 * @param int    $id     Menu.
	 * @return array{status: string, type: string, id: int, reason: string, url: string}
	 */
	private static function answer( string $status, string $type, string $reason = '', int $id = 0 ): array {
		return [
			'status' => $status,
			'type'   => $type,
			'id'     => $id,
			'reason' => $reason,
			'url'    => 'block' === $type ? \admin_url( 'site-editor.php?postType=wp_navigation' ) : \admin_url( 'nav-menus.php' ),
		];
	}
}
