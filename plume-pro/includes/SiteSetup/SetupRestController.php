<?php
/**
 * REST routes of the set-up of a new site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

use Plume\Extension\Pages;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The routes of `plume-pro/v1/site-setup`.
 *
 * Every route needs `edit_pages` and `publish_pages`. Anything but reading also needs the set-up to
 * be this person's, and starting again may be done by someone with `manage_options` too. Page names
 * come from the stored set-up and no route takes a post ID.
 *
 * Every answer is the whole state (SetupState). A change carries `version`, and an old one is
 * answered 409 with the newer state in the error's `data.state`, as every refused change is.
 *
 * @since NEXT_VERSION
 */
final class SetupRestController {

	private const API_NAMESPACE = 'plume-pro/v1';
	private const ROUTE         = '/site-setup';

	/**
	 * Fields of /choices besides `version` and `asked`.
	 */
	private const CHOICES = [ 'design', 'pages', 'added', 'menu', 'front', 'sample_page' ];

	/**
	 * Register the routes.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public static function register_routes(): void {
		$own     = [ self::class, 'may_change' ];
		$version = [
			'type'     => 'integer',
			'required' => true,
		];
		$boolean = [ 'type' => 'boolean' ];

		\register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE,
			[
				[
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => [ self::class, 'show' ],
					'permission_callback' => [ self::class, 'may_read' ],
				],
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, 'start' ],
					'permission_callback' => $own,
					'args'                => [
						'sentence' => [
							'type'     => 'string',
							'required' => true,
						],
					],
				],
				[
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => [ self::class, 'start_again' ],
					'permission_callback' => [ self::class, 'may_start_again' ],
					'args'                => [
						'version' => $version,
						'trash'   => $boolean,
					],
				],
			]
		);
		$post   = static function ( string $path, string $callback, string $permission, array $args = [] ): void {
			\register_rest_route(
				self::API_NAMESPACE,
				self::ROUTE . $path,
				[
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => [ self::class, $callback ],
					'permission_callback' => [ self::class, $permission ],
					'args'                => $args,
				]
			);
		};
		$object = [
			'type'     => 'object',
			'required' => true,
		];
		$post( '/read', 'read', 'may_change' );
		$post(
			'/answers',
			'answers',
			'may_change',
			[
				'version'  => $version,
				'answers'  => $object,
				'sentence' => [ 'type' => 'string' ],
			]
		);
		$post(
			'/pages/(?P<name>p[0-9]{1,2})',
			'write',
			'may_change',
			[
				'again' => $boolean,
				'hash'  => [ 'type' => 'string' ],
			]
		);
		$post(
			'/pages/(?P<name>p[0-9]{1,2})/details',
			'details',
			'may_change',
			[
				'version' => $version,
				'details' => $object,
			]
		);
		$post( '/drafts', 'drafts', 'may_change', [ 'version' => $version ] );
		$post(
			'/publish',
			'publish',
			'may_change',
			[
				'version'     => $version,
				'hashes'      => $object,
				'front'       => $boolean,
				'menu'        => $boolean,
				'sample_page' => $boolean,
				'gaps_seen'   => $boolean,
			]
		);
		$post(
			'/undo',
			'undo',
			'may_undo',
			[
				'version' => [ 'type' => 'integer' ],
				'trash'   => $boolean,
			]
		);
		$post( '/hide', 'hide', 'may_undo' );
		$post(
			'/choices',
			'choices',
			'may_change',
			[
				'version'     => [ 'type' => 'integer' ],
				'design'      => [ 'type' => 'string' ],
				'pages'       => [ 'type' => 'object' ],
				'added'       => [ 'type' => 'object' ],
				'menu'        => $boolean,
				'front'       => $boolean,
				'sample_page' => $boolean,
				'asked'       => $boolean,
			]
		);
		\register_rest_route(
			self::API_NAMESPACE,
			self::ROUTE . '/preview/(?P<name>p[0-9]{1,2})',
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ self::class, 'preview' ],
				'permission_callback' => $own,
				'args'                => array_fill_keys( [ 'look', 'today', ...FrameView::ADJUSTMENTS ], [ 'type' => 'string' ] ),
			]
		);
	}

	/**
	 * Whether the person may read the state.
	 *
	 * @since NEXT_VERSION
	 * @return true|WP_Error
	 */
	public static function may_read(): bool|WP_Error {
		return SiteSetup::may_use()
			? true
			: new WP_Error( 'rest_forbidden', \__( 'You are not allowed to set up this site.', 'plume-pro' ), [ 'status' => \rest_authorization_required_code() ] );
	}

