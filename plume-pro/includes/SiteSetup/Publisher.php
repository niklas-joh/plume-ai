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
 * Puts it all back, where nobody has changed it since.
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
				if ( $record && ! empty( $record['undoing'] ) ) {
					return new WP_Error( 'plume_setup_undoing', \__( 'These pages are being put back. Finish that, or start again.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( $record && $record['done'] ) {
					// The request that published may have died before the set-up was told.
					self::finish( $setup );

					return [ 'refusal' => null ];
				}
				if ( PageWriter::writing( $setup ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'A page is still being written.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				// Said once, as it is about no page in particular.
				$off = Pages::publish_refusal();
				if ( null !== $off ) {
					return [ 'refusal' => SiteSetup::with_url( $off ) ];
				}
				$names = $record ? $record['order'] : Drafts::names( $setup );
				// The way back holds one set of pages. Writing another over it would lose what was there.
				$earlier = $record ? null : SetupStore::read_record();
				if ( $earlier && ( 'existing' === $setup['kind'] || \array_filter( $earlier['pages'], [ Drafts::class, 'replaces' ] ) ) ) {
					return [ 'refusal' => SiteSetup::with_url( SiteSetup::one_at_a_time() ) ];
				}
				if ( ! $record && ( ! $names || Drafts::fingerprint( $setup ) !== $setup['drawn'] ) ) {
					return self::redraw( $setup );
				}

				$versions = [];
				$checked  = self::check( $setup, $names, (array) $asked['hashes'], ! empty( $asked['gaps_seen'] ), $versions );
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
				$fresh  = null === $record;
				$record = self::intend( $setup, $names, $record, $versions );
				SetupStore::save_record( $record );
				// Nothing is written over a page unless what was there has been read back from storage.
				if ( $fresh && \array_column( $record['pages'], 'before' ) !== \array_column( (array) ( SetupStore::read_record()['pages'] ?? [] ), 'before' ) ) {
					SetupStore::delete_record();
					if ( $earlier ) {
						SetupStore::save_record( $earlier );
					}

					return [
						'refusal' => SiteSetup::with_url(
							[
								'code'    => 'no_way_back',
								'message' => \__( 'The way back could not be kept, so nothing was changed.', 'plume-pro' ),
							]
						),
					];
				}
				SetupStore::save( $setup );

				$refusal = self::carry_out( $setup, $record );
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
	 * Whether the person may take Sample Page offline. Where a classic menu links to it, the link
	 * has to go too, or visitors would meet an error, and that takes the right to change menus.
	 *
	 * @since NEXT_VERSION
	 * @param int $page_id Sample Page.
	 * @return bool
	 */
	public static function may_take_offline( int $page_id ): bool {
		return \current_user_can( 'edit_post', $page_id )
			&& ( \current_user_can( 'edit_theme_options' ) || ! SiteMenu::links_to( $page_id ) );
	}

	/**
	 * Whether the person holds every right needed to put back what the record holds. Half a put
	 * back is worse than none: a front page left pointing at a draft shows visitors an error.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $record Put back record.
	 * @return bool
	 */
	public static function may_undo( array $record ): bool {
		if ( ! SiteSetup::may_use()
			|| ( null !== $record['front']['before'] && ! \current_user_can( 'manage_options' ) )
			|| ( ( $record['menus'] || ! empty( $record['sample']['items'] ) ) && ! \current_user_can( 'edit_theme_options' ) )
		) {
			return false;
		}
		$posts = array_column( $record['pages'], 'id' );
		if ( $record['sample']['done'] ) {
			$posts[] = $record['sample']['id'];
		}
		foreach ( $posts as $id ) {
			if ( \get_post( $id ) && ! \current_user_can( 'edit_post', $id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Put back what publishing changed: the front page first, then the menu, Sample Page and the
	 * pages, which become drafts again and are never deleted. What somebody has changed since is
	 * left as it is and named. Can be pressed again, also after it stopped halfway.
	 *
	 * What the person changed or published themselves stays as it is on purpose: it is named on this
	 * and every later press, and no longer counts as waiting to be put back. The record goes when
	 * nothing else is left, and a finished set-up with it. Until then it keeps the list, for coming
	 * back to.
	 *
	 * @since NEXT_VERSION
	 * @param int|null $version Version of the set-up the person saw, null where there is none.
	 * @param bool     $trash   Move the drafts that are still as they were built to the bin, so that
	 *                          their addresses are free again.
	 * @return array{refusal: null, left: array<int, array{title: string, reason: string, url: string}>, trashed: string[], kept: string[]}|WP_Error
	 *         A WP_Error (`plume_setup_none`, `plume_setup_forbidden`, `plume_setup_stale`,
	 *         `plume_setup_busy`) means nothing was changed.
	 */
	public static function undo( ?int $version = null, bool $trash = false ): array|WP_Error {
		return SetupStore::locked(
			static function () use ( $version, $trash ): array|WP_Error {
				$record = SetupStore::read_record();
				if ( null === $record ) {
					return new WP_Error( 'plume_setup_none', \__( 'There is nothing to put back.', 'plume-pro' ), [ 'status' => 404 ] );
				}
				if ( ! self::may_undo( $record ) ) {
					return new WP_Error( 'plume_setup_forbidden', \__( 'An administrator can put everything back.', 'plume-pro' ), [ 'status' => 403 ] );
				}
				$setup = SetupStore::read();
				$ours  = null !== $setup && $setup['id'] === $record['setup'];
				if ( null !== $setup && null !== $version && (int) $setup['version'] !== $version ) {
					return SetupStore::stale();
				}
				PageWriter::cancel();
				// Noted now: a page that is put back leaves the record.
				$made = $trash ? self::made( $record, $ours ? $setup['pages'] : [] ) : [];
				// Links WordPress added by itself may not be noted yet, where publishing stopped halfway.
				// Once it got through, or was put back once, a link found now is the person's.
				foreach ( $record['done'] || ! empty( $record['undoing'] ) ? [] : SiteMenu::auto_menus() as $menu ) {
					self::classic_links( $record, $menu, false );
				}
				// From here on publishing cannot go on where it stopped.
				$record['undoing'] = true;
				SetupStore::save_record( $record );

				$failed         = array_merge(
					self::undo_front( $record ),
					self::undo_menus( $record ),
					self::undo_sample( $record ),
					self::undo_pages( $record )
				);
				$left           = array_merge( $record['kept'], $failed );
				$record['left'] = $left;
				// What is still published stays where it is.
				$drafts = Drafts::trash( array_filter( $made, static fn( array $page ): bool => 'draft' === \get_post_status( $page['post_id'] ) ) );

				if ( ! $record['pages'] && ! $record['menus'] && null === $record['front']['before'] && ! $record['sample']['id'] ) {
					SetupStore::delete_record();
					if ( $ours && 'live' === $setup['step'] ) {
						SetupStore::delete();
						$ours = false;
					}
				} else {
					SetupStore::save_record( $record );
				}
				if ( $ours ) {
					// A binned page gets a new draft from its kept words.
					foreach ( $setup['pages'] as $name => $page ) {
						if ( isset( $drafts['trashed'][ $page['post_id'] ] ) ) {
							$setup['pages'][ $name ] = Drafts::without( $page );
						}
					}
					++$setup['version'];
					SetupStore::save( $setup );
				}

				return [
					'refusal' => null,
					'left'    => $left,
				] + array_map( 'array_values', $drafts );
			}
		);
	}

	/**
	 * The pages Plume made, as Drafts::trash() takes them.
	 *
	 * @param array<string, mixed>                $record Record.
	 * @param array<string, array<string, mixed>> $pages  Pages of the set-up, where it is the record's.
	 * @return array<int, array<string, mixed>>
	 */
	private static function made( array $record, array $pages ): array {
		$made = [];
		foreach ( $record['pages'] as $page ) {
			// Not one publishing never got to, nor one the person published themselves.
			if ( ! Drafts::replaces( $page ) && '' !== $page['hash'] && empty( $page['theirs'] ) ) {
				$made[ $page['id'] ] = [ 'post_id' => $page['id'] ] + $page;
			}
		}
		foreach ( $pages as $page ) {
			if ( $page['post_id'] ) {
				$made[ $page['post_id'] ] = $page;
			}
		}

		return $made;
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
	 * Whether the new homepage can be shown in front, and whether that is ticked. `for_admin` says
	 * that it could be, but not by this person.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return array{offer: bool, ticked: bool, warning: string, for_admin: bool}
	 */
	public static function front( array $setup ): array {
		$possible = ! self::theme_owns_front();
		// On a site with pages only a new Home can be put in front: a new version of it is there already.
		if ( $possible && 'existing' === ( $setup['kind'] ?? '' ) ) {
			$possible = (bool) \array_filter(
				$setup['pages'],
				static fn( array $page ): bool => 'home' === $page['kind'] && ! Drafts::replaces( $page ) && Drafts::wanted( $setup, $page )
			);
		}
		$offer = $possible && \current_user_can( 'manage_options' );
		$posts = self::has_posts();

		return [
			'offer'     => $offer,
			// On a site with pages a new Home is only there to take the place of the latest posts,
			// and is ticked by hand.
			'ticked'    => $offer && ( $setup['front'] ?? ( 'page' !== \get_option( 'show_on_front' ) && ( ! $posts || 'existing' === ( $setup['kind'] ?? '' ) ) ) ),
			'warning'   => $offer && $posts ? \__( 'Your latest posts will no longer be on your front page.', 'plume-pro' ) : '',
			'for_admin' => $possible && ! $offer,
		];
	}

	/**
	 * Whether the new pages are to be added to the menu: as the person ticked it. Where they have
	 * not, not on a site in several languages, as one menu may serve them all.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return bool
	 */
	public static function menu_ticked( array $setup ): bool {
		return (bool) ( $setup['menu'] ?? ! ( 'existing' === ( $setup['kind'] ?? '' ) && null !== SiteReader::main_language() ) );
	}

	/**
	 * Check everything before anything is changed.
	 *
	 * @param array<string, mixed>  $setup     Set-up.
	 * @param string[]              $names     Pages.
	 * @param array<string, string> $hashes    What the person saw.
	 * @param bool                  $gaps_seen Whether they have seen the gaps.
	 * @param array<string, mixed>  $versions  Filled with what Pages::may_replace() answers for each new
	 *                                         version, on the first press.
	 * @return WP_Error|array<string, mixed>|null A WP_Error for the screen, a refusal from Pages, or null.
	 */
	private static function check( array $setup, array $names, array $hashes, bool $gaps_seen, array &$versions ): WP_Error|array|null {
		$pending    = [];
		$changed    = [];
		$gaps       = [];
		$unfinished = [];
		$begun      = SetupStore::publishing( $setup );
		$seen       = $begun ? ( SetupStore::read_record()['pages'] ?? [] ) : [];
		foreach ( $names as $name ) {
			$page = $setup['pages'][ $name ];
			// Publishing that was cut off is finished by replace(), which knows a page it half changed.
			if ( Drafts::replaces( $page ) ) {
				if ( $begun ) {
					$entry = $seen[ $name ] ?? null;
					// Not started yet, so it may still go live only as the person saw it.
					$may = $entry && ! $entry['begun'] && ! $entry['published'] ? PagePublisher::check( $setup, $name ) : [];
					if ( isset( $may['hash'] ) && $may['hash'] !== $entry['hash'] ) {
						return Drafts::named(
							[
								'code'    => 'changed',
								'message' => \__( 'Put everything back, then publish again.', 'plume-pro' ),
							],
							Drafts::title( $page )
						);
					}
					continue;
				}
				$may = PagePublisher::check( $setup, $name );
				if ( 'gaps' === ( $may['code'] ?? '' ) ) {
					$unfinished[] = Drafts::title( $page );
				} elseif ( 'changed' === ( $may['code'] ?? '' ) || ( ! isset( $may['code'] ) && ( $hashes[ $name ] ?? '' ) !== $may['hash'] ) ) {
					$changed[] = Drafts::title( $page );
				} elseif ( isset( $may['code'] ) ) {
					// Plume AI speaks of one page. Here none has been published yet.
					if ( 'unsaved' === $may['code'] ) {
						$may['message'] = \__( 'This page has changes that are not saved yet, so nothing was published yet.', 'plume-pro' );
					}

					return Drafts::named( $may, Drafts::title( $page ) );
				} else {
					$versions[ $name ] = $may;
				}
				continue;
			}
			// Once publishing has begun no draft can be made again, so say which page and why.
			$gone = $begun ? PagePublisher::gone( (int) $page['post_id'], Drafts::title( $page ) ) : null;
			if ( $gone ) {
				return $gone;
			}
			$post = Drafts::post( $page );
			// Live already: by an earlier press, or because the person published it themselves.
			if ( $post && 'publish' === $post->post_status ) {
				continue;
			}
			if ( null === $post || md5( $post->post_content ) !== ( $hashes[ $name ] ?? '' ) ) {
				$changed[] = Drafts::title( $page );
				continue;
			}
			$pending[ $name ] = $page;
			if ( self::gaps( $page ) ) {
				$gaps[] = Drafts::title( $page );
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
		// A new version never goes over a page with a detail missing: visitors read that page today.
		if ( $unfinished ) {
			return new WP_Error(
				'plume_setup_gaps',
				\__( 'Some new versions still miss details. Fill them in, or leave those pages as they are.', 'plume-pro' ),
				[
					'status' => 409,
					'names'  => $unfinished,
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
				if ( 'not_a_draft' === $refusal['code'] ) {
					$refusal['message'] = \__( 'Set it back to draft, without a password or a date ahead, then publish again.', 'plume-pro' );
				}

				return Drafts::named( $refusal, Drafts::title( $page ) );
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
		$paths = Drafts::paths( $setup, $names );
		foreach ( $names as $name ) {
			if ( Drafts::replaces( $setup['pages'][ $name ] ) || 'draft' !== \get_post_status( $setup['pages'][ $name ]['post_id'] ) ) {
				continue;
			}
			$refusal = Drafts::relink( $setup, $name, $paths );
			if ( null !== $refusal ) {
				return $refusal;
			}
		}

		return null;
	}

	/**
	 * The record of what is about to be done. What an earlier press recorded stays as it was.
	 *
	 * @param array<string, mixed>      $setup  Set-up.
	 * @param string[]                  $names  Pages in the order of the site.
	 * @param array<string, mixed>|null $record   From an earlier press.
	 * @param array<string, mixed>      $versions From check().
	 * @return array<string, mixed>
	 */
	private static function intend( array $setup, array $names, ?array $record, array $versions ): array {
		if ( null === $record ) {
			$record = [
				'setup'  => $setup['id'],
				'kind'   => $setup['kind'],
				'user'   => (int) $setup['user'],
				'done'   => false,
				'at'     => 0,
				'hidden' => false,
				'order'  => $names,
				// What putting back leaves because it is the person's own.
				'kept'   => [],
				'home'   => '',
				'pages'  => [],
				'front'  => [
					'before' => null,
					'done'   => false,
				],
				'menus'  => [],
				'sample' => [
					'id'    => SiteSetup::sample_page_id(),
					'done'  => false,
					'items' => [],
				],
			];
			foreach ( $names as $name ) {
				$page                     = $setup['pages'][ $name ];
				$record['pages'][ $name ] = [
					'id'        => (int) ( Drafts::replaces( $page ) ? $page['from'] : $page['post_id'] ),
					'mode'      => $page['mode'],
					'home'      => 'home' === $page['kind'],
					'before'    => $versions[ $name ]['before'] ?? null,
					// Whether a change to it was ever started. Without one there is nothing to put back.
					'begun'     => false,
					'title'     => Drafts::title( $page ),
					'hash'      => $versions[ $name ]['hash'] ?? '',
					'published' => false,
				];
				// A new version of the homepage is in front already.
				if ( 'home' === $page['kind'] && ! Drafts::replaces( $page ) ) {
					$record['home'] = $name;
				}
			}
		}
		// Asked nothing this time: the default would by now follow from what was already changed.
		$record['front']['do']  = null === $setup['front'] && isset( $record['front']['do'] ) ? $record['front']['do'] : self::front( $setup )['ticked'];
		$record['menu_do']      = self::menu_ticked( $setup );
		$record['sample']['do'] = (bool) ( $setup['sample_page'] ?? true );

		return $record;
	}

	/**
	 * The pages in the order they are changed: the new ones, so that no page links to one that is
	 * not there, then the new versions, and the homepage last. Contact goes first.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return string[] Names.
	 */
	private static function order( array $record ): array {
		$names = array_reverse( $record['order'] );
		$rank  = static function ( string $name ) use ( $record ): int {
			$page = $record['pages'][ $name ] ?? [];

			return ( $page['home'] ?? $name === $record['home'] ) ? 2 : (int) Drafts::replaces( $page );
		};
		usort( $names, static fn( string $a, string $b ): int => $rank( $a ) <=> $rank( $b ) );

		return $names;
	}

	/**
	 * Make the changes the record holds: pages, front page, menu, Sample Page.
	 *
	 * @param array<string, mixed> $setup  Set-up, with the sections of the new versions.
	 * @param array<string, mixed> $record Record, saved as it goes.
	 * @return array<string, mixed>|null The first refusal.
	 */
	private static function carry_out( array $setup, array &$record ): ?array {
		foreach ( self::order( $record ) as $name ) {
			$page = $record['pages'][ $name ];
			// Live already, which here does not mean done.
			if ( Drafts::replaces( $page ) ) {
				$refusal = self::replace( $setup, $name, $record );
				if ( null !== $refusal ) {
					return $refusal;
				}
				continue;
			}
			$post = \get_post( $page['id'] );
			// One put in the bin since and restored is a draft again, and goes live once more.
			if ( $page['published'] && 'publish' === ( $post->post_status ?? '' ) ) {
				continue;
			}
			if ( null === $post || 'publish' !== $post->post_status ) {
				$record['pages'][ $name ]['hash'] = md5( (string) ( $post->post_content ?? '' ) );
				SetupStore::save_record( $record );
				$got = Pages::publish( $page['id'] );
				if ( isset( $got['code'] ) ) {
					$record['pages'][ $name ]['hash'] = '';
					SetupStore::save_record( $record );

					return Drafts::named( $got, $page['title'] );
				}
			} elseif ( '' === $page['hash'] ) {
				// Live without Plume ever trying: the person published it, and it stays theirs.
				$record['pages'][ $name ]['theirs'] = true;
			}
			$record['pages'][ $name ]['published'] = true;
			SetupStore::save_record( $record );
		}

		self::set_front( $record );
		$refusal = self::set_menu( $record );

		return self::put_sample_aside( $record ) ?? $refusal;
	}

	/**
	 * Write one new version over its page, noting it before and after.
	 *
	 * @param array<string, mixed> $setup  Set-up.
	 * @param string               $name   Page.
	 * @param array<string, mixed> $record Record, saved as it goes.
	 * @return array<string, mixed>|null A refusal that names the page.
	 */
	private static function replace( array $setup, string $name, array &$record ): ?array {
		$page = $record['pages'][ $name ];
		if ( $page['published'] ) {
			return null;
		}
		$title = self::title_now( $page );
		$gone  = PagePublisher::gone( $page['id'], $title );
		if ( $gone ) {
			return $gone;
		}
		// Not in the record of an earlier press, so nothing is known of what it was.
		if ( ! $page['before'] ) {
			return Drafts::named(
				[
					'code'    => 'changed',
					'message' => \__( 'Put everything back, then publish again.', 'plume-pro' ),
				],
				$title
			);
		}
		// From an earlier press that was cut off.
		$half                              = $page['begun'];
		$record['pages'][ $name ]['begun'] = true;
		SetupStore::save_record( $record );
		$got = PagePublisher::replace( $setup, $name, $page['before'] );
		if ( isset( $got['code'] ) ) {
			// A refusal comes before any change, or after the page was given back what it was. Only a
			// save that could not be undone leaves something to put back, and a page somebody else
			// has changed is not ours to speak of.
			$record['pages'][ $name ]['begun'] = $half || ( 'would_alter' === $got['code'] && ! PagePublisher::untouched( $page['id'], $page['before'] ) );
			SetupStore::save_record( $record );

			return Drafts::named( $got, $title );
		}
		$record['pages'][ $name ]['hash']      = $got['hash'];
		$record['pages'][ $name ]['published'] = true;
		SetupStore::save_record( $record );

		return null;
	}

	/**
	 * A recorded page's title as it is now.
	 *
	 * @param array<string, mixed> $page Page of the record.
	 * @return string
	 */
	private static function title_now( array $page ): string {
		return Drafts::title(
			[
				'post_id' => $page['id'],
				'title'   => $page['title'],
			]
		);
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
			// The owner's menu links to the page already, or does not on purpose. A page that was put
			// back has left the record.
			if ( ! isset( $record['pages'][ $name ] ) || Drafts::replaces( $record['pages'][ $name ] ) ) {
				continue;
			}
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
			'after'  => '',
			'items'  => [],
		];
		// The person has edited the menu since an earlier press: the copy would undo that, so
		// putting back only takes our own links out.
		if ( null !== $held['before'] && ( $content === $held['before'] || md5( $content ) === $held['after'] ) ) {
			$held['after'] = md5( $added['content'] );
		} else {
			$held['before'] = null;
			$held['after']  = '';
		}

		$held['items']           = array_replace( $held['items'], $added['items'] );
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
			if ( ! isset( $record['pages'][ $name ] ) || Drafts::replaces( $record['pages'][ $name ] ) ) {
				continue;
			}
			// A link already noted keeps what was noted, so that a change to it still shows.
			$noted = $record['menus'][ $key ]['items'][ $name ]['item'] ?? 0;
			if ( $noted ) {
				$items[] = $noted;
				continue;
			}
			$page = $record['pages'][ $name ]['id'];
			$item = SiteMenu::item_for( $menu, $page );
			// A link to a page they published themselves was there before, so it is not ours.
			if ( $item && ! empty( $record['pages'][ $name ]['theirs'] ) && ! isset( $record['menus'][ $key ]['items'][ $name ] ) ) {
				continue;
			}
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
		if ( ! $sample['do'] || $sample['done'] || ! $sample['id'] || ! self::may_take_offline( $sample['id'] ) ) {
			return null;
		}
		if ( 'publish' === \get_post_status( $sample['id'] ) ) {
			// Somebody may have made it their own since it was noted.
			if ( SiteSetup::sample_page_id() !== $sample['id'] ) {
				return null;
			}
			$record['sample']['hash']   = md5( (string) \get_post_field( 'post_content', $sample['id'], 'raw' ) );
			$record['sample']['moving'] = true;
			// Read while it is published: a draft has another address, which a link typed by hand
			// would not be found by.
			$record['sample']['items'] = self::sample_links( $record['sample'] );
			// Putting back restores these, so that it counts as never changed again.
			$record['sample']['dates'] = [
				'post_modified'     => (string) \get_post_field( 'post_modified', $sample['id'], 'raw' ),
				'post_modified_gmt' => (string) \get_post_field( 'post_modified_gmt', $sample['id'], 'raw' ),
			];
			SetupStore::save_record( $record );
			$got = Pages::set_status( $sample['id'], 'draft' );
			if ( isset( $got['code'] ) ) {
				return Drafts::named( $got, (string) \get_post_field( 'post_title', $sample['id'], 'raw' ) );
			}
			// Plume noted on the page that it took it offline.
			$record['sample']['marked'] = true;
		}
		// Its links in classic menus would lead to an error now. A block menu hides them itself.
		$items                     = self::sample_links( $record['sample'] );
		$record['sample']['items'] = $items;
		SetupStore::save_record( $record );
		foreach ( $items as $item ) {
			\wp_update_post(
				[
					'ID'          => $item,
					'post_status' => 'draft',
				]
			);
		}
		$record['sample']['done'] = true;
		SetupStore::save_record( $record );

		return null;
	}

	/**
	 * The links to Sample Page in classic menus: those noted, and those there now.
	 *
	 * @param array<string, mixed> $sample What the record holds of it.
	 * @return int[] Item IDs.
	 */
	private static function sample_links( array $sample ): array {
		return array_values( array_unique( array_merge( $sample['items'] ?? [], SiteMenu::links_to( $sample['id'] ) ) ) );
	}

	/**
	 * Give the front page its earlier setting.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<int, array{title: string, reason: string, url: string}> What could not be put back.
	 */
	private static function undo_front( array &$record ): array {
		$before = $record['front']['before'];
		if ( null === $before ) {
			return [];
		}
		$home = $record['pages'][ $record['home'] ]['id'] ?? 0;
		if ( (int) \get_option( 'page_on_front' ) === $home ) {
			// This one last, so that a second press still knows the setting is ours.
			\update_option( 'show_on_front', $before['show_on_front'] );
			\update_option( 'page_on_front', $before['page_on_front'] );
		} elseif ( (int) \get_option( 'page_on_front' ) !== $before['page_on_front'] || \get_option( 'show_on_front' ) !== $before['show_on_front'] ) {
			$record['kept'][] = self::left(
				\__( 'Front page', 'plume-pro' ),
				\__( 'It has been changed since, so it was left as it is.', 'plume-pro' ),
				\admin_url( 'options-reading.php' )
			);
		}
		$record['front'] = [
			'before' => null,
			'done'   => false,
			'do'     => false,
		];
		SetupStore::save_record( $record );

		return [];
	}

	/**
	 * Take the added links out of the menus.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<int, array{title: string, reason: string, url: string}> What was left.
	 */
	private static function undo_menus( array &$record ): array {
		$left   = [];
		$reason = \__( 'Its menu link has been changed since, so it was left in the menu.', 'plume-pro' );
		foreach ( $record['menus'] as $key => $menu ) {
			$items = $menu['items'];
			if ( 'classic' === $menu['type'] ) {
				foreach ( $items as $name => $item ) {
					// A link noted and never made has no ID.
					$id        = $item['item'] ? $item['item'] : SiteMenu::item_for( $menu['id'], $item['page'] );
					$unchanged = $id ? SiteMenu::item_unchanged( $menu['id'], $id, $item['page'], $item['title'] ) : null;
					if ( false === $unchanged ) {
						$record['kept'][] = self::left( (string) \get_post_field( 'post_title', $item['page'], 'raw' ), $reason, \admin_url( 'nav-menus.php' ) );
					}
					if ( $unchanged ) {
						\wp_delete_post( $id, true );
					}
					unset( $items[ $name ] );
				}
			} else {
				$nav = \get_post( $menu['id'] );
				if ( null === $nav || 'wp_navigation' !== $nav->post_type ) {
					$items = [];
				} else {
					$without = md5( $nav->post_content ) === $menu['after']
						? [
							'content' => $menu['before'],
							'left'    => [],
						]
						: SiteMenu::without_links( $nav->post_content, $items );
					$saved   = SiteMenu::save_block( $nav->ID, $without['content'] );
					$stay    = $saved ? array_intersect_key( $items, array_flip( $without['left'] ) ) : $items;
					foreach ( $stay as $item ) {
						$entry = self::left( $item['label'], $saved ? $reason : \__( 'The menu could not be saved.', 'plume-pro' ), \admin_url( 'site-editor.php?postType=wp_navigation' ) );
						if ( $saved ) {
							$record['kept'][] = $entry;
						} else {
							$left[] = $entry;
						}
					}
					// A link changed since stays for good. After a failed save it can be tried again.
					$items = $saved ? [] : $items;
				}
			}
			if ( $items ) {
				$record['menus'][ $key ]['items'] = $items;
			} else {
				unset( $record['menus'][ $key ] );
			}
			SetupStore::save_record( $record );
		}

		return $left;
	}

	/**
	 * Publish Sample Page again, if publishing took it offline.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<int, array{title: string, reason: string, url: string}> What was left.
	 */
	private static function undo_sample( array &$record ): array {
		$id = $record['sample']['id'];
		if ( ! $id ) {
			return [];
		}
		$sample = $record['sample'];
		// Only where publishing got as far as taking it offline.
		if ( ! empty( $sample['moving'] ) && 'draft' === \get_post_status( $id ) ) {
			$menus = [];
			foreach ( SiteMenu::auto_menus() as $menu ) {
				$menus[ $menu ] = SiteMenu::item_for( $menu, $id );
			}
			$got = Pages::set_status( $id, 'publish' );
			// Publishing died before Plume could mark the page as one it took offline.
			if ( 'not_put_aside' === ( $got['code'] ?? '' ) && empty( $sample['marked'] ) && md5( (string) \get_post_field( 'post_content', $id, 'raw' ) ) === $sample['hash'] ) {
				$got = Pages::publish( $id );
			}
			// WordPress adds a page to such a menu as it goes live, and this one was not in it before.
			foreach ( $menus as $menu => $had ) {
				$added = $had ? 0 : SiteMenu::item_for( $menu, $id );
				if ( $added ) {
					\wp_delete_post( $added, true );
				}
			}
			if ( isset( $got['code'] ) ) {
				$edit = (string) \get_edit_post_link( $id, 'raw' );
				// Changed since it went offline, so it is theirs now and nothing is left to do.
				if ( 'not_put_aside' !== $got['code'] ) {
					return [ self::left( \get_the_title( $id ), $got['message'], $edit ) ];
				}
				$record['kept'][] = self::left( \get_the_title( $id ), \__( 'You have changed this page since, so it stays offline.', 'plume-pro' ), $edit );
			}
		}
		if ( 'publish' === \get_post_status( $id ) ) {
			self::restore_sample( $record['sample'] );
		}
		$record['sample'] = [
			'id'   => 0,
			'done' => false,
			'do'   => false,
		];
		SetupStore::save_record( $record );

		return [];
	}

	/**
	 * Give Sample Page its links in classic menus and its earlier dates again.
	 *
	 * @param array<string, mixed> $sample What the record holds of it.
	 * @return void
	 */
	private static function restore_sample( array $sample ): void {
		global $wpdb;
		foreach ( $sample['items'] ?? [] as $item ) {
			if ( 'draft' === \get_post_status( $item ) ) {
				\wp_publish_post( $item );
			}
		}
		// Not where somebody has written in it since. WordPress sets these dates itself on any save.
		if ( ! empty( $sample['dates'] ) && md5( (string) \get_post_field( 'post_content', $sample['id'], 'raw' ) ) === $sample['hash'] ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- No function writes a modified date.
			$wpdb->update( $wpdb->posts, $sample['dates'], [ 'ID' => $sample['id'] ] );
			\clean_post_cache( $sample['id'] );
		}
	}

	/**
	 * Put the pages back, in the opposite order to publishing: the new versions give way to what
	 * was there, then the new pages become drafts again.
	 *
	 * @param array<string, mixed> $record Record.
	 * @return array<int, array{title: string, reason: string, url: string}> What was left.
	 */
	private static function undo_pages( array &$record ): array {
		$left = [];
		foreach ( array_reverse( self::order( $record ) ) as $name ) {
			$page = $record['pages'][ $name ] ?? null;
			if ( null === $page ) {
				continue;
			}
			$post  = \get_post( $page['id'] );
			$title = self::title_now( $page );
			// Never made a draft: it was published before Plume came to it.
			if ( Drafts::replaces( $page ) ) {
				$got = $page['begun'] ? PagePublisher::put_back( $page['id'], $page['before'] ) : null;
				if ( $got ) {
					$entry = self::left( $title, $got['reason'], (string) \get_edit_post_link( $page['id'], 'raw' ) );
					// Otherwise it stays in the record, to be tried again. The others are still put back.
					if ( ! $got['stays'] ) {
						$left[] = $entry;
						continue;
					}
					$record['kept'][] = $entry;
				} elseif ( $page['begun'] && 'publish' !== \get_post_status( $page['id'] ) ) {
					// Its status is the person's own, so it stays, and its address shows nothing.
					$record['kept'][] = self::left( $title, self::hidden_as( (string) \get_post_status( $page['id'] ) ), (string) \get_edit_post_link( $page['id'], 'raw' ) );
				}
			} elseif ( $post && 'publish' === $post->post_status ) {
				$edit = (string) \get_edit_post_link( $post->ID, 'raw' );
				if ( ! empty( $page['theirs'] ) ) {
					$record['kept'][] = self::left( $title, \__( 'You published it yourself, so it stays published.', 'plume-pro' ), $edit );
				} elseif ( md5( $post->post_content ) !== $page['hash'] ) {
					$record['kept'][] = self::left( $title, \__( 'You have changed this page since, so it stays published.', 'plume-pro' ), $edit );
				} else {
					$got = Pages::set_status( $post->ID, 'draft' );
					// Refused: it stays in the record, to be tried again.
					if ( isset( $got['code'] ) ) {
						$left[] = self::left( $title, $got['message'], $edit );
						continue;
					}
				}
			}
			unset( $record['pages'][ $name ] );
			SetupStore::save_record( $record );
		}

		return $left;
	}

	/**
	 * What is said of a page that got its words back and that visitors do not see.
	 *
	 * @param string $status Its status.
	 * @return string
	 */
	private static function hidden_as( string $status ): string {
		return match ( $status ) {
			'trash' => \__( 'Its words are back, but it is in the bin, so visitors do not see it.', 'plume-pro' ),
			'draft' => \__( 'Its words are back, but it is a draft, so visitors do not see it.', 'plume-pro' ),
			default => \__( 'Its words are back, but it is not published, so visitors do not see it.', 'plume-pro' ),
		};
	}

	/**
	 * One thing that could not be put back.
	 *
	 * @param string $title  What.
	 * @param string $reason Why.
	 * @param string $url    Where to see to it.
	 * @return array{title: string, reason: string, url: string}
	 */
	private static function left( string $title, string $reason, string $url ): array {
		return [
			'title'  => $title,
			'reason' => $reason,
			'url'    => $url,
		];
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
	 * The error for drafts that are behind the person's choices. It names the pages that were to be
	 * published and have been thrown away since, as they are gone from the screen.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return WP_Error
	 */
	private static function redraw( array $setup ): WP_Error {
		$gone    = \array_filter(
			$setup['pages'],
			static fn( array $page ): bool => $page['wanted'] && PageWriter::written( $page ) && Drafts::thrown_away( $setup, $page )
		);
		$message = $gone
			/* translators: %s: page titles. */
			? \sprintf( \__( 'Left out, as they are now in the bin, deleted, a draft or behind a password: %s. Have another look.', 'plume-pro' ), \implode( ', ', \array_map( [ Drafts::class, 'title' ], $gone ) ) )
			: \__( 'Something has changed since you last looked, so your pages were made again. Have another look.', 'plume-pro' );

		return new WP_Error( 'plume_setup_redraw', $message, [ 'status' => 409 ] );
	}
}
