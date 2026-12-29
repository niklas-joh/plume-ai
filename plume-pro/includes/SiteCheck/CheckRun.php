<?php
/**
 * The check itself, run in short steps in the background.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteCheck;

use Plume\Pro\Runs\LongRun;
use Plume\Pro\Runs\RunContext;
use Plume\Pro\Runs\StepResult;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads the stored content, loads what only a visitor's copy shows, asks each address, asks the dead
 * ones again a minute later, and lists the pages without a search description. Each step does a few
 * seconds of it and keeps its place, so closing the screen changes nothing.
 *
 * @since NEXT_VERSION
 */
final class CheckRun implements LongRun {

	public const SKILL = 'site-check';

	private const SECONDS = 12;

	private const MAX_STEPS = 200;

	private const MAX_ADDRESSES = 2000;

	private const MAX_VISITED = 50;

	private const MAX_PATHS = 500;

	private const MAX_UNCHECKED = 100;

	/**
	 * How long a dead address waits before it is asked again.
	 */
	private const SECOND_LOOK = 60;

	/**
	 * The right the run needs, which is read again before every step.
	 *
	 * @since NEXT_VERSION
	 */
	public function capability(): string {
		return 'edit_others_pages';
	}

	/**
	 * A large site takes more steps than a skill that writes.
	 *
	 * @since NEXT_VERSION
	 */
	public function max_steps(): int {
		return self::MAX_STEPS;
	}

	/**
	 * Do one step.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param RunContext $context The run.
	 */
	public function step( RunContext $context ): StepResult {
		// Switched off or unlicensed since it started: nothing more is asked.
		if ( ! SiteCheck::enabled() || ! SiteCheck::licensed() ) {
			return StepResult::fail( 'switched_off' );
		}
		$state = $context->state();
		$phase = (string) ( $state['phase'] ?? 'prepare' );
		$work  = 'prepare' === $phase ? self::prepare() : CheckStore::work();
		$check = CheckStore::get();
		if ( null === $work || $check['token'] !== $context->trigger_ref() ) {
			return StepResult::fail( 'check_gone' );
		}
		// The month's own run also stops when it is switched off, or whoever it runs as may no longer run it.
		if ( $check['monthly'] && ( ! CheckSchedule::switches()['monthly'] || ! CheckSchedule::may_run( $context->user_id() ) ) ) {
			// Stopped on purpose, so the screen goes back to the last findings, not to a check that failed.
			if ( null !== $check['result'] ) {
				CheckStore::update( static fn( array $now ): array => [ 'run' => 0 ] + $now );
			}
			return StepResult::fail( 'switched_off' );
		}

		$until = microtime( true ) + self::SECONDS;
		$delay = 0;
		switch ( $phase ) {
			case 'prepare':
				$phase = 'read';
				break;
			case 'read':
				if ( self::read( $work, $until ) ) {
					$phase = 'visit';
				}
				break;
			case 'visit':
				if ( self::visit( $work, $until ) ) {
					$work['urls'] = array_keys( $work['addresses'] );
					$phase        = 'check';
				}
				break;
			case 'check':
				if ( self::check( $work, $until ) ) {
					$work['again'] = array_keys( array_filter( $work['dead'], static fn( string $why ): bool => 'local' !== $why ) );
					$phase         = 'again';
					$delay         = [] === $work['again'] ? 0 : self::SECOND_LOOK;
				}
				break;
			case 'again':
				if ( self::look_again( $work, $until ) ) {
					$work['fix'] = array_keys( $work['dead'] );
					$phase       = 'certain';
				}
				break;
			case 'certain':
				if ( self::certain( $work, $until ) ) {
					$status           = SiteCheck::description_status();
					$work['printed']  = (bool) $status['printed'];
					$work['searched'] = '0' !== (string) \get_option( 'blog_public' );
					$work['pages']    = $work['printed'] && $work['searched'] ? DescriptionReader::candidates() : [];
					$phase            = 'describe';
				}
				break;
			case 'describe':
				if ( self::describe( $work, $until ) ) {
					return self::finish( $work );
				}
				break;
			default:
				return StepResult::fail( 'check_gone' );
		}

		if ( ! CheckStore::save_work( $work ) || ! self::progress( $phase, $work ) ) {
			return StepResult::fail( 'state_not_saved' );
		}

		return StepResult::next( [ 'phase' => $phase ], $delay );
	}