	/**
	 * Whether the person may change the set-up: theirs, or none yet.
	 *
	 * @since NEXT_VERSION
	 * @return true|WP_Error
	 */
	public static function may_change(): bool|WP_Error {
		$allowed = self::may_read();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$setup = SetupStore::read();

		return null === $setup || \get_current_user_id() === (int) $setup['user'] ? true : SetupStore::someone_else();
	}

	/**
	 * Whether the person may put the published pages back: every right the record needs, whoever
	 * published them.
	 *
	 * @since NEXT_VERSION
	 * @return true|WP_Error
	 */
	public static function may_undo(): bool|WP_Error {
		$allowed = self::may_read();
		if ( true !== $allowed ) {
			return $allowed;
		}
		$record = SetupStore::read_record();

		return null === $record || Publisher::may_undo( $record )
			? true
			: new WP_Error( 'rest_forbidden', \__( 'An administrator can put everything back.', 'plume-pro' ), [ 'status' => \rest_authorization_required_code() ] );
	}

	/**
	 * Whether the person may start again.
	 *
	 * @since NEXT_VERSION
	 * @return true|WP_Error
	 */
	public static function may_start_again(): bool|WP_Error {
		return SiteSetup::may_use() && \current_user_can( 'manage_options' ) ? true : self::may_change();
	}

	/**
	 * GET /site-setup.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response The state.
	 */
	public static function show(): WP_REST_Response {
		return self::state();
	}

