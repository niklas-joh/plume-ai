<?php
/**
 * What the new site is for, which questions fit and which pages it needs.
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
 * The one request made from the person's sentence, and the list of pages that comes of it.
 *
 * Nothing the AI returns decides anything by itself: question IDs that are not in the set are
 * ignored, kinds that are not known become `other`, titles and purposes are cut to plain text,
 * there are at most eight pages, Home is first and Contact is last.
 *
 * Pages are kept by name, `p1` onwards. A name is given once and a page is never removed, only
 * unticked, so that links by name stay true.
 *
 * @since NEXT_VERSION
 */
final class SitePlan {

	/**
	 * Most pages the AI may plan.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_PAGES = 8;

	/**
	 * Most pages a set-up holds, with those added by answers and by the person.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_STORED = 10;

	/**
	 * Most questions the AI may pick.
	 *
	 * @since NEXT_VERSION
	 */
	public const MAX_QUESTIONS = 3;

	/**
	 * Pages the site is not given, whatever the AI says: their words are a matter of law.
	 *
	 * @since NEXT_VERSION
	 */
	public const NOT_PLANNED = '/\b(privacy|cookies?|gdpr|disclaimer|impressum|imprint|datenschutz)\b|\bterms (and|&|of)\b|\blegal notice\b/iu';