	/**
	 * The working list at the start.
	 *
	 * @return array<string,mixed>
	 */
	private static function prepare(): array {
		$queue = Sources::queue();
		$work  = [
			'queue'        => array_slice( $queue, 0, Sources::MAX_TEXTS ),
			'addresses'    => [],
			'items'        => [],
			'visit'        => [ 0 ],
			'unvisited'    => [],
			'urls'         => [],
			'dead'         => [],
			'unknown'      => [],
			'certain'      => [],
			'binned'       => [],
			'again'        => [],
			'fix'          => [],
			'pages'        => [],
			'found'        => [],
			'visits'       => 0,
			'capped'       => count( $queue ) > Sources::MAX_TEXTS,
			'pages_capped' => false,
			'read_pages'   => 0,
			'read_posts'   => 0,
			'at'           => 0,
		];
		foreach ( Sources::menus_and_widgets() as $source ) {
			self::add( $work, $source['item'], $source['links'] );
		}

		return $work;
	}

	/**
	 * Take some links of one item into the list.
	 *
	 * @param array<string,mixed>            $work  The list.
	 * @param array<string,mixed>            $item  The item.
	 * @param array<int,array<string,mixed>> $links Its links.
	 */
	private static function add( array &$work, array $item, array $links ): void {
		foreach ( $links as $link ) {
			$url = (string) $link['url'];
			if ( ! isset( $work['addresses'][ $url ] ) && count( $work['addresses'] ) >= self::MAX_ADDRESSES ) {
				$work['capped'] = true;
				continue;
			}
			$work['items'][ $item['key'] ] = $item;

			$place = array_intersect_key( $link, array_flip( [ 'before', 'words', 'after', 'fix' ] ) );
			$kept  = $work['addresses'][ $url ][ $item['key'] ] ?? null;
			if ( null !== $kept ) {
				// One link of the two that cannot be taken off means the pair cannot be.
				$place = 'full' === $place['fix'] ? $kept : array_merge( $kept, [ 'fix' => $place['fix'] ] );
			}
			$work['addresses'][ $url ][ $item['key'] ] = $place;
		}
	}

	/**
	 * Read stored content until the time is up.
	 *
	 * @param array<string,mixed> $work  The list.
	 * @param float               $until When to stop.
	 * @return bool Whether all of it is read.
	 */
	private static function read( array &$work, float $until ): bool {
		$total = count( $work['queue'] );
		while ( $work['at'] < $total && microtime( true ) < $until ) {
			$post = \get_post( (int) $work['queue'][ $work['at']++ ] );
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$item = Sources::post_item( $post );
			if ( null === $item ) {
				continue;
			}
			if ( 'post' === $post->post_type ) {
				++$work['read_posts'];
			} elseif ( 'page' === $post->post_type ) {
				++$work['read_pages'];
			}
			if ( in_array( $post->post_type, [ 'page', 'post' ], true ) && Sources::built( $post->ID ) ) {
				if ( count( $work['visit'] ) <= self::MAX_VISITED ) {
					$work['visit'][] = $post->ID;
				} else {
					$work['capped'] = true;
				}
				continue;
			}
			self::add( $work, $item, LinkReader::links( $post->post_content, $item['url'] ) );
		}
		if ( $work['at'] < count( $work['queue'] ) ) {
			return false;
		}
		$work['queue'] = [];
		$work['at']    = 0;

		return true;
	}