	/**
	 * POST /site-setup: start from a sentence, and plan.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `sentence`, 10 to 600 characters.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function start( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$sentence = SetupQuestions::plain( (string) $request->get_param( 'sentence' ) );
		$length   = \mb_strlen( $sentence );
		if ( $length < 10 || $length > 600 ) {
			return new WP_Error( 'plume_setup_sentence', \__( 'Write one or two sentences about your business, between 10 and 600 characters.', 'plume-pro' ), [ 'status' => 400 ] );
		}
		if ( null === SetupStore::read() ) {
			$refusal = SiteSetup::start_refusal();
			if ( null !== $refusal ) {
				return self::state( $refusal );
			}
		}
		SiteSetup::allow_time();

		return self::after( SitePlan::run( \get_current_user_id(), $sentence ) );
	}

	/**
	 * POST /site-setup/read: read a site that has pages.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function read(): WP_REST_Response|WP_Error {
		if ( null === SetupStore::read() ) {
			$refusal = SiteSetup::start_refusal();
			if ( null !== $refusal ) {
				return self::state( $refusal );
			}
		}
		if ( 'existing' !== SiteReader::kind() ) {
			return self::with_state( new WP_Error( 'plume_setup_new', \__( 'There are no pages here to read.', 'plume-pro' ), [ 'status' => 409 ] ) );
		}
		SiteSetup::allow_time();

		return self::after( SiteReader::run( \get_current_user_id() ) );
	}

	/**
	 * POST /site-setup/answers.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `version`, `answers`, and `sentence` to confirm what was
	 *                                 understood of a site that was read.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function answers( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::change(
			$request,
			static function ( array &$setup ) use ( $request ): ?WP_Error {
				if ( ! $setup['pages'] ) {
					return new WP_Error( 'plume_setup_unplanned', \__( 'Your pages have not been planned yet.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$sent     = (array) $request->get_param( 'answers' );
				$sentence = $request->get_param( 'sentence' );
				if ( $setup['read'] && ! $setup['understood'] ) {
					return self::confirm( $setup, $sentence, $sent );
				}
				if ( null !== $sentence ) {
					return new WP_Error( 'plume_setup_confirmed', \__( 'You have already checked what Plume understood.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$setup['answers'] = SetupQuestions::answer( $setup['questions'], $setup['answers'], $sent );
				$setup            = SitePlan::apply_rules( $setup );
				// The question about how people reach you is the last one. A site that was read is not
				// asked it, so its last question is the last one picked.
				$last = $setup['read']
					? \array_key_exists( (string) \end( $setup['questions'] ), $sent )
					: isset( $setup['answers'][ SetupQuestions::REACH ] );
				if ( 'business' === $setup['step'] && $last ) {
					$setup['step'] = 'design';
				}

				return null;
			}
		);
	}

	/**
	 * POST /site-setup/pages/{name}: write a page, or write it again.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `name`, `again`, and `hash`: with `again` on a page that is written
	 *                                 again, the hash the person saw.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function write( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$setup = SetupStore::read();
		if ( null === $setup ) {
			return SetupStore::none();
		}
		SiteSetup::allow_time();

		return self::after( PageWriter::write( $setup['id'], (string) $request['name'], (bool) $request->get_param( 'again' ), false, (string) $request->get_param( 'hash' ) ) );
	}

	/**
	 * POST /site-setup/pages/{name}/details: put a detail the person typed where new versions miss it.
	 *
	 * What is typed goes into every new version that misses a detail of that label, and counts as
	 * typed. No AI is asked, so it is free.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `name` of the page the box is on, `version`, and `details`: label => words.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function details( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::change(
			$request,
			static function ( array &$setup ) use ( $request ): ?WP_Error {
				$page = $setup['pages'][ (string) $request['name'] ] ?? null;
				if ( null === $page || ! Drafts::replaces( $page ) ) {
					return new WP_Error( 'plume_setup_none', \__( 'That page is not part of your set-up.', 'plume-pro' ), [ 'status' => 404 ] );
				}
				// A page being written would be stored over what is typed here.
				if ( PageWriter::writing( $setup ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'A page is still being written.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$filled = 0;
				foreach ( (array) $request->get_param( 'details' ) as $label => $words ) {
					// Brackets and tags go, so that what is typed stays words.
					$words = SitePlan::line( $words, 200 );
					if ( '' === $words ) {
						continue;
					}
					foreach ( $setup['pages'] as $name => $other ) {
						if ( Drafts::replaces( $other ) ) {
							$setup['pages'][ $name ] = PageWriter::filled( $other, (string) $label, $words, $filled );
						}
					}
				}

				return $filled ? null : new WP_Error( 'plume_setup_details', \__( 'Plume could not put that in. Write the page again, or leave it as it is.', 'plume-pro' ), [ 'status' => 400 ] );
			}
		);
	}

	/**
	 * POST /site-setup/drafts: make the drafts, or draw them again.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `version`.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function drafts( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		return self::after( Drafts::make( (int) $request->get_param( 'version' ) ) );
	}

	/**
	 * GET /site-setup/preview/{name}: a page as a document of its own, for a sandboxed frame,
	 * where a frame of the site cannot be shown or read.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `name`, and `look` with its adjustments as in the frame's address.
	 * @return WP_REST_Response|WP_Error `html`, the whole document.
	 */
	public static function preview( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$setup  = SetupStore::read();
		$design = $request->get_param( 'look' )
			? FrameView::design( (string) $request->get_param( 'look' ), static fn( string $setting ): string => (string) $request->get_param( $setting ) )
			: [];
		$name   = (string) $request['name'];
		$page   = null === $setup ? null : FrameView::page( $setup, $name, $design );
		if ( $page && $request->get_param( 'today' ) && Drafts::replaces( $setup['pages'][ $name ] ) ) {
			$page = [ 'post_id' => $setup['pages'][ $name ]['from'] ];
		}
		$html = null === $page ? '' : Pages::preview( $page );

		return '' === $html
			? new WP_Error( 'plume_setup_preview', \__( 'This page cannot be shown yet.', 'plume-pro' ), [ 'status' => 404 ] )
			: new WP_REST_Response( [ 'html' => $html ] );
	}

	/**
	 * POST /site-setup/publish.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `version`, `hashes`, and `front`, `menu`, `sample_page`, `gaps_seen`.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function publish( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		SiteSetup::allow_time();
		$choice = static function ( string $key ) use ( $request ): ?bool {
			$sent = $request->get_param( $key );

			return null === $sent ? null : (bool) $sent;
		};

		return self::after(
			Publisher::publish(
				[
					'version'     => (int) $request->get_param( 'version' ),
					'hashes'      => array_map( 'strval', array_filter( (array) $request->get_param( 'hashes' ), 'is_scalar' ) ),
					'front'       => $choice( 'front' ),
					'menu'        => $choice( 'menu' ),
					'sample_page' => $choice( 'sample_page' ),
					'gaps_seen'   => (bool) $request->get_param( 'gaps_seen' ),
				]
			)
		);
	}

	/**
	 * POST /site-setup/undo: put everything back.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `version`, where there is a set-up, and `trash`: move the drafts
	 *                                 to the bin, by the same rule as when starting again.
	 * @return WP_REST_Response|WP_Error The state, with `left`: what could not be put back, and
	 *         `trashed` and `kept`, both lists of titles.
	 */
	public static function undo( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$version = $request->get_param( 'version' );
		$got     = Publisher::undo( null === $version ? null : (int) $version, (bool) $request->get_param( 'trash' ) );

		return \is_wp_error( $got )
			? self::with_state( $got )
			: new WP_REST_Response( SetupState::build( SetupStore::read() ) + array_diff_key( $got, [ 'refusal' => null ] ) );
	}

