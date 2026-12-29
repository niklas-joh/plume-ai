<?php
/**
 * What the screen shows one person.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Extension\Content;
use Plume\Pro\Runs\RunStore;
use Plume\Pro\SiteWords\Changes;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The findings are kept for the site and cut down here to what this person may change.
 *
 * @since NEXT_VERSION
 */
final class CheckView {

	private const RUNNING = [ RunStore::QUEUED, RunStore::RUNNING ];

	/**
	 * Whether a check is under way.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $check As CheckStore::get() gives it.
	 */
	public static function running( array $check ): bool {
		if ( ! $check['run'] ) {
			return false;
		}
		$run = ( new RunStore() )->get( $check['run'] );

		return null !== $run && in_array( $run['status'], self::RUNNING, true );
	}

	/**
	 * Whether this person may change this item.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $item The item.
	 */
	public static function may_change( array $item ): bool {
		if ( 'post' === $item['kind'] ) {
			return \current_user_can( 'edit_post', $item['id'] );
		}
		// A page a builder draws is the person's to open when they may edit that page.
		if ( 'view' === $item['kind'] ) {
			return ! $item['id'] || \current_user_can( 'edit_post', $item['id'] );
		}

		return \current_user_can( 'edit_theme_options' );
	}

	/**
	 * The findings this person still has to decide about.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $check As CheckStore::get() gives it.
	 * @return array{rows: array<int,array<string,mixed>>, pages: array<int,array<string,mixed>>, footer: bool}
	 *               `footer` says something was found that only an administrator may change.
	 */
	public static function open( array $check ): array {
		$result = $check['result'];
		$fixed  = array_fill_keys( array_column( self::done( $check ), 'key' ), true );
		$rows   = [];
		$pages  = [];
		$footer = false;

		foreach ( $result['rows'] ?? [] as $row ) {
			if ( isset( $fixed[ $row['key'] ] ) || isset( $check['left'][ $row['key'] ] ) ) {
				continue;
			}
			if ( ! self::may_change( $row['item'] ) ) {
				$footer = $footer || 'post' !== $row['item']['kind'] || 3 !== $row['item']['rank'];
				continue;
			}
			$rows[] = $row;
		}
		foreach ( $result['pages'] ?? [] as $post_id => $page ) {
			$key = 'd_' . $post_id;
			if ( ! isset( $fixed[ $key ] ) && ! isset( $check['left'][ $key ] ) && \current_user_can( 'edit_post', $post_id ) ) {
				$pages[ $post_id ] = $page;
			}
		}

		return [
			'rows'   => $rows,
			'pages'  => $pages,
			'footer' => $footer && ! \current_user_can( 'edit_theme_options' ),
		];
	}

	/**
	 * What has been changed from this check and not put back.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $check As CheckStore::get() gives it.
	 * @return array<int,array<string,mixed>> One per finding, with the record's `key`, `title`, `what` and `status`.
	 */
	public static function done( array $check ): array {
		$done = [];
		foreach ( self::records() as $record ) {
			// A link an earlier check fixed and this one found again has come back since.
			if ( $record['review'] !== $check['token'] ) {
				continue;
			}
			foreach ( $record['entries'] as $entry ) {
				if ( 'done' !== $entry['status'] && 'trying' !== $entry['status'] ) {
					continue;
				}
				foreach ( $entry['places'] as $key ) {
					$done[] = [
						'key'   => $key,
						'title' => $entry['title'],
						'what'  => 'seo' === $entry['kind'] ? 'description' : 'link',
					];
				}
			}
		}

		return $done;
	}

	/**
	 * The records that are still in effect: those of the last check anything was changed from. This is
	 * what "Put everything back" puts back, also while a newer check runs.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array<int,array<string,mixed>> Oldest first.
	 */
	public static function records(): array {
		$since = time() - CheckStore::KEEP_DAYS * DAY_IN_SECONDS;

		$live = array_filter(
			CheckStore::records(),
			static fn( array $record ): bool => (int) $record['created'] >= $since
				&& [] !== array_intersect( array_column( $record['entries'], 'status' ), [ 'waiting', 'trying', 'done', 'held' ] )
		);
		$last = end( $live );

		return false === $last ? [] : array_values( array_filter( $live, static fn( array $record ): bool => $record['review'] === $last['review'] ) );
	}