	/**
	 * Plan the site from the person's sentence, and keep the plan.
	 *
	 * The sentence is kept and the request claimed under the lock, the AI is asked outside it, and
	 * the answer is kept only if the claim is still there.
	 *
	 * @since NEXT_VERSION
	 * @param int    $user_id  The person. The signed-in one.
	 * @param string $sentence What the business is, in their words.
	 * @return array{refusal: array{code: string, message: string, url: string}|null}|WP_Error `refusal` says
	 *         why there is no plan yet. A WP_Error (`plume_setup_other`, `plume_setup_exists`,
	 *         `plume_setup_writing`, `plume_setup_busy`) means nothing was asked.
	 */
	public static function run( int $user_id, string $sentence ): array|WP_Error {
		$blocked = SiteSetup::blocked();
		if ( null !== $blocked ) {
			return [ 'refusal' => $blocked ];
		}
		// An empty set-up left behind must not turn a site whose pages may not be written into a new one.
		if ( ! ( SetupStore::read()['read'] ?? false ) && 'none' === SiteReader::kind() ) {
			return [ 'refusal' => SiteSetup::start_refusal() ];
		}

		$claim = \wp_generate_uuid4();
		$kind  = 'new';
		$id    = SetupStore::locked(
			static function () use ( $user_id, $sentence, $claim, &$kind ): string|WP_Error {
				$setup = SetupStore::read() ?? SetupStore::blank( $user_id );
				if ( (int) $setup['user'] !== $user_id ) {
					return SetupStore::someone_else();
				}
				if ( $setup['pages'] ) {
					return new WP_Error( 'plume_setup_exists', \__( 'Your site is already planned. Start again to change that.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( SetupStore::is_live( $setup['plan_claim'], (int) $setup['plan_claimed_at'] ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'Your pages are still being planned.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				if ( ! $setup['read'] ) {
					$setup['kind'] = 'existing' === SiteReader::kind() ? 'existing' : 'new';
				}
				$setup['cut']             = $setup['cut'] || '' !== $setup['plan_claim'];
				$setup['sentence']        = $sentence;
				$setup['plan_claim']      = $claim;
				$setup['plan_claimed_at'] = \time();
				++$setup['version'];
				SetupStore::save( $setup );
				$kind = $setup['kind'];

				return $setup['id'];
			}
		);
		if ( \is_wp_error( $id ) ) {
			return $id;
		}

		$offered = [];
		$others  = [];
		try {
			// On a site with pages the pages come first: with none to write again, nothing is paid.
			$site    = 'existing' === $kind ? SiteReader::offered() : null;
			$offered = $site['offered'] ?? [];
			$got     = $site ? SiteReader::nothing_offered( $site ) : null;
			if ( null === $got ) {
				// Worked out first: nothing that can fail may stand between the paid answer and keeping it.
				$others = $site ? [ 'home' => $site['home'] ] + SiteReader::rest( $offered ) : [];
				$got    = Pages::ask( self::question( $sentence, $site ? \array_column( $offered, 'title' ) : null ) );
			}
		} catch ( \Throwable ) {
			$got = SiteSetup::unreachable();
		}

		return SetupStore::locked(
			static function () use ( $id, $claim, $got, $offered, $others ): array {
				$setup = SetupStore::read();
				if ( null === $setup || $setup['id'] !== $id ) {
					return [ 'refusal' => null ];
				}
				$setup['spent'] += (int) ( $got['credits'] ?? 0 );
				$setup['cut']    = $setup['cut'] || SiteSetup::may_have_charged( $got );
				$refusal         = null;
				if ( $setup['plan_claim'] === $claim ) {
					$setup['plan_claim'] = '';
					if ( ! isset( $got['code'] ) || 'no_answer' === $got['code'] ) {
						$setup['others'] = $others;
						$setup           = self::planned( $setup, $got['answer'] ?? self::fallback(), $offered );
					} else {
						if ( 'service_fault' === $got['code'] ) {
							$got['message'] = \__( 'Your pages could not be planned. Try again.', 'plume-pro' );
						}
						$refusal = SiteSetup::with_url( $got );
					}
				}
				SetupStore::save( $setup );

				return [ 'refusal' => $refusal ];
			},
			true
		);
	}

	/**
	 * The question for the AI, as Pages::ask() takes it.
	 *
	 * @since NEXT_VERSION
	 * @param string        $sentence What the business is.
	 * @param string[]|null $titles   On a site with pages, the titles of those that can be written again.
	 * @return array<string, mixed>
	 */
	public static function question( string $sentence, ?array $titles = null ): array {
		$fits = [];
		foreach ( SetupQuestions::all() as $id => $question ) {
			$fits[] = "{$id}: {$question['fits']}";
		}
		$tagline = (string) \get_bloginfo( 'description' );
		$string  = static fn( string $description ): array => [
			'type'        => 'string',
			'description' => $description,
		];

		return [
			'task'       => implode(
				"\n",
				[
					null === $titles
						? 'Plan a small website for a business or group that has none yet. <site_data> holds the sentence its owner wrote and the name of the site.'
						: 'Plan a new look for the website of a business or group, which has pages. <site_data> holds the sentence its owner wrote, the name of the site and the titles of the pages that will be written again. Plan no page that one of those titles covers.',
					'- business: what it is, in a few words. summary: one sentence about what the site should do.',
					'- questions: the IDs of up to 3 of these questions that would help most to write this site:',
					...$fits,
					'- pages: up to 8 pages, each with a kind (' . implode( ', ', array_keys( SetupQuestions::kinds() ) ) . '), a short title and a one-line purpose. Plan only pages this business needs. Never a page about privacy, terms or cookies.',
					'- Write business, summary, titles and purposes in the language of the site.',
				]
			),
			'data'       => [
				'sentence'    => $sentence,
				'site_name'   => (string) \get_bloginfo( 'name' ),
				'tagline'     => \in_array( $tagline, [ 'Just another WordPress site', \__( 'Just another WordPress site', 'default' ) ], true ) ? '' : $tagline, // phpcs:ignore WordPress.WP.I18n.TextDomainMismatch -- WordPress's own default tagline.
				'woocommerce' => \class_exists( 'WooCommerce' ),
			] + ( null === $titles ? [] : [ 'pages' => $titles ] ),
			'schema'     => [
				'type'                 => 'object',
				'properties'           => [
					'business'  => $string( 'At most 60 characters.' ),
					'summary'   => $string( 'At most 200 characters.' ),
					'questions' => [
						'type'  => 'array',
						'items' => [
							'type' => 'string',
							'enum' => SetupQuestions::ids(),
						],
					],
					'pages'     => [
						'type'  => 'array',
						'items' => [
							'type'                 => 'object',
							'properties'           => [
								'kind'    => [
									'type' => 'string',
									'enum' => array_keys( SetupQuestions::kinds() ),
								],
								'title'   => $string( 'At most 60 characters.' ),
								'purpose' => $string( 'At most 120 characters.' ),
							],
							'required'             => [ 'kind', 'title', 'purpose' ],
							'additionalProperties' => false,
						],
					],
				],
				'required'             => [ 'business', 'summary', 'questions', 'pages' ],
				'additionalProperties' => false,
			],
			'check'      => [ self::class, 'check' ],
			'max_tokens' => 1200,
		];
	}

	/**
	 * The AI's answer, cut down to what may be used.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed> $answer What the AI sent.
	 * @return array{business: string, summary: string, questions: string[], pages: array<int, array{kind: string, title: string, purpose: string}>}|WP_Error
	 *         An error, in English for the AI, when there is no page to use.
	 */
	public static function check( array $answer ): array|WP_Error {
		$kinds  = SetupQuestions::kinds();
		$home   = null;
		$last   = null;
		$others = [];
		foreach ( (array) ( $answer['pages'] ?? [] ) as $page ) {
			$title = self::line( \is_array( $page ) ? ( $page['title'] ?? '' ) : '', 60 );
			if ( '' === $title || 1 === preg_match( self::NOT_PLANNED, $title ) ) {
				continue;
			}
			$kind  = \is_string( $page['kind'] ?? null ) && isset( $kinds[ $page['kind'] ] ) ? $page['kind'] : 'other';
			$clean = [
				'kind'    => $kind,
				'title'   => $title,
				'purpose' => self::line( $page['purpose'] ?? '', 120 ),
			];
			if ( 'home' === $kind ) {
				$home ??= $clean;
			} elseif ( 'contact' === $kind ) {
				$last ??= $clean;
			} else {
				$others[ \mb_strtolower( $title ) ] = $clean;
			}
		}
		if ( null === $home && null === $last && ! $others ) {
			return new WP_Error( 'plume_pro_plan', 'Give the pages of the site, each with a title.' );
		}

		$questions = array_values( array_intersect( array_unique( array_filter( (array) ( $answer['questions'] ?? [] ), 'is_string' ) ), SetupQuestions::ids() ) );

		return [
			'business'  => self::line( $answer['business'] ?? '', 60 ),
			'summary'   => self::line( $answer['summary'] ?? '', 200 ),
			'questions' => $questions ? \array_slice( $questions, 0, self::MAX_QUESTIONS ) : SetupQuestions::STANDARD,
			'pages'     => [
				$home ?? [ 'kind' => 'home' ] + $kinds['home'],
				...\array_slice( array_values( $others ), 0, self::MAX_PAGES - 2 ),
				$last ?? [ 'kind' => 'contact' ] + $kinds['contact'],
			],
		];
	}

	/**
	 * The plan used when the AI gives nothing usable, so that the set-up goes on.
	 *
	 * @since NEXT_VERSION
	 * @return array{business: string, summary: string, questions: string[], pages: array<int, array{kind: string, title: string, purpose: string}>}
	 */
	public static function fallback(): array {
		$kinds = SetupQuestions::kinds();

		return [
			'business'  => '',
			'summary'   => '',
			'questions' => SetupQuestions::STANDARD,
			'pages'     => array_map(
				static fn( string $kind ): array => [ 'kind' => $kind ] + $kinds[ $kind ],
				[ 'home', 'about', 'services', 'contact' ]
			),
		];
	}

	/**
	 * Add a page under the next free name. Nothing is added once the set-up is full.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup   Set-up.
	 * @param string               $kind    Kind of page.
	 * @param string               $title   Title.
	 * @param string               $purpose What it is for.
	 * @param bool                 $added   Whether the person added it. A rule never drops such a page.
	 * @param bool                 $ruled   Whether an answer added it.
	 * @return array<string, mixed> The set-up.
	 */
	public static function with_page( array $setup, string $kind, string $title, string $purpose, bool $added = false, bool $ruled = false ): array {
		if ( \count( $setup['pages'] ) < self::MAX_STORED ) {
			$setup['pages'][ 'p' . ( \count( $setup['pages'] ) + 1 ) ] = [
				'kind'       => $kind,
				'title'      => $title,
				'purpose'    => $purpose,
				'added'      => $added,
				'ruled'      => $ruled,
				// What the person ticked by hand, null while they have not.
				'ticked'     => $added ? true : null,
				'wanted'     => true,
				'state'      => 'planned',
				'claim'      => '',
				'claimed_at' => 0,
				'sections'   => [],
				'to_check'   => [],
				'credits'    => 0,
				'post_id'    => 0,
				'path'       => '',
				// Page name => address as the draft's links were written.
				'linked'     => [],
				'hash'       => '',
			] + SetupStore::PAGE_EXISTING;
		}

		return $setup;
	}

	/**
	 * Which pages are wanted, after the answers or the ticks have changed. Worked out afresh each
	 * time, so that a changed answer undoes its rule. A tick made by hand wins, and Home stays.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, mixed> $setup Set-up.
	 * @return array<string, mixed> The set-up.
	 */
	public static function apply_rules( array $setup ): array {
		$effects = SetupQuestions::effects( $setup['answers'] );
		$kinds   = SetupQuestions::kinds();
		foreach ( array_diff( $effects['add'], array_column( $setup['pages'], 'kind' ) ) as $kind ) {
			// The site may have the page without it being one of those offered.
			if ( 'existing' === ( $setup['kind'] ?? 'new' ) && SiteReader::has_page( $kinds[ $kind ]['title'] ) ) {
				continue;
			}
			$setup = self::with_page( $setup, $kind, $kinds[ $kind ]['title'], $kinds[ $kind ]['purpose'], false, true );
		}
		// On a site with pages nothing is ticked for the person that they did not ask for: a new page
		// only when an answer asks for it. A page that exists has its tick from when it was offered.
		$existing = 'existing' === ( $setup['kind'] ?? 'new' );
		foreach ( $setup['pages'] as &$page ) {
			$page['wanted'] = ( ! $existing && 'home' === $page['kind'] ) || ( $page['ticked'] ?? (
				! \in_array( $page['kind'], $effects['drop'], true )
				&& ( ! ( $existing || $page['ruled'] ) || \in_array( $page['kind'], $effects['add'], true ) )
			) );
		}
		unset( $page );

		return $setup;
	}

	/**
	 * The pages in the order of the site: Home, the others as they came, Contact.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array<string, mixed>> $pages Name => page.
	 * @return array<string, array<string, mixed>>
	 */
	public static function ordered( array $pages ): array {
		$rank  = static fn( array $page ): int => [
			'home'    => 0,
			'contact' => 2,
		][ $page['kind'] ] ?? 1;
		$names = array_keys( $pages );
		usort(
			$names,
			static fn( string $a, string $b ): int => [ $rank( $pages[ $a ] ), (int) substr( $a, 1 ) ] <=> [ $rank( $pages[ $b ] ), (int) substr( $b, 1 ) ]
		);

		return array_replace( array_flip( $names ), $pages );
	}

	/**
	 * A set-up with a cleaned plan in it.
	 *
	 * @param array<string, mixed>             $setup   Set-up.
	 * @param array<string, mixed>             $plan    From check() or fallback().
	 * @param array<int, array<string, mixed>> $offered On a site with pages, from SiteReader::offered().
	 * @return array<string, mixed>
	 */
	private static function planned( array $setup, array $plan, array $offered = [] ): array {
		$setup['business']  = $plan['business'];
		$setup['summary']   = $plan['summary'];
		$setup['questions'] = $plan['questions'];
		if ( 'existing' === $setup['kind'] ) {
			// The pages offered keep their titles. Of the plan, only what no page covers is added.
			$front = SiteReader::front_id();
			$kinds = [];
			foreach ( $offered as $page ) {
				$kinds[] = $page['id'] === $front ? 'home' : 'other';
			}
			$setup = SiteReader::with_pages( $setup, $offered, $kinds, $plan['pages'] );
		} else {
			foreach ( $plan['pages'] as $page ) {
				$setup = self::with_page( $setup, $page['kind'], $page['title'], $page['purpose'] );
			}
		}

		return self::apply_rules( $setup );
	}

	/**
	 * One line of plain words, short enough.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value  What was sent.
	 * @param int   $length Most characters.
	 * @return string
	 */
	public static function line( mixed $value, int $length ): string {
		if ( ! \is_string( $value ) ) {
			return '';
		}

		// Square brackets would read as a shortcode in a page title.
		return trim( \mb_substr( str_replace( [ '<', '>', '[', ']' ], '', \sanitize_text_field( $value ) ), 0, $length ) );
	}
}