	/**
	 * POST /site-setup/hide: "Don't show this again" about the published site. Putting back stays.
	 *
	 * @since NEXT_VERSION
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function hide(): WP_REST_Response|WP_Error {
		$got = SetupStore::locked(
			static function (): void {
				$record = SetupStore::read_record();
				if ( $record ) {
					SetupStore::save_record( [ 'hidden' => true ] + $record );
				}
			}
		);

		return \is_wp_error( $got ) ? self::with_state( $got ) : self::state();
	}

	/**
	 * POST /site-setup/choices.
	 *
	 * `asked: true` is Write my pages and keeps the names ticked at that moment. `asked: false`
	 * sent alone is Stop here: it needs no version and is always taken.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `version`, and any of `design`, `pages`, `added`, `menu`, `front`,
	 *                                 `sample_page`, `asked`.
	 * @return WP_REST_Response|WP_Error The state.
	 */
	public static function choices( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$asked = $request->get_param( 'asked' );
		$sent  = array_filter( self::CHOICES, static fn( string $key ): bool => null !== $request->get_param( $key ) );
		if ( false === $asked && ! $sent ) {
			return self::stop();
		}
		if ( null === $request->get_param( 'version' ) ) {
			return new WP_Error( 'rest_missing_callback_param', \__( 'The version is missing.', 'plume-pro' ), [ 'status' => 400 ] );
		}
		if ( true === $asked ) {
			$blocked = SiteSetup::blocked();
			if ( null !== $blocked ) {
				return self::state( $blocked );
			}
		}

		$answer = self::change(
			$request,
			static function ( array &$setup ) use ( $request, $asked ): ?WP_Error {
				return self::choose( $setup, $request, $asked );
			}
		);
		if ( ! \is_wp_error( $answer ) && null !== $asked ) {
			$setup = SetupStore::read();
			if ( $setup && $setup['asked'] ) {
				PageWriter::book( $setup['id'] );
			} else {
				PageWriter::cancel();
			}
		}

		return $answer;
	}

	/**
	 * DELETE /site-setup: start again.
	 *
	 * With `trash`, the owner's drafts still as they were built go to the bin. Nothing is deleted
	 * for good, so where the bin is switched off they stay. The answer names both. Someone else
	 * starting again leaves every draft. Refused while the AI is being waited for, so that a paid
	 * answer is not lost.
	 *
	 * @since NEXT_VERSION
	 * @param WP_REST_Request $request `version`, `trash`.
	 * @return WP_REST_Response|WP_Error The state, with `trashed` and `kept`, both lists of titles.
	 */
	public static function start_again( WP_REST_Request $request ): WP_REST_Response|WP_Error {
		$got = SetupStore::locked(
			static function () use ( $request ): array|WP_Error {
				$setup = SetupStore::read();
				if ( null === $setup ) {
					return SetupStore::none();
				}
				if ( \get_current_user_id() !== (int) $setup['user'] && ! \current_user_can( 'manage_options' ) ) {
					return SetupStore::someone_else();
				}
				if ( (int) $request->get_param( 'version' ) !== (int) $setup['version'] ) {
					return SetupStore::stale();
				}
				if ( PageWriter::writing( $setup ) || SetupStore::is_live( $setup['plan_claim'], (int) $setup['plan_claimed_at'] ) ) {
					return new WP_Error( 'plume_setup_writing', \__( 'The AI is still writing. Start again once it has finished.', 'plume-pro' ), [ 'status' => 409 ] );
				}
				$drafts = [
					'trashed' => [],
					'kept'    => [],
				];
				if ( \get_current_user_id() !== (int) $setup['user'] ) {
					// Their drafts stay, and the answer says which.
					$drafts['kept'] = array_values( array_map( [ Drafts::class, 'title' ], array_filter( $setup['pages'], static fn( array $page ): bool => null !== Drafts::post( $page ) ) ) );
				} elseif ( $request->get_param( 'trash' ) ) {
					$drafts = array_map( 'array_values', Drafts::trash( $setup['pages'] ) );
				}
				PageWriter::cancel();
				SetupStore::delete();

				return $drafts;
			}
		);

		return \is_wp_error( $got ) ? self::with_state( $got ) : new WP_REST_Response( SetupState::build( SetupStore::read() ) + $got );
	}