	/**
	 * Load the front page and the builder pages, for links no stored content holds.
	 *
	 * @param array<string,mixed> $work  The list.
	 * @param float               $until When to stop.
	 * @return bool Whether all of them are looked at.
	 */
	private static function visit( array &$work, float $until ): bool {
		$total = count( $work['visit'] );
		while ( $work['at'] < $total && microtime( true ) < $until ) {
			$post_id = (int) $work['visit'][ $work['at']++ ];
			$item    = Sources::visited_item( $post_id );
			$html    = OwnPage::load( (string) $item['url'] );
			if ( null === $html ) {
				$work['unvisited'][] = $item['key'];
				continue;
			}
			// What stored content already explains is listed there, where it can be changed.
			$new = array_filter(
				LinkReader::page_links( $html, (string) $item['url'] ),
				static function ( array $link ) use ( $work, $item ): bool {
					$places = $work['addresses'][ $link['url'] ] ?? [];

					return [] === array_filter( array_keys( $places ), static fn( string $key ): bool => ! str_starts_with( $key, 'v_' ) || $key === $item['key'] );
				}
			);
			self::add( $work, $item, $new );
		}
		if ( $work['at'] < count( $work['visit'] ) ) {
			return false;
		}
		$work['at'] = 0;

		return true;
	}

	/**
	 * Ask each address.
	 *
	 * @param array<string,mixed> $work  The list.
	 * @param float               $until When to stop.
	 * @return bool Whether all are asked.
	 */
	private static function check( array &$work, float $until ): bool {
		$total = count( $work['urls'] );
		while ( $work['at'] < $total && microtime( true ) < $until ) {
			$url    = (string) $work['urls'][ $work['at']++ ];
			$answer = LinkChecker::check( $url );
			if ( LinkChecker::DEAD === $answer['verdict'] ) {
				$work['dead'][ $url ] = $answer['why'];
			} elseif ( LinkChecker::UNKNOWN === $answer['verdict'] ) {
				$work['unknown'][] = $url;
			}
		}
		if ( $work['at'] < count( $work['urls'] ) ) {
			return false;
		}
		$work['at'] = 0;

		return true;
	}

	/**
	 * Ask the dead ones again, and let off any that answer differently.
	 *
	 * @param array<string,mixed> $work  The list.
	 * @param float               $until When to stop.
	 * @return bool Whether all are asked again.
	 */
	private static function look_again( array &$work, float $until ): bool {
		$total = count( $work['again'] );
		while ( $work['at'] < $total && microtime( true ) < $until ) {
			$url    = (string) $work['again'][ $work['at']++ ];
			$answer = LinkChecker::check( $url );
			if ( LinkChecker::DEAD !== $answer['verdict'] ) {
				unset( $work['dead'][ $url ] );
				if ( LinkChecker::UNKNOWN === $answer['verdict'] ) {
					$work['unknown'][] = $url;
				}
			}
		}
		if ( $work['at'] < count( $work['again'] ) ) {
			return false;
		}
		$work['at'] = 0;

		return true;
	}

	/**
	 * Look for a certain fix for each dead address.
	 *
	 * @param array<string,mixed> $work  The list.
	 * @param float               $until When to stop.
	 * @return bool Whether all are looked at.
	 */
	private static function certain( array &$work, float $until ): bool {
		$paths = CheckStore::get()['paths'];
		$total = count( $work['fix'] );
		while ( $work['at'] < $total && microtime( true ) < $until ) {
			$url    = (string) $work['fix'][ $work['at']++ ];
			$binned = Certain::binned( $url );
			if ( $binned ) {
				$work['binned'][ $url ] = $binned;
				continue;
			}
			$new = Certain::find( $url, $paths );
			if ( '' !== $new ) {
				$work['certain'][ $url ] = $new;
			}
		}
		if ( $work['at'] < count( $work['fix'] ) ) {
			return false;
		}
		$work['at'] = 0;

		return true;
	}