	/**
	 * Everything the screen needs.
	 *
	 * @since NEXT_VERSION
	 *
	 * @return array<string,mixed>
	 */
	public static function state(): array {
		$check   = CheckStore::get();
		$running = self::running( $check );
		$result  = $check['result'];
		$status  = 'none';
		if ( $running ) {
			$status = 'running';
		} elseif ( $check['run'] && ( null === $result || (int) $result['checked'] < $check['started'] ) ) {
			$status = 'failed';
		} elseif ( null !== $result ) {
			$status = 'ready';
		}

		$view = [
			'status'   => $status,
			'progress' => $running ? $check['progress'] : [],
			'blocked'  => SiteCheck::blocked(),
			'readOnly' => SiteCheck::read_only(),
			'changed'  => self::changed( $check ),
			'chat'     => \admin_url( 'admin.php?page=plume' ),
			'site'     => \wp_specialchars_decode( (string) \get_bloginfo( 'name' ), ENT_QUOTES ),
		];
		if ( 'ready' === $status ) {
			CheckSchedule::first_shown( $check );
		}
		// Every month and Email me, for administrators.
		if ( SiteCheck::enabled() && \current_user_can( 'manage_options' ) ) {
			$view['switches'] = CheckSchedule::view();
		}
		if ( 'ready' !== $status ) {
			return $view;
		}

		$open        = self::open( $check );
		$description = SiteCheck::description_status();
		$writes      = '' === $description['off'];
		$pages       = [];
		foreach ( $open['pages'] as $page ) {
			unset( $page['claim'], $page['hash'] );
			// The title saved for search engines is what the preview should show, where one is saved as plain text.
			$title          = (string) ( Content::seo( (int) $page['id'] )['meta_title'] ?? '' );
			$page['search'] = preg_match( '/%%?[a-z][a-z0-9_()-]*%%?/i', $title ) ? '' : $title;
			$pages[]        = $page;
		}

		return $view + [
			'checked'     => (int) $result['checked'],
			'links'       => array_map( [ self::class, 'row' ], $open['rows'] ),
			'pages'       => $pages,
			'footer'      => $open['footer'],
			'counts'      => $result['counts'],
			'unchecked'   => self::unchecked( $result['unchecked'] ),
			'unlisted'    => (bool) ( $result['unlisted'] ?? false ),
			'capped'      => $result['capped'],
			'pagesCapped' => (bool) ( $result['pages_capped'] ?? false ),
			'outside'     => $result['outside'],
			'hidden'      => '0' === (string) \get_option( 'blog_public' ) ? \admin_url( 'options-reading.php' ) : '',
			// Nothing would print a saved description, so none is listed, and this leads to the setting.
			'unprinted'   => $description['printed'] || ! \current_user_can( 'manage_options' ) ? '' : \admin_url( 'admin.php?page=plume-settings' ),
			'printed'     => (bool) $description['printed'],
			'write'       => $writes,
			'connected'   => ! $writes || Content::write_ready(),
			'credits'     => (int) $description['credits'],
			'settingsUrl' => \current_user_can( 'manage_options' ) ? \admin_url( 'admin.php?page=plume-settings' ) : '',
		];
	}

	/**
	 * The addresses that could not be checked, on items this person may change.
	 *
	 * @param array<int,array<string,mixed>> $all As the check kept them.
	 * @return array<int,array{url: string, title: string}>
	 */
	private static function unchecked( array $all ): array {
		$mine = [];
		foreach ( $all as $one ) {
			foreach ( $one['items'] as $item ) {
				if ( self::may_change( $item ) ) {
					$mine[] = [
						'url'   => $one['url'],
						'title' => $item['title'],
					];
					break;
				}
			}
		}

		return $mine;
	}

	/**
	 * What was changed, for the screen and for "Put everything back".
	 *
	 * @param array<string,mixed> $check As CheckStore::get() gives it.
	 * @return array{items: array<int,array<string,mixed>>, back: bool, more: bool, footer: bool}
	 *               Each item's `current` marks whether it was changed from the check on screen. `footer` says
	 *               a change there is not this person's to see or put back.
	 */
	private static function changed( array $check ): array {
		$items   = [];
		$more    = false;
		$footer  = false;
		$records = CheckStore::records();
		$last    = end( $records );
		foreach ( $records as $record ) {
			if ( $record['review'] !== $last['review'] ) {
				continue;
			}
			$more = $more || Changes::half_done( $record );
			foreach ( $record['entries'] as $entry ) {
				if ( ! in_array( $entry['status'], [ 'done', 'edited', 'held', 'back', 'skipped' ], true ) ) {
					continue;
				}
				// Somebody else's change to a footer or another author's page is not named.
				$kind = 'widget' === $entry['kind'] ? 'widget' : 'post';
				// A page deleted since is still listed, so what could not be put back is never silent.
				if ( ( 'widget' === $kind || \get_post( (int) $entry['id'] ) ) && ! self::may_change(
					[
						'kind' => $kind,
						'id'   => (int) $entry['id'],
					]
				) ) {
					$footer = $footer || 'widget' === $kind;
					continue;
				}
				$items[] = [
					'title'   => $entry['title'],
					'url'     => $entry['url'],
					'what'    => 'seo' === $entry['kind'] ? 'description' : 'link',
					'count'   => count( $entry['places'] ),
					'status'  => $entry['status'],
					'reason'  => $entry['reason'],
					'current' => $record['review'] === $check['token'],
				];
			}
		}

		return [
			'items'  => $items,
			'back'   => [] !== self::records(),
			'more'   => $more,
			'footer' => $footer,
		];
	}

	/**
	 * One finding as the screen gets it.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param array<string,mixed> $row The finding.
	 * @return array<string,mixed>
	 */
	public static function row( array $row ): array {
		$item = $row['item'];

		return [
			'key'     => $row['key'],
			'address' => $row['url'],
			'why'     => $row['why'],
			'title'   => $item['title'],
			'note'    => $item['note'],
			'url'     => $item['url'],
			'edit'    => $item['edit'],
			'old'     => 'post' === $item['kind'] && 3 === $item['rank'] && $item['date'] < time() - 2 * YEAR_IN_SECONDS,
			'before'  => $row['before'],
			'words'   => $row['words'],
			'after'   => $row['after'],
			'fix'     => $row['fix'],
			'certain' => '' === $row['certain'] ? null : [
				'address' => $row['certain'],
				'title'   => self::name_of( $row['certain'] ),
			],
			'binned'  => $row['binned'] ? \get_edit_post_link( $row['binned'], 'raw' ) ?? \admin_url( 'edit.php?post_status=trash&post_type=' . \get_post_type( $row['binned'] ) ) : '',
		];
	}

	/**
	 * What to call a new address: the page's title, or the address itself.
	 *
	 * @param string $url The address.
	 */
	private static function name_of( string $url ): string {
		$post_id = Address::is_own( $url ) ? \url_to_postid( $url ) : 0;

		return $post_id ? \wp_strip_all_tags( (string) \get_the_title( $post_id ) ) : $url;
	}
}