	/**
	 * "That's right": what was found on the site, as the person leaves it, becomes theirs.
	 *
	 * @param array<string, mixed> $setup    Set-up.
	 * @param mixed                $sentence The sentence as they leave it.
	 * @param array<mixed>         $sent     The boxes they sent, and `reach` => field => text.
	 * @return WP_Error|null
	 */
	private static function confirm( array &$setup, mixed $sentence, array $sent ): ?WP_Error {
		if ( ! \is_string( $sentence ) ) {
			return new WP_Error( 'plume_setup_unconfirmed', \__( 'Check what Plume understood about you first.', 'plume-pro' ), [ 'status' => 409 ] );
		}
		$sentence = \mb_substr( SetupQuestions::plain( $sentence ), 0, SetupQuestions::BOX_LIMIT );
		if ( '' !== trim( $sentence ) ) {
			$setup['sentence'] = trim( $sentence );
		}

		$values = \array_map( static fn( array $answer ): mixed => $answer['value'], $setup['answers'] );
		$reach  = \array_replace(
			(array) ( $values[ SetupQuestions::REACH ] ?? [] ),
			(array) ( $sent[ SetupQuestions::REACH ] ?? [] )
		);
		$boxes  = \array_diff_key( \array_replace( $values, \array_intersect_key( $sent, $values ) ), [ SetupQuestions::REACH => true ] );

		$setup['answers'] = SetupQuestions::answer( \array_keys( $boxes ), [], $boxes + [ SetupQuestions::REACH => $reach ] );
		// An emptied box was not right, so it is no longer said to stand on a page.
		$given               = $setup['answers'] + (array) $setup['answers'][ SetupQuestions::REACH ]['value'];
		$setup['found']      = \array_intersect_key( $setup['found'], $given );
		$setup['summary']    = $setup['sentence'];
		$setup['understood'] = true;
		$setup               = SitePlan::apply_rules( $setup );
		if ( 'business' === $setup['step'] && ! $setup['questions'] ) {
			$setup['step'] = 'design';
		}

		return null;
	}

	/**
	 * Stop here. A page being written now is still kept.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	private static function stop(): WP_REST_Response|WP_Error {
		$got = SetupStore::locked(
			static function (): ?WP_Error {
				$setup = SetupStore::read();
				if ( null === $setup ) {
					return SetupStore::none();
				}
				if ( \get_current_user_id() !== (int) $setup['user'] ) {
					return SetupStore::someone_else();
				}
				$setup['asked'] = [];
				SetupStore::save( $setup );
				PageWriter::cancel();

				return null;
			},
			true
		);

		return self::after( $got ?? [ 'refusal' => null ] );
	}

	/**
	 * Keep the choices of one request.
	 *
	 * @param array<string, mixed> $setup   Set-up.
	 * @param WP_REST_Request      $request Request.
	 * @param bool|null            $asked   Write my pages, or not.
	 * @return WP_Error|null
	 */
	private static function choose( array &$setup, WP_REST_Request $request, ?bool $asked ): ?WP_Error {
		$design = $request->get_param( 'design' );
		if ( null !== $design ) {
			// The one in use can always be kept, also where choosing is switched off.
			if ( ! Pages::use_design( $design ) && ( Pages::designs()['current'] ?? '' ) !== $design ) {
				return new WP_Error( 'plume_setup_design', \__( 'That design is not available.', 'plume-pro' ), [ 'status' => 400 ] );
			}
			$setup['design'] = $design;
			if ( \in_array( $setup['step'], [ 'business', 'design' ], true ) ) {
				$setup['step'] = 'pages';
			}
		}

		foreach ( (array) $request->get_param( 'pages' ) as $name => $ticked ) {
			$ticked = \rest_sanitize_boolean( $ticked );
			$page   = $setup['pages'][ $name ] ?? null;
			if ( null === $page || Drafts::wanted( $setup, $page ) === $ticked ) {
				continue;
			}
			// Ticked again after its draft was thrown away: it gets a new one from its kept words.
			if ( ! Drafts::replaces( $page ) && Drafts::thrown_away( $setup, $page ) ) {
				$setup['pages'][ $name ] = Drafts::without( $page );
			}
			$setup['pages'][ $name ]['ticked'] = $ticked;
		}

		$added = $request->get_param( 'added' );
		if ( null !== $added ) {
			$title = SitePlan::line( $added['title'] ?? '', 60 );
			if ( '' === $title ) {
				return new WP_Error( 'plume_setup_title', \__( 'Give the page a title.', 'plume-pro' ), [ 'status' => 400 ] );
			}
			if ( \count( $setup['pages'] ) >= SitePlan::MAX_STORED ) {
				return new WP_Error( 'plume_setup_full', \__( 'Your set-up holds as many pages as it can.', 'plume-pro' ), [ 'status' => 409 ] );
			}
			$setup = SitePlan::with_page( $setup, 'other', $title, SitePlan::line( $added['purpose'] ?? '', 120 ), true );
		}

		foreach ( [ 'menu', 'front', 'sample_page' ] as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$setup[ $key ] = (bool) $request->get_param( $key );
			}
		}
		$setup = SitePlan::apply_rules( $setup );