	/**
	 * Look at each page that has no saved description.
	 *
	 * @param array<string,mixed> $work  The list.
	 * @param float               $until When to stop.
	 * @return bool Whether all are looked at.
	 */
	private static function describe( array &$work, float $until ): bool {
		$total = count( $work['pages'] );
		while ( $work['at'] < $total && $work['visits'] < DescriptionReader::MAX_VISITS && microtime( true ) < $until ) {
			$post_id = (int) $work['pages'][ $work['at']++ ];
			$lacks   = DescriptionReader::lacks( $post_id );
			if ( false === $lacks ) {
				continue;
			}
			++$work['visits'];
			if ( null === $lacks ) {
				$work['unvisited'][] = 'd_' . $post_id;
			} else {
				$work['found'][] = $post_id;
			}
		}

		if ( $work['visits'] >= DescriptionReader::MAX_VISITS && $work['at'] < count( $work['pages'] ) ) {
			$work['pages_capped'] = true;
		}

		return $work['at'] >= count( $work['pages'] ) || $work['visits'] >= DescriptionReader::MAX_VISITS;
	}

	/**
	 * Say how far the check is, for the screen.
	 *
	 * @param string              $phase The phase coming next.
	 * @param array<string,mixed> $work  The list.
	 */
	private static function progress( string $phase, array $work ): bool {
		$counted           = [
			'check'    => [ 'links', count( $work['urls'] ) ],
			'again'    => [ 'again', count( $work['again'] ) ],
			'describe' => [ 'pages', count( $work['pages'] ) ],
		];
		[ $stage, $total ] = $counted[ $phase ] ?? [ 'reading', 0 ];

		return ! \is_wp_error(
			CheckStore::update(
				static function ( array $check ) use ( $stage, $total, $work ): array {
					$check['progress'] = [
						'stage' => $stage,
						'done'  => min( $work['at'], $total ),
						'total' => $total,
					];

					return $check;
				}
			)
		);
	}

	/**
	 * Keep what was found.
	 *
	 * @param array<string,mixed> $work The list.
	 */
	private static function finish( array $work ): StepResult {
		$before = CheckStore::get()['result'];
		$rows   = self::rows( $work );
		$pages  = self::page_entries( $work, $before['pages'] ?? [] );

		// A page that could not be loaded says nothing: what was known about it stays.
		foreach ( $before['rows'] ?? [] as $old ) {
			if ( in_array( $old['item']['key'], $work['unvisited'], true ) && ! in_array( $old['key'], array_column( $rows, 'key' ), true ) ) {
				$rows[] = $old;
			}
		}

		$unknown   = array_unique( $work['unknown'] );
		$unchecked = [];
		foreach ( array_slice( $unknown, 0, self::MAX_UNCHECKED ) as $url ) {
			$items = [];
			foreach ( array_keys( $work['addresses'][ $url ] ) as $key ) {
				$items[] = array_intersect_key( $work['items'][ $key ], array_flip( [ 'kind', 'id', 'rank', 'title' ] ) );
			}
			$unchecked[] = [
				'url'   => $url,
				'items' => $items,
			];
		}
		$counts = [
			'pages' => $work['read_pages'],
			'posts' => $work['read_posts'],
			'links' => count( $work['urls'] ),
		];
		$result = [
			'checked'      => time(),
			'rows'         => $rows,
			'pages'        => $pages,
			'counts'       => $counts,
			'unchecked'    => $unchecked,
			'unlisted'     => count( $unknown ) > self::MAX_UNCHECKED,
			'capped'       => $work['capped'],
			'pages_capped' => $work['pages_capped'],
			'outside'      => LinkChecker::can_ask_outside(),
		];

		$paths = [];
		foreach ( \get_posts(
			[
				'post_type'        => [ 'page', 'post' ],
				'post_status'      => 'publish',
				'numberposts'      => self::MAX_PATHS,
				'orderby'          => 'type',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams.SuppressFilters_suppress_filters -- Every language.
			]
		) as $post_id ) {
			$paths[ (int) $post_id ] = (string) \wp_parse_url( (string) \get_permalink( (int) $post_id ), PHP_URL_PATH );
		}

		$saved = CheckStore::update(
			static function ( array $check ) use ( $result, $paths ): array {
				// A description written, or being written, while this was put together stays.
				foreach ( $check['result']['pages'] ?? [] as $post_id => $now ) {
					if ( ! isset( $result['pages'][ $post_id ] ) ) {
						continue;
					}
					$result['pages'][ $post_id ]['claim'] = $now['claim'];
					if ( '' !== $now['draft'] && $result['pages'][ $post_id ]['hash'] === $now['hash'] ) {
						$result['pages'][ $post_id ]['draft'] = $now['draft'];
					}
				}
				$check['result']   = $result;
				$check['paths']    = $paths;
				$check['progress'] = [];

				return $check;
			}
		);
		if ( \is_wp_error( $saved ) ) {
			return StepResult::fail( 'state_not_saved' );
		}
		CheckStore::save_work( null );
		if ( $saved['monthly'] ) {
			CheckNews::collect( $before );
		}

		$found = count( $rows ) + count( $pages );

		return StepResult::done(
			sprintf(
				/* translators: 1: number of pages, 2: number of posts, 3: number of links, 4: number of things found. */
				\__( 'Pages looked at: %1$d. Posts: %2$d. Links: %3$d. Things to put right: %4$d.', 'plume-pro' ),
				$counts['pages'],
				$counts['posts'],
				$counts['links'],
				$found
			)
		);
	}

