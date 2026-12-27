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
		$metered   = Pages::uses_credits();
		$designs   = Pages::designs();
		$planning  = SetupStore::is_live( $setup['plan_claim'], (int) $setup['plan_claimed_at'] );
		$cut       = ! $planning && '' !== $setup['plan_claim'];
		$pages     = [];
		$previews  = self::previews( $setup, $designs['designs'] ?? [] );
		// The front page and the menu are asked about once there are drafts to publish.
		$checking = '' !== $setup['drawn'] && 'live' !== $setup['step'];
		$menu     = $checking ? SiteMenu::find() : null;
		foreach ( SitePlan::ordered( $setup['pages'] ) as $name => $page ) {
			// A page an answer added and then took back, which nobody has touched.
			if ( $page['ruled'] && ! $page['wanted'] && null === $page['ticked'] && 'planned' === $page['state'] && ! $page['post_id'] ) {
				continue;
			}
			$interrupted = '' !== $page['claim'] && ! SetupStore::is_live( $page['claim'], (int) $page['claimed_at'] );
			$cut         = $cut || $interrupted;
			$post        = Drafts::post( $page );
			$live        = null !== $post && 'publish' === $post->post_status;
			$pages[]     = [
				'name'      => $name,
				'title'     => Drafts::title( $page ),
				'purpose'   => $page['purpose'],
				'wanted'    => Drafts::wanted( $setup, $page ),
				'state'     => self::page_state( $setup, $name, $page, $interrupted ),
				'note'      => $interrupted ? self::interrupted() : '',
				'path'      => $page['path'],
				'edited'    => ! $live && PageWriter::hand_edited( $page ),
				'to_check'  => Publisher::gaps( $page ),
				'live'      => $live,
				'hash'      => $post ? md5( $post->post_content ) : '',
				'frame_url' => FrameView::page( $setup, $name ) ? FrameView::url( $setup['id'], $name ) : '',
				'open_url'  => $post ? (string) ( $live ? \get_permalink( $post ) : \get_preview_post_link( $post ) ) : '',
				'edit_url'  => $post ? (string) \get_edit_post_link( $post->ID, 'raw' ) : '',
			] + self::links( $post );
		}
		$sample  = SiteSetup::sample_page_id();
		$sample  = $sample && Publisher::may_take_offline( $sample );
		$chosen  = $setup['design'] ? $setup['design'] : (string) ( $designs['current'] ?? '' );
		$example = array_column( $designs['designs'] ?? [], 'sample', 'id' )[ $chosen ] ?? '';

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
			'questions'         => $setup['pages'] ? SetupQuestions::for_screen( $setup['questions'] ) : [],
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
			'estimate'          => $metered ? self::estimate( $setup ) : null,
			'page_estimate'     => $metered ? self::pages_estimate( 1 ) : null,
			'previews'          => (object) $previews,
			'frame_same_origin' => FrameView::same_origin(),
			// Once publishing has begun no draft can be drawn again.
			'drafts_stale'      => $checking && ! SetupStore::publishing( $setup ) && Drafts::fingerprint( $setup ) !== $setup['drawn'],
			'footer_examples'   => $checking && SiteMenu::footer_has_examples(),
			'front'             => $checking ? Publisher::front( $setup ) : null,
			'menu'              => $menu ? [
				'status' => $menu['status'],
				'reason' => $menu['reason'],
				'url'    => \current_user_can( 'edit_theme_options' ) ? $menu['url'] : '',
				'ticked' => 'adds' === $menu['status'] && \current_user_can( 'edit_theme_options' ) && ( $setup['menu'] ?? true ),
			] : null,
			'record'            => self::record( $record, $exists ? $setup : null ),
			'view_url'          => \home_url( '/' ),
			'drafts_url'        => \admin_url( 'edit.php?post_status=draft&post_type=page' ),
			'sample_page'       => [
				'offer'  => $sample,
				'ticked' => $sample && ( $setup['sample_page'] ?? true ),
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
	 * A page's state as the screen shows it. A failed page the scheduled action is still to try
	 * again is not offered as failed, so that it is not both waiting and asking for a press.
	 *
	 * @param array<string, mixed> $setup       Set-up.
	 * @param string               $name        Page name.
	 * @param array<string, mixed> $page        Page of the set-up.
	 * @param bool                 $interrupted Whether its writing was cut off.
	 * @return string
	 */
	private static function page_state( array $setup, string $name, array $page, bool $interrupted ): string {
		if ( PageWriter::written( $page ) ) {
			return 'written';
		}
		if ( $interrupted ) {
			return 'failed';
		}

		return 'failed' === $page['state'] && \in_array( $name, PageWriter::left( $setup ), true ) ? 'planned' : $page['state'];
	}

	/**
	 * What was published and can be put back. Its presence also says that publishing another set
	 * of pages would replace it. `current` says that it is this set-up's, and `undoing` that
	 * putting back has begun.
	 *
	 * @param array<string, mixed>|null $record Put back record.
	 * @param array<string, mixed>|null $setup  The set-up there is.
	 * @return array{done: bool, undoing: bool, current: bool, front: bool, menu: bool, sample: bool, pages: array<int, array{title: string, live: bool, url: string, edit_url: string}>, left: array<int, array{title: string, reason: string, url: string}>}|null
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
			$live    = 'publish' === $post->post_status;
			$pages[] = [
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
			if ( 'home' !== $page['kind'] || ! $page['sections'] ) {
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
		// The last question writes the homepage.
		if ( 'business' === $setup['step'] ) {
			return self::pages_estimate( 1 );
		}
		$unwritten = array_filter( $setup['pages'], static fn( array $page ): bool => $page['wanted'] && ! PageWriter::written( $page ) );

		return self::pages_estimate( \count( $unwritten ) );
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
