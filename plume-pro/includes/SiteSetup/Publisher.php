<?php
/**
 * Publishing the new site's pages.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;
use WP_Error;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Publishes the pages together, sets the front page and the menu, and takes Sample Page offline.
 *
 * Each change is written to the put back record before it is made and marked when done. A second
 * press goes on where a failed or killed one stopped: it skips what is done and never overwrites an
 * earlier value in the record. From the moment the record is there, nothing is written or filled.
 *
 * @since NEXT_VERSION
 */
final class Publisher {

	/**
	 * Publish the pages whose drafts the person has just seen.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $asked {
	 *     What the person sent.
	 *
	 *     @type int                   $version     Version of the set-up they saw.
	 *     @type array<string, string> $hashes      Page name => hash of the draft they saw.
	 *     @type bool|null             $front       Show the new homepage in front.
	 *     @type bool|null             $menu        Add the pages to the menu.
	 *     @type bool|null             $sample_page Take Sample Page offline.
	 *     @type bool                  $gaps_seen   They have seen the details still to fill in.
	 * }
	 * @return array{refusal: array{code: string, message: string, url: string}|null}|WP_Error `refusal` says
	 *         what could not be done. A WP_Error (`plume_setup_redraw`, `plume_setup_changed`,
	 *         `plume_setup_gaps`, both with `names`, and those of a change) means nothing was changed.
	 */
	public static function publish( array $asked ): array|WP_Error {
		return SetupStore::locked(
			static function () use ( $asked ): array|WP_Error {
				$setup = SetupStore::read_for_change( (int) $asked['version'] );
				if ( \is_wp_error( $setup ) ) {
					return $setup;
				}
				if ( ! SiteSetup::enabled() ) {
					return [ 'refusal' => SiteSetup::blocked() ];
				}
				$record = SetupStore::publishing( $setup ) ? SetupStore::read_record() : null;
				if ( $record && $record['done'] ) {
					return [ 'refusal' => null ];
				}
				if ( PageWriter::writing( $setup ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'A page is still being written.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$names = $record ? $record['order'] : Drafts::names( $setup );
				if ( ! $record && ( ! $names || Drafts::fingerprint( $setup ) !== $setup['drawn'] ) ) {
					return self::redraw();
				}

				$checked = self::check( $setup, $names, (array) $asked['hashes'], ! empty( $asked['gaps_seen'] ) );
				if ( null !== $checked ) {
					return \is_wp_error( $checked ) ? $checked : [ 'refusal' => SiteSetup::with_url( $checked ) ];
				}
				$refusal = self::relink( $setup, $names );
				if ( null !== $refusal ) {
					return [ 'refusal' => SiteSetup::with_url( $refusal ) ];
				}

				foreach ( [ 'front', 'menu', 'sample_page' ] as $choice ) {
					$setup[ $choice ] = $asked[ $choice ] ?? $setup[ $choice ];
				}
				$setup['asked'] = [];
				++$setup['version'];
				PageWriter::cancel();
				$record = self::intend( $setup, $names, $record );
				SetupStore::save_record( $record );
				SetupStore::save( $setup );

				$refusal = self::carry_out( $record );
				if ( null === $refusal ) {
					$record['done'] = true;
					$record['at']   = \time();
					SetupStore::save_record( $record );
					self::finish( $setup );
				}

				return [ 'refusal' => null === $refusal ? null : SiteSetup::with_url( $refusal ) ];
			}
		);
	}

	/**
	 * Details of a page still to fill in that its draft still holds.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $page Page of the set-up.
	 * @return array<int, array{label: string, text: string}>
	 */
	public static function gaps( array $page ): array {
		$post = Drafts::post( $page );
		if ( null === $post ) {
			return $page['to_check'];
		}
		$plain = static fn( string $markup ): string => (string) preg_replace( '/\s+/u', ' ', html_entity_decode( \wp_strip_all_tags( str_replace( '<', ' <', $markup ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$words = $plain( $post->post_content );

		return array_values( array_filter( $page['to_check'], static fn( array $gap ): bool => false !== mb_stripos( $words, $gap['text'] ) ) );
	}

	/**
	 * Whether the new homepage can be shown in front, and whether that is ticked.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return array{offer: bool, ticked: bool, warning: string}
	 */
	public static function front( array $setup ): array {
		$offer = \current_user_can( 'manage_options' ) && ! self::theme_owns_front();
		$posts = self::has_posts();

		return [
			'offer'   => $offer,
			'ticked'  => $offer && ( $setup['front'] ?? ( ! $posts && 'page' !== \get_option( 'show_on_front' ) ) ),
			'warning' => $offer && $posts ? \__( 'Your latest posts will no longer be on your front page.', 'plume-pro' ) : '',
		];
	}

	/**
	 * Check everything before anything is changed.
	 *
	 * @param array<string, mixed>  $setup     Set-up.
	 * @param string[]              $names     Pages.
	 * @param array<string, string> $hashes    What the person saw.
	 * @param bool                  $gaps_seen Whether they have seen the gaps.
	 * @return WP_Error|array<string, mixed>|null A WP_Error for the screen, a refusal from Pages, or null.
	 */
	private static function check( array $setup, array $names, array $hashes, bool $gaps_seen ): WP_Error|array|null {
		$pending = [];
		$changed = [];
		$gaps    = [];
		foreach ( $names as $name ) {
			$page = $setup['pages'][ $name ];
			$post = Drafts::post( $page );
			// Published by an earlier press.
			if ( $post && 'publish' === $post->post_status && SetupStore::publishing( $setup ) ) {
				continue;
			}
			if ( null === $post || md5( $post->post_content ) !== ( $hashes[ $name ] ?? '' ) ) {
				$changed[] = $page['title'];
				continue;
			}
			$pending[ $name ] = $page;
			if ( self::gaps( $page ) ) {
				$gaps[] = $page['title'];
			}
		}
		if ( $changed ) {
			return new WP_Error(
				'plume_setup_changed',
				/* translators: %s: page titles. */
				\sprintf( \__( 'These pages have changed since you checked them: %s', 'plume-pro' ), implode( ', ', $changed ) ),
				[
					'status' => 409,
					'names'  => $changed,
				]
			);
		}
		if ( $gaps && ! $gaps_seen ) {
			return new WP_Error(
				'plume_setup_gaps',
				\__( 'Some pages still have details to fill in. Visitors will see these.', 'plume-pro' ),
				[
					'status' => 409,
					'names'  => $gaps,
				]
			);
		}
		foreach ( $pending as $page ) {
			$refusal = Pages::may_publish( $page['post_id'] );
			if ( null !== $refusal ) {
				return self::named( $refusal, $page['title'] );
			}
		}

		return null;
	}

	/**
	 * Point the drafts' links at pages whose address has changed since they were drawn.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @param string[]             $names Pages.
	 * @return array<string, mixed>|null A refusal.
	 */
	private static function relink( array &$setup, array $names ): ?array {
		$moved = [];
		foreach ( $names as $name ) {
			$post = \get_post( $setup['pages'][ $name ]['post_id'] );
			$path = $post && 'draft' === $post->post_status ? Pages::path( $post->ID ) : '';
			if ( '' !== $path && $path !== $setup['pages'][ $name ]['path'] ) {
				$moved[ $setup['pages'][ $name ]['path'] ] = $path;
				$setup['pages'][ $name ]['path']           = $path;
			}
		}
		foreach ( $moved ? $names : [] as $name ) {
			$page = $setup['pages'][ $name ];
			if ( 'draft' !== \get_post_status( $page['post_id'] ) ) {
				continue;
			}
			$ours = ! PageWriter::hand_edited( $page );
			$got  = Pages::relink( $page['post_id'], $moved );
			if ( isset( $got['code'] ) ) {
				return self::named( $got, $page['title'] );
			}
			if ( $ours ) {
				$setup['pages'][ $name ]['hash'] = $got['hash'];
			}
			SetupStore::save( $setup );
		}

		return null;
	}

	/**
	 * The record of what is about to be done. What an earlier press recorded stays as it was.
	 *
	 * @param array<string, mixed>      $setup  Set-up.
	 * @param string[]                  $names  Pages in the order of the site.
	 * @param array<string, mixed>|null $record From an earlier press.
	 * @return array<string, mixed>
	 */
	private static function intend( array $setup, array $names, ?array $record ): array {
		if ( null === $record ) {
			$record = [
				'setup'  => $setup['id'],
				'user'   => (int) $setup['user'],
				'done'   => false,
				'at'     => 0,
				'hidden' => false,
				'order'  => $names,
				'home'   => '',
				'pages'  => [],
				'front'  => [
					'before' => null,
					'done'   => false,
				],
				'menus'  => [],
				'sample' => [
					'id'   => SiteSetup::sample_page_id(),
					'done' => false,
				],
			];
			foreach ( $names as $name ) {
				$page                     = $setup['pages'][ $name ];
				$record['pages'][ $name ] = [
					'id'        => (int) $page['post_id'],
					'title'     => $page['title'],
					'hash'      => '',
					'published' => false,
				];
				if ( 'home' === $page['kind'] ) {
					$record['home'] = $name;
				}
			}
		}
		$record['front']['do']  = self::front( $setup )['ticked'];
		$record['menu_do']      = (bool) ( $setup['menu'] ?? true );
		$record['sample']['do'] = (bool) ( $setup['sample_page'] ?? true );

		return $record;
	}

	/**
	 * Make the changes the record holds: pages, front page, menu, Sample Page.
	 *
	 * @param array<string, mixed> $record Record, saved as it goes.
	 * @return array<string, mixed>|null The first refusal.
	 */
	private static function carry_out( array &$record ): ?array {
		// Contact first and Home last, so that a homepage never goes live with links to nothing.
		foreach ( array_reverse( $record['order'] ) as $name ) {
			$page = $record['pages'][ $name ];
			if ( $page['published'] ) {
				continue;
			}
			$post = \get_post( $page['id'] );
			if ( null === $post || 'publish' !== $post->post_status ) {
				$record['pages'][ $name ]['hash'] = md5( (string) ( $post->post_content ?? '' ) );
				SetupStore::save_record( $record );
				$got = Pages::publish( $page['id'] );
				if ( isset( $got['code'] ) ) {
					return self::named( $got, $page['title'] );
				}
			}
			$record['pages'][ $name ]['published'] = true;
			SetupStore::save_record( $record );
		}

		self::set_front( $record );
		$refusal = self::set_menu( $record );

		return self::put_sample_aside( $record ) ?? $refusal;
	}

	/**
	 * Show the new homepage in front.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return void
	 */
	private static function set_front( array &$record ): void {
		if ( ! $record['front']['do'] || $record['front']['done'] || '' === $record['home'] || ! \current_user_can( 'manage_options' ) ) {
			return;
		}
		$record['front']['before'] ??= [
			'show_on_front' => (string) \get_option( 'show_on_front' ),
			'page_on_front' => (int) \get_option( 'page_on_front' ),
		];
		SetupStore::save_record( $record );
		\update_option( 'page_on_front', $record['pages'][ $record['home'] ]['id'] );
		\update_option( 'show_on_front', 'page' );
		$record['front']['done'] = true;
		SetupStore::save_record( $record );
	}

	/**
	 * Add the pages to the header's menu, and note the links WordPress added by itself.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>|null A refusal.
	 */
	private static function set_menu( array &$record ): ?array {
		$found = SiteMenu::find();
		$add   = $record['menu_do'] && 'adds' === $found['status'] && \current_user_can( 'edit_theme_options' );
		$menu  = $add && 'classic' === $found['type'] ? $found['id'] : 0;

		foreach ( array_unique( array_filter( array_merge( SiteMenu::auto_menus(), [ $menu ] ) ) ) as $id ) {
			self::classic_links( $record, $id, $id === $menu );
		}
		if ( ! $add || 'block' !== $found['type'] ) {
			return null;
		}

		$pages = [];
		foreach ( $record['order'] as $name ) {
			$pages[ $name ] = [
				'id'    => $record['pages'][ $name ]['id'],
				'title' => $record['pages'][ $name ]['title'],
				'home'  => $name === $record['home'],
			];
		}
		$content = (string) \get_post( $found['id'] )->post_content;
		$added   = SiteMenu::with_links( $content, $pages, $record['front']['do'] );
		if ( ! $added['items'] ) {
			return null;
		}
		$key  = 'block:' . $found['id'];
		$held = $record['menus'][ $key ] ?? [
			'type'   => 'block',
			'id'     => $found['id'],
			'before' => $content,
			'items'  => [],
		];

		$held['items']           = array_replace( $held['items'], $added['items'] );
		$held['after']           = md5( $added['content'] );
		$record['menus'][ $key ] = $held;
		SetupStore::save_record( $record );

		return SiteMenu::save_block( $found['id'], $added['content'] ) ? null : [
			'code'    => 'would_alter',
			'message' => \__( 'Something on this site changes the menu as it is saved, so the menu was left as it was.', 'plume-pro' ),
		];
	}

	/**
	 * Record the links to the new pages in a classic menu, adding the missing ones to the header's,
	 * and put them in the order of the site.
	 *
	 * @param array<string, mixed> $record Record.
	 * @param int                  $menu   Menu.
	 * @param bool                 $add    Whether this is the header's menu and missing links are added.
	 * @return void
	 */
	public static function classic_links( array &$record, int $menu, bool $add ): void {
		$key   = 'classic:' . $menu;
		$items = [];
		foreach ( $record['order'] as $name ) {
			$page = $record['pages'][ $name ]['id'];
			$item = SiteMenu::item_for( $menu, $page );
			// Their own "Home" link leads to the front page, so a second one is not wanted.
			$doubles_home = $name === $record['home'] && $record['front']['do'] && SiteMenu::has_home_item( $menu );
			if ( $add && $doubles_home && $item ) {
				\wp_delete_post( $item, true );
				unset( $record['menus'][ $key ]['items'][ $name ] );
				continue;
			}
			if ( ! $item && ( ! $add || $doubles_home ) ) {
				continue;
			}
			$record['menus'][ $key ]                   ??= [
				'type'  => 'classic',
				'id'    => $menu,
				'items' => [],
			];
			$record['menus'][ $key ]['items'][ $name ] ??= [
				'item'  => 0,
				'page'  => $page,
				'title' => '',
			];
			SetupStore::save_record( $record );
			$item = $item ? $item : SiteMenu::add_item( $menu, $page );
			if ( $item ) {
				$record['menus'][ $key ]['items'][ $name ] = [
					'item'  => $item,
					'page'  => $page,
					'title' => (string) \get_post_field( 'post_title', $item, 'raw' ),
				];
				$items[]                                   = $item;
				SetupStore::save_record( $record );
			}
		}
		SiteMenu::order_items( $items );
	}

	/**
	 * Take WordPress's Sample Page offline.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<string, mixed>|null A refusal.
	 */
	private static function put_sample_aside( array &$record ): ?array {
		$sample = $record['sample'];
		if ( ! $sample['do'] || $sample['done'] || ! $sample['id'] || ! \current_user_can( 'edit_post', $sample['id'] ) ) {
			return null;
		}
		if ( 'publish' === \get_post_status( $sample['id'] ) ) {
			$got = Pages::set_status( $sample['id'], 'draft' );
			if ( isset( $got['code'] ) ) {
				return self::named( $got, (string) \get_post_field( 'post_title', $sample['id'], 'raw' ) );
			}
		}
		$record['sample']['done'] = true;
		SetupStore::save_record( $record );

		return null;
	}

	/**
	 * The set-up once its pages are live. Their sections are no longer needed.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return void
	 */
	private static function finish( array $setup ): void {
		$setup['step'] = 'live';
		foreach ( $setup['pages'] as &$page ) {
			$page['sections'] = [];
		}
		unset( $page );
		SetupStore::save( $setup );
	}

	/**
	 * Whether the theme has a template of its own for the front page, which would hide the page.
	 *
	 * @return bool
	 */
	private static function theme_owns_front(): bool {
		return \wp_is_block_theme()
			? null !== \get_block_template( \get_stylesheet() . '//front-page' )
			: '' !== \locate_template( [ 'front-page.php' ] );
	}

	/**
	 * Whether the site has published posts of its own, besides WordPress's Hello world.
	 *
	 * @return bool
	 */
	private static function has_posts(): bool {
		foreach ( \get_posts( [ 'numberposts' => 2 ] ) as $post ) {
			$untouched = $post->post_modified_gmt === $post->post_date_gmt && ( 'hello-world' === $post->post_name || 1 === $post->ID );
			if ( ! $untouched ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * The error for drafts that are behind the person's choices.
	 *
	 * @return WP_Error
	 */
	private static function redraw(): WP_Error {
		return new WP_Error( 'plume_setup_redraw', \__( 'Your pages have changed since the drafts were made. Look at them again before you publish.', 'plume-pro' ), [ 'status' => 409 ] );
	}

	/**
	 * A refusal that says which page it is about.
	 *
	 * @param array<string, mixed> $refusal From Pages.
	 * @param string               $title   Page title.
	 * @return array<string, mixed>
	 */
	private static function named( array $refusal, string $title ): array {
		/* translators: 1: page title, 2: what went wrong. */
		$refusal['message'] = \sprintf( \__( '%1$s: %2$s', 'plume-pro' ), $title, $refusal['message'] );

		return $refusal;
	}
}
