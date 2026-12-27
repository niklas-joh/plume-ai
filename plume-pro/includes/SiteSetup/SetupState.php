<?php
/**
 * What every answer of the set-up routes holds.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The whole state of the set-up as the signed-in person may see it. The screen is built from this
 * and nothing else. It never holds the sections of a page, nor a page as a document.
 *
 * @since NEXT_VERSION
 */
final class SetupState {

	/**
	 * Refusals of Pages::page_state() that are about one page and do not pass by themselves.
	 */
	private const LASTING = [ 'not_allowed', 'not_published', 'not_public', 'page_builder', 'template', 'would_alter', 'in_use' ];

	/**
	 * Build the state.
	 *
	 * `id` tells one set-up from the next, whose version starts again. `publishing` says that another
	 * request is publishing this set-up now.
	 *
	 * To a person whose set-up it is not, it says only who has it and how far it is: `id`, `mine`,
	 * `owner_name`, `version`, `step`, `can.restart`, and what was published: `record`, `can.undo`
	 * and what the screen needs to show the live site.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed>|null                              $setup   As stored. Null when there is none.
	 * @param array{code: string, message: string, url: string}|null $refusal Why the request just made did not go through.
	 *                                                                             Otherwise the standing reason, if any.
	 * @return array<string, mixed>
	 */
	public static function build( ?array $setup, ?array $refusal = null ): array {
		$user   = \get_current_user_id();
		$record = SetupStore::read_record();
		$undo   = null !== $record && Publisher::may_undo( $record );
		if ( null !== $setup && (int) $setup['user'] !== $user ) {
			$owner = \get_userdata( (int) $setup['user'] );

			$other = [
				'id'                => $setup['id'],
				'mine'              => false,
				'owner_name'        => $owner ? $owner->display_name : \__( 'Someone else', 'plume-pro' ),
				'version'           => (int) $setup['version'],
				'step'              => $setup['step'],
				'view_url'          => \home_url( '/' ),
				'frame_same_origin' => FrameView::same_origin(),
				'can'               => [
					'restart' => \current_user_can( 'manage_options' ),
					'undo'    => $undo,
				],
			];

			return $record ? $other + [ 'record' => self::record( $record, $setup ) ] : $other;
		}

		$refusal ??= null === $setup ? SiteSetup::start_refusal() : SiteSetup::blocked();
		$exists    = null !== $setup;
		$setup   ??= SetupStore::blank( $user );
		$kind      = $exists ? $setup['kind'] : SiteReader::kind();
		// What the first screen of a site with pages shows. No page is asked for here.
		$site = 'existing' === $kind && ! $setup['pages'] ? SiteReader::listed() : null;
		if ( $site ) {
			// What planning from a sentence costs instead of a reading.
			$site['plan_estimate'] = [
				'low'  => PageWriter::CREDITS_PLAN,
				'high' => PageWriter::CREDITS_PLAN,
			];
		}
		$metered  = Pages::uses_credits();
		$designs  = Pages::designs();
		$planning = SetupStore::is_live( $setup['plan_claim'], (int) $setup['plan_claimed_at'] );
		$cut      = ! $planning && '' !== $setup['plan_claim'];
		$pages    = [];
		$previews = self::previews( $setup, $designs['designs'] ?? [] );
		// The front page and the menu are asked about once there are drafts to publish.
		$checking = '' !== $setup['drawn'] && 'live' !== $setup['step'];
		$menu     = $checking ? SiteMenu::find() : null;
		// Once publishing has begun, a page half way there is Plume's work and not a change by hand.
		$publishing = SetupStore::publishing( $setup );
		foreach ( SitePlan::ordered( $setup['pages'] ) as $name => $page ) {
			// A page an answer added and then took back, which nobody has touched.
			if ( $page['ruled'] && ! $page['wanted'] && null === $page['ticked'] && 'planned' === $page['state'] && ! $page['post_id'] ) {
				continue;
			}
			$interrupted = '' !== $page['claim'] && ! SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] );
			$cut         = $cut || $interrupted;
			$replaces    = Drafts::replaces( $page );
			$post        = Drafts::real( $page );
			// A page that is written again is published all along, so it is live only once replaced.
			$entry = $record && $record['setup'] === $setup['id'] ? ( $record['pages'][ $name ] ?? null ) : null;
			// Also when a request died after saving the words and before noting it.
			$live    = $replaces
				? $entry && ( $entry['published'] || ( $entry['begun'] && $post && md5( $post->post_content ) === $entry['hash'] ) )
				: null !== $post && 'publish' === $post->post_status;
			$written = PageWriter::written( $page );
			// Said on the check, where the page can be left out, rather than at every press of publish.
			$stuck   = $checking && $replaces && $written && ! $live && ! $publishing && Drafts::wanted( $setup, $page )
				? Pages::page_state( (int) $page['from'] )
				: [];
			$pages[] = [
				'name'        => $name,
				'title'       => Drafts::title( $page ),
				'purpose'     => $page['purpose'],
				'wanted'      => Drafts::wanted( $setup, $page ),
				// Asked about first: a page whose second writing was cut off still holds the first.
				'state'       => $written ? 'written' : ( $interrupted ? 'failed' : $page['state'] ),
				'note'        => $interrupted ? self::interrupted() : '',
				'path'        => $page['path'],
				'mode'        => $page['mode'],
				'loses'       => $page['loses'],
				'links_left'  => array_values( array_unique( $page['links_left'] ) ),
				'figures'     => $page['figures'],
				'problem'     => $live ? '' : ( \in_array( $stuck['code'] ?? '', self::LASTING, true ) ? $stuck['message'] : $page['problem'] ),
				'cost'        => $metered && $replaces ? PageWriter::version_estimate( (int) $page['from'] ) : null,
				// A new Home on a site whose front page lists posts would take their place.
				'takes_posts' => ! $replaces && 'existing' === $setup['kind'] && 'home' === $page['kind'] && 'page' !== \get_option( 'show_on_front' ),
				// A new page changed by hand, or a page changed since its new version was written.
				'edited'      => ! $live && ! $publishing && ( $replaces
					? $written && $post && md5( $post->post_content ) !== $page['seen']
					: PageWriter::hand_edited( $page ) ),
				'to_check'    => Publisher::gaps( $page ),
				'live'        => $live,
				// For a new version, the hash of what it was drawn as, not of the page there is.
				'hash'        => $replaces ? PageWriter::shown_hash( $page ) : ( $post ? md5( $post->post_content ) : '' ),
				'frame_url'   => FrameView::page( $setup, $name ) ? FrameView::url( $setup['id'], $name ) : '',
				'today_url'   => $replaces && $post ? FrameView::today_url( $setup['id'], $name ) : '',
				'open_url'    => $post ? (string) ( $live || $replaces ? \get_permalink( $post ) : \get_preview_post_link( $post ) ) : '',
				'edit_url'    => $post ? (string) \get_edit_post_link( $post->ID, 'raw' ) : '',
			] + ( $replaces ? self::new_links( $setup, $page, $post ) : self::links( $post ) );
		}
		$sample_id      = SiteSetup::sample_page_id();
		$sample_offered = $sample_id && Publisher::may_take_offline( $sample_id );
		$chosen         = $setup['design'] ? $setup['design'] : (string) ( $designs['current'] ?? '' );
		$example        = array_column( $designs['designs'] ?? [], 'sample', 'id' )[ $chosen ] ?? '';

		return [
			'id'                => $exists ? $setup['id'] : '',
			'publishing'        => $record && 'live' !== $setup['step'] && $record['setup'] === $setup['id'] && empty( $record['undoing'] ) && SetupStore::busy(),
			'step'              => $setup['step'],
			'version'           => (int) $setup['version'],
			'mine'              => true,
			'owner_name'        => '',
			'sentence'          => $setup['sentence'],
			'planning'          => $planning,
			'note'              => ! $planning && '' !== $setup['plan_claim'] ? self::interrupted() : '',
			'kind'              => $kind,
			'read'              => $setup['read'],
			'understood'        => $setup['understood'],
			'found'             => self::found( $setup ),
			'lead'              => $setup['lead'],
			'others'            => (object) self::others( $setup ),
			'site'              => $site,
			'questions'         => $setup['pages'] ? SetupQuestions::for_screen( $setup['questions'], ! $setup['read'] ) : [],
			'answers'           => (object) array_map(
				static fn( array $answer ): mixed => \is_array( $answer['value'] ) ? (object) $answer['value'] : $answer['value'],
				$setup['answers']
			),
			'design'            => $chosen,
			'sample'            => $example,
			'designs'           => array_map(
				static fn( array $design ): array => [
					'id'      => $design['id'],
					'name'    => $design['name'],
					'preview' => self::preview_url( $previews, $design['settings'] ),
				],
				$designs['designs'] ?? []
			),
			'pages'             => $pages,
			'writing'           => PageWriter::writing( $setup ),
			'asked'             => $setup['asked'],
			'uses_credits'      => $metered,
			'credits_left'      => Pages::credits_left(),
			'spent'             => (int) $setup['spent'],
			'spent_at_least'    => $setup['cut'] || $cut,
			// The name of the one language that changes on a site in several, or ''.
			'language'          => 'existing' === $kind ? self::language( $setup ) : '',
			'estimate'          => $metered ? ( $site['estimate'] ?? self::estimate( $setup ) ) : null,
			'page_estimate'     => $metered ? self::pages_estimate( 1 ) : null,
			'previews'          => (object) $previews,
			'frame_same_origin' => FrameView::same_origin(),
			// Once publishing has begun no draft can be drawn again.
			'drafts_stale'      => $checking && ! $publishing && Drafts::fingerprint( $setup ) !== $setup['drawn'],
			'footer_examples'   => $checking && SiteMenu::footer_has_examples(),
			'front'             => $checking ? Publisher::front( $setup ) : null,
			'menu'              => $menu ? [
				'status' => $menu['status'],
				'reason' => $menu['reason'],
				'url'    => \current_user_can( 'edit_theme_options' ) ? $menu['url'] : '',
				'ticked' => 'adds' === $menu['status'] && \current_user_can( 'edit_theme_options' ) && Publisher::menu_ticked( $setup ),
			] : null,
			'record'            => self::record( $record, $exists ? $setup : null ),
			'view_url'          => \home_url( '/' ),
			'drafts_url'        => \admin_url( 'edit.php?post_status=draft&post_type=page' ),
			'sample_page'       => [
				'offer'  => $sample_offered,
				'ticked' => $sample_offered && ( $setup['sample_page'] ?? true ),
			],
			'can'               => [
				'write'   => null === SiteSetup::blocked(),
				'publish' => SiteSetup::may_use() && SiteSetup::enabled(),
				'front'   => \current_user_can( 'manage_options' ),
				'menu'    => \current_user_can( 'edit_theme_options' ),
				'undo'    => $undo,
				'restart' => $exists,
			],
			'refusal'           => $refusal,
		];
	}

	/**
	 * What was found on the site, for "Here is what I understood": each answer, then the four
	 * contact details whether found or not.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<int, array{id: string, label: string, value: string, from: array{title: string, url: string}|null}>
	 */
	private static function found( array $setup ): array {
		if ( ! $setup['read'] ) {
			return [];
		}
		$all   = SetupQuestions::all();
		$reach = SetupQuestions::reach_fields();
		$ids   = array_merge( array_diff( array_keys( $setup['found'] ), array_keys( $reach ) ), array_keys( $reach ) );
		$found = [];
		foreach ( $ids as $id ) {
			$value   = isset( $reach[ $id ] )
				? ( $setup['answers'][ SetupQuestions::REACH ]['value'][ $id ] ?? '' )
				: ( $setup['answers'][ $id ]['value'] ?? '' );
			$post    = isset( $setup['found'][ $id ] ) ? \get_post( $setup['found'][ $id ] ) : null;
			$found[] = [
				'id'    => (string) $id,
				'label' => $reach[ $id ] ?? $all[ $id ]['short'],
				'value' => (string) $value,
				'from'  => $post ? [
					'title' => \wp_strip_all_tags( $post->post_title ),
					'url'   => (string) \get_permalink( $post ),
				] : null,
			];
		}

		return $found;
	}

	/**
	 * What is said of the pages that stay as they are.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<string, mixed> Empty on a new site.
	 */
	private static function others( array $setup ): array {
		if ( ! $setup['others'] ) {
			return [];
		}

		return [
			'count'     => $setup['others']['count'],
			'builder'   => $setup['others']['builder'],
			'home_note' => empty( $setup['others']['home'] ) ? '' : SiteReader::home_note( $setup['others']['home'] ),
		];
	}

	/**
	 * What was published and can be put back. Its presence also says that publishing another set
	 * of pages would replace it. `current` says that it is this set-up's, and `undoing` that
	 * putting back has begun.
	 *
	 * @param array<string, mixed>|null $record Put back record.
	 * @param array<string, mixed>|null $setup  The set-up there is.
	 * @return array{done: bool, undoing: bool, current: bool, front: bool, menu: bool, sample: bool, kind: string, pages: array<int, array{mode: string, title: string, live: bool, url: string, edit_url: string}>, left: array<int, array{title: string, reason: string, url: string}>}|null
	 */
	private static function record( ?array $record, ?array $setup ): ?array {
		if ( null === $record ) {
			return null;
		}
		$pages = [];
		foreach ( $record['order'] as $name ) {
			$page = $record['pages'][ $name ] ?? null;
			$post = $page ? \get_post( $page['id'] ) : null;
			if ( null === $post ) {
				continue;
			}
			// A page written again is published all along: live means its new version is there.
			$live    = 'publish' === $post->post_status && ( ! Drafts::replaces( $page ) || $page['published'] );
			$pages[] = [
				'mode'     => $page['mode'],
				'title'    => Drafts::title(
					[
						'post_id' => $post->ID,
						'title'   => $page['title'],
					]
				),
				'live'     => $live,
				'url'      => $live ? (string) \get_permalink( $post ) : '',
				'edit_url' => (string) \get_edit_post_link( $post->ID, 'raw' ),
			];
		}

		return [
			'done'    => $record['done'] && empty( $record['undoing'] ),
			'undoing' => ! empty( $record['undoing'] ),
			'current' => null !== $setup && $setup['id'] === $record['setup'],
			// What putting back changes besides the pages.
			'front'   => null !== $record['front']['before'],
			'menu'    => $record['menus'] || ! empty( $record['sample']['items'] ),
			'sample'  => (bool) $record['sample']['done'],
			'kind'    => $record['kind'],
			'pages'   => $pages,
			// What the last try to put back left, to be listed again on coming back.
			'left'    => $record['left'] ?? [],
		];
	}

	/**
	 * The homepage in each look, for the pictures of the designs and the design window.
	 *
	 * @param array<string, mixed>             $setup   Set-up.
	 * @param array<int, array<string, mixed>> $designs From Pages::designs().
	 * @return array<string, string> Look => address. Empty until the homepage is written.
	 */
	private static function previews( array $setup, array $designs ): array {
		$previews = [];
		foreach ( $setup['pages'] as $name => $page ) {
			$leads = $setup['lead'] ? $name === $setup['lead'] : 'home' === $page['kind'];
			if ( ! $leads || ! $page['sections'] ) {
				continue;
			}
			foreach ( $designs as $design ) {
				$look                = $design['settings']['style'];
				$previews[ $look ] ??= FrameView::url( $setup['id'], $name, $look );
			}
		}

		return $previews;
	}

	/**
	 * The homepage in one design: its look's address with its adjustments.
	 *
	 * @param array<string, string> $previews Look => address.
	 * @param array<string, string> $settings The design.
	 * @return string '' until the homepage is written.
	 */
	private static function preview_url( array $previews, array $settings ): string {
		$url = $previews[ $settings['style'] ] ?? '';
		foreach ( $url ? FrameView::ADJUSTMENTS : [] as $key ) {
			if ( ! empty( $settings[ $key ] ) ) {
				$url .= "&plume_{$key}=" . rawurlencode( $settings[ $key ] );
			}
		}

		return $url;
	}

	/**
	 * Every link on a draft as it is saved, contact details apart.
	 *
	 * @param \WP_Post|null $post Page.
	 * @return array{links: array<int, array{words: string, url: string}>, contacts: array<int, array{words: string, url: string}>}
	 */
	private static function links( ?\WP_Post $post ): array {
		$found = [
			'links'    => [],
			'contacts' => [],
		];
		preg_match_all( '#<a\s[^>]*?href="([^"]*)"[^>]*>(.*?)</a>#is', (string) ( $post->post_content ?? '' ), $anchors, PREG_SET_ORDER );
		foreach ( $anchors as [ , $href, $words ] ) {
			$url = html_entity_decode( $href, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

			$kind             = 1 === preg_match( '/^(mailto|tel):/i', $url ) ? 'contacts' : 'links';
			$found[ $kind ][] = [
				'words' => html_entity_decode( \wp_strip_all_tags( $words ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
				'url'   => $url,
			];
		}

		return $found;
	}

	/**
	 * The one language whose pages change, on a site in several.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return string Its name, or ''.
	 */
	private static function language( array $setup ): string {
		$main = SiteReader::main_language();
		if ( null === $main ) {
			return '';
		}
		$page = \array_column( $setup['pages'], 'from' );
		// phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WPML's filter, which Polylang answers too.
		$details = \apply_filters( 'wpml_post_language_details', null, (int) \max( [ 0, ...$page ] ) );
		$name    = \is_array( $details ) ? (string) ( $details['display_name'] ?? $details['native_name'] ?? '' ) : '';

		return '' === $name ? $main : $name;
	}

	/**
	 * The links of a new version that are not links on the page today: to other pages of the set,
	 * and addresses the person typed.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @param array<string, mixed> $page  Page of the set-up.
	 * @param \WP_Post|null        $post  The page today.
	 * @return array{links: array<int, array{words: string, url: string}>, contacts: array<int, array{words: string, url: string}>}
	 */
	private static function new_links( array $setup, array $page, ?\WP_Post $post ): array {
		$found = [];
		$walk  = static function ( array $node ) use ( &$walk, &$found ): void {
			if ( \is_string( $node['link'] ?? null ) ) {
				$found[] = [ (string) ( $node['label'] ?? '' ), $node['link'] ];
			}
			foreach ( $node as $value ) {
				if ( \is_array( $value ) ) {
					$walk( $value );
				} elseif ( \is_string( $value ) && \preg_match_all( '/\[([^\]]*)\]\(([^)\s]+)\)/', $value, $matches, PREG_SET_ORDER ) ) {
					foreach ( $matches as [ , $words, $url ] ) {
						$found[] = [ $words, $url ];
					}
				}
			}
		};
		$walk( $page['sections'] );

		$paths = FrameView::links( $setup );
		// Compared without the site's own address, a trailing slash or how HTML writes them.
		$same  = static fn( string $url ): string => \untrailingslashit( \str_replace( \untrailingslashit( \home_url() ), '', \html_entity_decode( $url, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
		$today = \array_map( $same, \array_column( self::links( $post )['links'], 'url' ) );
		$today = [ ...$today, ...\array_map( $same, \array_column( self::links( $post )['contacts'], 'url' ) ) ];
		$links = [
			'links'    => [],
			'contacts' => [],
		];
		foreach ( $found as [ $words, $url ] ) {
			// Its own links, by name, were all on the page.
			if ( 1 === \preg_match( '#^/plume-page-k\d+/$#', $url ) ) {
				continue;
			}
			if ( 1 === \preg_match( '#^/plume-page-(p\d+)/$#', $url, $named ) ) {
				$url = $paths[ $named[1] ] ?? '';
			}
			if ( '' === $url || \in_array( $same( $url ), $today, true ) ) {
				continue;
			}
			$links[ \preg_match( '/^(mailto|tel):/i', $url ) ? 'contacts' : 'links' ][ "{$words} {$url}" ] = [
				'words' => $words,
				'url'   => $url,
			];
		}

		return \array_map( 'array_values', $links );
	}

	/**
	 * What the button of the present step usually costs.
	 *
	 * @param array<string, mixed> $setup Set-up.
	 * @return array{low: int, high: int}
	 */
	private static function estimate( array $setup ): array {
		if ( ! $setup['pages'] ) {
			return [
				'low'  => PageWriter::CREDITS_PLAN,
				'high' => PageWriter::CREDITS_PLAN,
			];
		}
		$pages = \array_filter( $setup['pages'], static fn( array $page ): bool => Drafts::wanted( $setup, $page ) && ! PageWriter::written( $page ) );
		// The last question writes the first page.
		if ( 'business' === $setup['step'] ) {
			$first = $setup['pages'][ $setup['lead'] ] ?? null;

			return $first && Drafts::replaces( $first ) ? PageWriter::version_estimate( (int) $first['from'] ) : self::pages_estimate( 1 );
		}
		$total = self::pages_estimate( \count( \array_filter( $pages, static fn( array $page ): bool => ! Drafts::replaces( $page ) ) ) );
		foreach ( \array_filter( $pages, [ Drafts::class, 'replaces' ] ) as $page ) {
			$cost           = PageWriter::version_estimate( (int) $page['from'] );
			$total['low']  += $cost['low'];
			$total['high'] += $cost['high'];
		}

		return $total;
	}

	/**
	 * What a number of pages usually costs.
	 *
	 * @param int $pages Pages.
	 * @return array{low: int, high: int}
	 */
	private static function pages_estimate( int $pages ): array {
		return [
			'low'  => $pages * PageWriter::CREDITS_LOW,
			'high' => $pages * PageWriter::CREDITS_HIGH,
		];
	}

	/**
	 * What is said of a request that was left behind.
	 *
	 * @return string
	 */
	private static function interrupted(): string {
		return \__( 'This was interrupted and may still have used credits.', 'plume-pro' );
	}
}
