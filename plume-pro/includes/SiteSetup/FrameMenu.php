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
 * Shows the menu at the top of a framed page as it will be once the pages are published, so that
 * the site can be walked through before then.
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
	 * Draw the header's menu of this request with the new pages in it.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return void
	 */
	public static function preview( array $setup ): void {
		$found = SiteMenu::find();
		// Adding to a menu is a choice, and takes a right. A list of pages grows by itself.
		if ( 'adds' === $found['status'] && ( false === $setup['menu'] || ! \current_user_can( 'edit_theme_options' ) ) ) {
			return;
		}
		if ( 'block' === $found['type'] && 'screen' !== $found['status'] ) {
			self::block( $setup, $found['status'] );
		} elseif ( 'classic' === $found['type'] && 'adds' === $found['status'] ) {
			self::classic( $setup, (int) $found['id'] );
		}
	}

	/**
	 * Filter the first navigation block drawn, which is the header's.
	 *
	 * @param array<string, mixed> $setup  Set-up.
	 * @param string               $status `adds` or `none`, from SiteMenu::find().
	 * @return void
	 */
	private static function block( array $setup, string $status ): void {
		$drawn = false;
		\add_filter(
			'block_core_navigation_render_inner_blocks',
			static function ( \WP_Block_List $inner ) use ( $setup, $status, &$drawn ): \WP_Block_List {
				if ( $drawn ) {
					return $inner;
				}
				$drawn  = true;
				$blocks = [];
				foreach ( $inner as $block ) {
					$blocks[] = $block->parsed_block;
				}
				if ( 'adds' === $status ) {
					$added  = self::missing( $setup, $blocks );
					$blocks = array_merge( $blocks, array_map( [ self::class, 'link' ], $added ) );
				} else {
					$lists = array_keys( array_column( $blocks, 'blockName' ), 'core/page-list', true );
					if ( ! $lists ) {
						return $inner;
					}
					array_splice( $blocks, $lists[0], 1, array_map( [ self::class, 'link' ], array_merge( self::pages( $setup ), self::staying( $setup ) ) ) );
				}
				// The list is changed in place, as only it knows the context its blocks are drawn in.
				foreach ( array_keys( iterator_to_array( $inner ) ) as $offset ) {
					unset( $inner[ $offset ] );
				}
				foreach ( $blocks as $block ) {
					$inner[] = $block;
				}

				return $inner;
			}
		);
	}

	/**
	 * Add the new pages to the classic menu of the header as it is drawn.
	 *
	 * @param array<string, mixed> $setup   Set-up.
	 * @param int                  $menu_id The header's menu.
	 * @return void
	 */
	private static function classic( array $setup, int $menu_id ): void {
		\add_filter(
			'wp_nav_menu_objects',
			static function ( array $items, object $args ) use ( $setup, $menu_id ): array {
				if ( ! \in_array( $args->theme_location ?? '', SiteMenu::HEADER_LOCATIONS, true )
					|| (int) ( \get_nav_menu_locations()[ $args->theme_location ] ?? 0 ) !== $menu_id
				) {
					return $items;
				}
				$home = Publisher::front( $setup )['ticked'] && SiteMenu::has_home_item( $menu_id );
				foreach ( self::pages( $setup ) as $index => $page ) {
					if ( ( $page['home'] && $home ) || ( $page['id'] && SiteMenu::item_for( $menu_id, $page['id'] ) ) ) {
						continue;
					}
					$id      = self::ITEM_ID + $index;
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
						'classes'               => [ 'menu-item', 'menu-item-type-custom' ],
						'current'               => false,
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
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<int, array{id: int, title: string, url: string, home: bool}>
	 */
	private static function pages( array $setup ): array {
		$links = FrameView::links( $setup );
		$pages = [];
		foreach ( SitePlan::ordered( $setup['pages'] ) as $name => $page ) {
			if ( isset( $links[ $name ] ) ) {
				$pages[] = [
					'id'    => (int) $page['post_id'],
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
	 * @param array<string, mixed>             $setup  Set-up.
	 * @param array<int, array<string, mixed>> $blocks The menu's blocks.
	 * @return array<int, array{id: int, title: string, url: string, home: bool}>
	 */
	private static function missing( array $setup, array $blocks ): array {
		$linked = [];
		$home   = false;
		foreach ( $blocks as $block ) {
			$linked[] = (int) ( $block['attrs']['id'] ?? 0 );
			$home     = $home || 'core/home-link' === $block['blockName'] || SiteMenu::is_home( (string) ( $block['attrs']['url'] ?? '' ) );
		}
		$home = $home && Publisher::front( $setup )['ticked'];

		return array_values(
			array_filter(
				self::pages( $setup ),
				static fn( array $page ): bool => ! ( $page['home'] && $home ) && ! ( $page['id'] && \in_array( $page['id'], $linked, true ) )
			)
		);
	}

	/**
	 * The published pages a list of pages shows now and will still show.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<int, array{id: int, title: string, url: string, home: bool}>
	 */
	private static function staying( array $setup ): array {
		$sample = ( $setup['sample_page'] ?? true ) ? SiteSetup::sample_page_id() : 0;
		$ours   = array_map( 'intval', array_column( $setup['pages'], 'post_id' ) );
		$pages  = [];
		foreach ( (array) \get_pages(
			[
				'parent'      => 0,
				'sort_column' => 'menu_order,post_title',
			]
		) as $page ) {
			if ( $page->ID !== $sample && ! \in_array( $page->ID, $ours, true ) ) {
				$pages[] = [
					'id'    => $page->ID,
					'title' => $page->post_title,
					'url'   => (string) \get_permalink( $page ),
					'home'  => false,
				];
			}
		}

		return $pages;
	}

	/**
	 * A menu link: its words and its address only, as a link with the ID of a draft is not drawn.
	 *
	 * @param array{title: string, url: string} $page Page.
	 * @return array<string, mixed> A parsed block.
	 */
	private static function link( array $page ): array {
		return [
			'blockName'    => 'core/navigation-link',
			'attrs'        => [
				'label' => \esc_html( $page['title'] ),
				'url'   => $page['url'],
			],
			'innerBlocks'  => [],
			'innerHTML'    => '',
			'innerContent' => [],
		];
	}
}