	/**
	 * One finding for each dead address in each place: home, pages, menus and footer first, then posts,
	 * newest first.
	 *
	 * @param array<string,mixed> $work The list.
	 * @return array<int,array<string,mixed>>
	 */
	private static function rows( array $work ): array {
		$rows = [];
		foreach ( $work['dead'] as $url => $why ) {
			foreach ( $work['addresses'][ $url ] as $item_key => $place ) {
				$rows[] = [
					'key'     => md5( $item_key . '|' . $url ),
					'url'     => (string) $url,
					'why'     => $why,
					'item'    => $work['items'][ $item_key ],
					'certain' => 'open' === $place['fix'] ? '' : (string) ( $work['certain'][ $url ] ?? '' ),
					'binned'  => (int) ( $work['binned'][ $url ] ?? 0 ),
				] + $place;
			}
		}
		usort(
			$rows,
			static fn( array $a, array $b ): int => [ $a['item']['rank'], $b['item']['date'] ] <=> [ $b['item']['rank'], $a['item']['date'] ]
		);

		return $rows;
	}

	/**
	 * What a written description depends on: the page's words and its title.
	 *
	 * @since NEXT_VERSION
	 *
	 * @param \WP_Post $post The page.
	 */
	public static function hash( \WP_Post $post ): string {
		return md5( $post->post_content . '|' . $post->post_title );
	}

	/**
	 * The pages without a description, keeping any text written for them and not yet saved.
	 *
	 * @param array<string,mixed>            $work   The list.
	 * @param array<int,array<string,mixed>> $before The entries of the last check.
	 * @return array<int,array<string,mixed>> By post id.
	 */
	private static function page_entries( array $work, array $before ): array {
		$entries = [];
		foreach ( $work['pages'] as $post_id ) {
			$post_id = (int) $post_id;
			if ( in_array( 'd_' . $post_id, $work['unvisited'], true ) && isset( $before[ $post_id ] ) ) {
				$entries[ $post_id ] = $before[ $post_id ];
				continue;
			}
			$post = in_array( $post_id, $work['found'], true ) ? \get_post( $post_id ) : null;
			if ( ! $post instanceof \WP_Post ) {
				continue;
			}
			$hash  = self::hash( $post );
			$old   = $before[ $post_id ] ?? [];
			$draft = (string) ( ( $old['hash'] ?? '' ) === $hash ? ( $old['draft'] ?? '' ) : '' );

			$entries[ $post_id ] = [
				'id'       => $post_id,
				'title'    => \wp_strip_all_tags( $post->post_title ),
				'url'      => (string) \get_permalink( $post ),
				'edit'     => (string) \get_edit_post_link( $post_id, 'raw' ),
				'front'    => Sources::front_id() === $post_id,
				'hash'     => $hash,
				'draft'    => $draft,
				// Somebody's own summary of the page is a better start than an empty field.
				'excerpt'  => \wp_strip_all_tags( $post->post_excerpt ),
				'readable' => DescriptionReader::readable( $post ),
				'claim'    => 0,
			];
		}

		return $entries;
	}
}