		if ( null !== $asked ) {
			$setup['asked'] = [];
			foreach ( $asked ? SitePlan::ordered( $setup['pages'] ) : [] as $name => $page ) {
				if ( $page['wanted'] && ! PageWriter::written( $page ) ) {
					$setup['asked'][] = $name;
					// The person is asking again, also for a page whose request was killed.
					$claimed = $setup['pages'][ $name ];
					if ( '' !== $claimed['claim'] && ! SetupStore::is_live( $claimed['claim'], (int) $claimed['claimed_at'] ) ) {
						$setup['cut']                     = true;
						$setup['pages'][ $name ]['claim'] = '';
						$setup['pages'][ $name ]['state'] = 'planned';
					}
				}
			}
		}

		return null;
	}

	/**
	 * Make one change the person asked for, under the lock, if they saw the set-up as it is.
	 *
	 * @param WP_REST_Request $request Request with `version`.
	 * @param callable        $work    Takes the set-up by reference. Returns a WP_Error to keep nothing.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function change( WP_REST_Request $request, callable $work ): WP_REST_Response|WP_Error {
		$got = SetupStore::locked(
			static function () use ( $request, $work ): ?WP_Error {
				$setup = SetupStore::read_for_change( (int) $request->get_param( 'version' ) );
				if ( \is_wp_error( $setup ) ) {
					return $setup;
				}
				if ( SetupStore::publishing( $setup ) ) {
					return SetupStore::published();
				}
				$error = $work( $setup );
				if ( null === $error ) {
					++$setup['version'];
					SetupStore::save( $setup );
				}

				return $error;
			}
		);

		return self::after( $got ?? [ 'refusal' => null ] );
	}

	/**
	 * The answer after a change.
	 *
	 * @param array<string, mixed>|WP_Error $got `refusal`, or why nothing was done.
	 * @return WP_REST_Response|WP_Error
	 */
	private static function after( array|WP_Error $got ): WP_REST_Response|WP_Error {
		return \is_wp_error( $got ) ? self::with_state( $got ) : self::state( $got['refusal'] );
	}

	/**
	 * The state as an answer.
	 *
	 * @param array{code: string, message: string, url: string}|null $refusal Why the request did not go through.
	 * @return WP_REST_Response
	 */
	private static function state( ?array $refusal = null ): WP_REST_Response {
		return new WP_REST_Response( SetupState::build( SetupStore::read(), $refusal ) );
	}

	/**
	 * An error that carries the state as it is now, for the screen to show.
	 *
	 * @param WP_Error $error Error with a status.
	 * @return WP_Error
	 */
	private static function with_state( WP_Error $error ): WP_Error {
		$error->add_data( (array) $error->get_error_data() + [ 'state' => SetupState::build( SetupStore::read() ) ] );

		return $error;
	}
}
