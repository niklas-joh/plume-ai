<?php
/**
 * Writing, saving and publishing pages for an add-on.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Extension;

use Plume\Admin\ScreenAssets;
use Plume\Content\LayoutGuard;
use Plume\PageEdit\PageWrites;
use Plume\PageEdit\PublicWords;
use Plume\PageKit\DesignSettings;
use Plume\PageMake\FrontFrame;
use Plume\PageMake\NewVersion;
use Plume\PageMake\PageAuthor;
use Plume\PageMake\PageBuilder;
use Plume\PageMake\PageCreation;
use Plume\PageMake\PageLinks;
use Plume\PageMake\PageLooks;
use Plume\PageMake\PageMaker;
use Plume\PageMake\PagePreview;
use Plume\PageMake\PageReplacement;
use Plume\PageMake\SamplePage;
use Plume\PageMake\PageSource;
use Plume\PageMake\PageTools;
use Plume\PageMake\ThemePages;
use Plume\PageMake\WrittenWords;
use Plume\Tiers\CreditStatus;
use Plume\Tools\ToolPermissions;
use Plume\Tools\ToolRegistry;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Pages, one at a time, on the same path as a page made in chat (capability 'pages.make').
 *
 * What the caller must check: every method acts as the signed-in person and checks what that person
 * may do. It does not check that they meant to ask. An add-on calls these only from a request that
 * carried its own nonce, or from a task that switched to a person it chose itself, never one a
 * request named. An add-on is trusted code on the site.
 *
 * A refusal is any returned array with a `code`, with a `message` for the person and, where the AI
 * was asked, the `credits` it used. The codes do not change:
 *
 * - `not_allowed`: this person may not do this, or there is no such page for them.
 * - `writes_off`: changes, page creation or publishing are switched off in the settings.
 * - `no_connection`: no way to reach an AI has been chosen or set up.
 * - `no_tools`: the AI in use cannot write a page.
 * - `out_of_credits`: the monthly credits are used up.
 * - `connection_failed`: the request to the AI did not go through, and `message` says why. Some
 *   causes pass. Others, such as a refused key or a blocked hosting location, stay until the site
 *   owner puts them right, so do not keep repeating the request on your own.
 * - `service_fault`: the AI service failed by itself. It may pass.
 * - `no_answer`: the AI gave nothing that could be used.
 * - `edited`: somebody has changed the page since it was built.
 * - `published`: the page is live, or will be on its date.
 * - `locked`: somebody else has the page open in the editor.
 * - `page_builder`: a page builder keeps its own copy of the page.
 * - `would_alter`: WordPress would not save the page or its title as given, or it cannot be built.
 * - `not_a_draft`: the page is not a plain draft (pending, private, dated ahead, binned or with a password).
 * - `not_put_aside`: set_status() did not take this page offline, or it has changed since.
 * - `in_use`: the page is the front page or the posts page.
 * - `changed`: the page is not as it was when it was read.
 * - `unsaved`: the page has changes waiting that are not saved.
 * - `not_published`: the page is not published.
 * - `not_public`: the page has a password, or a visitor does not get its words.
 * - `template`: the page has a template of its own.
 * - `too_long`: the page holds more than one answer can write again.
 * - `gaps`: details are still to be filled in.
 *
 * A refusal with `page_builder` also has `builder`, the builder's name.
 *
 * Nothing here ever publishes a page except publish(), and set_status() for a page it took offline
 * itself. There is no way to write over a page that somebody has edited, with one exception:
 * replace() writes a new version over a published page, and put_back() undoes it (capability
 * 'pages.replace').
 *
 * @since NEXT_VERSION
 */
final class Pages {

	/**
	 * Post meta marking a page that set_status() took offline.
	 */
	private const ASIDE = '_plume_page_aside';

	/**
	 * Why this person cannot make pages on this site now. Spends and changes nothing.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}|null Null when they can. Codes `not_allowed` and `writes_off`.
	 */
	public static function refusal(): ?array {
		$user_id = \get_current_user_id();
		if ( ! $user_id ) {
			return PageAuthor::no( 'not_allowed', \__( 'Sign in to make pages.', 'plume' ) );
		}
		$reason = PageCreation::refusal( $user_id );
		if ( null === $reason ) {
			return null;
		}
		$off = [ PageCreation::SWITCHED_OFF, ToolRegistry::UNAVAILABLE_WRITE_TOOLS_OFF, ToolRegistry::UNAVAILABLE_PERMISSION_NEVER ];

		return PageAuthor::no( \in_array( $reason, $off, true ) ? 'writes_off' : 'not_allowed', PageCreation::message( $reason ) );
	}

	/**
	 * Whether an answer an AI says it found on a page stands there: the same whole words in the same
	 * order, in any case, with punctuation between two digits counted. A list is taken apart at commas
	 * and line ends, and each part must stand there. An email address, phone number or web address in
	 * the answer must besides be one that is in the words as a whole. Reads and changes nothing.
	 *
	 * @since NEXT_VERSION
	 * @param string $answer The answer.
	 * @param string $words  The page's words.
	 * @return bool
	 */
	public static function stands_in( string $answer, string $words ): bool {
		return WrittenWords::stands_in( $answer, $words );
	}

	/**
	 * Some words without the email addresses, phone numbers and web addresses written in them, by the
	 * rule that write() judges its words by. Reads and changes nothing.
	 *
	 * @since NEXT_VERSION
	 * @param string $words Words.
	 * @return string
	 */
	public static function without_addresses( string $words ): string {
		return WrittenWords::without_addresses( $words );
	}

	/**
	 * Whether some words stand on the home page as a visitor gets it, so that naming them tells
	 * nothing that is not public.
	 *
	 * Asks the site for its home page, once in a request, so call it only for something a person
	 * asked for.
	 *
	 * @since NEXT_VERSION
	 * @param string $words Words, such as a page's title.
	 * @return bool
	 */
	public static function on_home_page( string $words ): bool {
		return PublicWords::on_home( $words );
	}

	/**
	 * Why no page can be published here now, whoever asks and whichever page: changes or publishing
	 * are switched off in the settings.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}|null Null when they can be. Code `writes_off`.
	 */
	public static function publish_refusal(): ?array {
		return ToolPermissions::writes_are_on() && ! ToolPermissions::publishing_is_off( 'publish' )
			? null
			: PageAuthor::no( 'writes_off', \__( 'Publishing is switched off in the Plume settings.', 'plume' ) );
	}

	/**
	 * Why the chosen connection cannot write a page now. Asks no AI.
	 *
	 * @since NEXT_VERSION
	 * @return array{code: string, message: string}|null Null when it can. Codes `no_connection`, `no_tools` and
	 *         `connection_failed`.
	 */
	public static function writing_refusal(): ?array {
		return PageAuthor::writing_refusal();
	}

	/**
	 * Whether writing a page spends the site's Plume credits.
	 *
	 * @since NEXT_VERSION
	 * @return bool False where the site's own AI account pays.
	 */
	public static function uses_credits(): bool {
		return CreditStatus::is_metered();
	}

	/**
	 * Credits left this month.
	 *
	 * @since NEXT_VERSION
	 * @return int|null Null when pages spend no credits, the site has no limit, or the person may not
	 *         edit pages.
	 */
	public static function credits_left(): ?int {
		return \current_user_can( 'edit_pages' ) && CreditStatus::is_metered() ? ( CreditStatus::left()['left'] ?? null ) : null;
	}

	/**
	 * The designs a page can be drawn in, and the one this person uses now.
	 *
	 * @since NEXT_VERSION
	 * @return array{current: string, designs: array<int, array{id: string, name: string, swatch: string, settings: array<string, string>, sample: string}>}|array{code: string, message: string}
	 *         `settings` holds `style`, `colour`, `corners`, `spacing` and `headings`. `sample` is the
	 *         address of an example page in this design, to frame on the site itself, or '' where it
	 *         cannot be drawn. Code `not_allowed`.
	 */
	public static function designs(): array {
		if ( ! \current_user_can( 'edit_pages' ) ) {
			return PageAuthor::no( 'not_allowed', \__( 'Your account is not allowed to create pages.', 'plume' ) );
		}
		$ids     = PageLooks::enabled() ? PageLooks::ids() : [ PageLooks::choose() ];
		$samples = SamplePage::addresses();
		$designs = [];
		foreach ( $ids as $id ) {
			$settings  = PageLooks::settings( $id );
			$designs[] = [
				'id'       => $id,
				'name'     => PageLooks::name( $id ),
				'swatch'   => PageLooks::swatch( $settings['colour'] ),
				'settings' => $settings,
				'sample'   => self::sample( $samples, $settings ),
			];
		}

		return [
			'current' => PageLooks::choose(),
			'designs' => $designs,
		];
	}

	/**
	 * The example page in one design: its look's address with its adjustments.
	 *
	 * @param array<string, string> $samples  Look => address, from SamplePage.
	 * @param array<string, string> $settings The design.
	 * @return string '' where the look has no sample.
	 */
	private static function sample( array $samples, array $settings ): string {
		$url = $samples[ $settings['style'] ] ?? '';
		foreach ( '' === $url ? [] : $settings as $key => $value ) {
			if ( 'style' !== $key && '' !== $value ) {
				$url .= "&plume_{$key}=" . rawurlencode( $value );
			}
		}

		return $url;
	}

	/**
	 * Keep a design as this person's choice for their next page.
	 *
	 * @since NEXT_VERSION
	 * @param string $id An `id` from designs().
	 * @return bool False when the person may not, the design is not there or the choice is switched off.
	 */
	public static function use_design( string $id ): bool {
		if ( ! \current_user_can( 'edit_pages' ) || ! PageLooks::enabled() || ! \in_array( $id, PageLooks::ids(), true ) ) {
			return false;
		}
		PageLooks::remember( $id );

		return true;
	}

	/**
	 * Register the design window, for an add-on's screen to enqueue.
	 *
	 * Call it on `admin_enqueue_scripts`, then enqueue the handle as a script and as a style. The
	 * script gives `window.plumeDesigner.open( { design, previews, onUsed } )`: `design` is an `id`
	 * from designs(), `previews` an address by look, each with a query string, shown in place of
	 * Plume's sample page, and `onUsed` is called with the design's ID and `{ name, swatch }`.
	 *
	 * @since NEXT_VERSION
	 * @return string The handle, or '' when this person cannot make pages.
	 */
	public static function designer(): string {
		return null === self::refusal() ? ScreenAssets::register( 'designer', [ 'wp-components' ] ) : '';
	}

	/**
	 * Ask the AI one question and get one structured answer. Billed as chat.
	 *
	 * The site's language and writing voice are added, and `data` is sent apart from the task and
	 * marked as never being an instruction. A first answer that `check` refuses is sent back once.
	 *
	 * @since NEXT_VERSION
	 * @param array $question {
	 *     The question.
	 *
	 *     @type string   $task       Instructions to the AI, in plain English.
	 *     @type array    $data       What it is told, sent as JSON.
	 *     @type array    $schema     JSON Schema of the answer, an object.
	 *     @type callable $check      Takes the answer as an array. Returns it cleaned, or a WP_Error whose
	 *                                message the AI is told. Never trust an answer it has not passed.
	 *     @type int      $max_tokens Optional. Longest answer, at most 2500.
	 * }
	 * @return array{answer: mixed, credits: int}|array{code: string, message: string, credits?: int}
	 *         `answer` is what `check` returned. Codes as refusal() and writing_refusal(), `out_of_credits`,
	 *         `connection_failed` and `no_answer`.
	 */
	public static function ask( array $question ): array {
		$refusal = self::refusal() ?? self::writing_refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$check = $question['check'] ?? null;
		if ( ! \is_callable( $check ) ) {
			\_doing_it_wrong( __METHOD__, 'A question needs a callable `check`.', \esc_html( PLUME_VERSION ) );
			return PageAuthor::no( 'no_answer', PageAuthor::no_answer() );
		}
		return PageAuthor::ask( $question, $check );
	}

	/**
	 * Whether a published page may be given a new version by this person. Sends nothing.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array{title: string, hash: string, as_built: bool}|array{code: string, message: string, builder?: string}
	 *         `hash` is of the content. `as_built` is whether that is still what Plume built. Codes
	 *         `not_allowed`, `writes_off`, `not_published`, `not_public`, `in_use`, `page_builder`,
	 *         `template` and `would_alter`.
	 */
	public static function page_state( int $post_id ): array {
		$post = PageReplacement::page( $post_id );
		if ( \is_array( $post ) ) {
			return $post;
		}
		$meta = \get_post_meta( $post_id, PageMaker::META, true );
		$hash = md5( $post->post_content );

		return [
			'title'    => \wp_strip_all_tags( $post->post_title ),
			'hash'     => $hash,
			'as_built' => \is_array( $meta ) && ( $meta['built'] ?? '' ) === $hash,
		];
	}

	/**
	 * The words of a published page, when a visitor gets them. Requests the page from the site
	 * itself, so call it only for something a person asked for.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array{title: string, words: string, too_long: bool, links_lost: string[]}|array{code: string, message: string}
	 *         `words` leave out what stands in shortcodes and hold no link addresses, except email
	 *         addresses and phone numbers, as `[words](tel:...)`. `too_long` is whether write() would
	 *         refuse the page for its length. `links_lost` has the words (or else the address) of each
	 *         link that a new version cannot keep. A page too large to read at all is not asked for and has
	 *         no `words` or `links_lost`. Codes `not_allowed`, `not_published`, `not_public` and
	 *         `page_builder`.
	 */
	public static function page_words( int $post_id ): array {
		$post = PageReplacement::readable( $post_id );
		if ( \is_array( $post ) ) {
			return $post;
		}
		// Reading takes ever longer as the content grows, so one this large is not read at all.
		if ( NewVersion::too_large( $post->post_content ) ) {
			return [
				'title'      => \wp_strip_all_tags( $post->post_title ),
				'words'      => '',
				'too_long'   => true,
				'links_lost' => [],
			];
		}
		if ( ! PublicWords::seen( $post ) ) {
			return PageAuthor::no( 'not_public', \__( 'Plume could not see the words of this page the way a visitor does, so it leaves it as it is.', 'plume' ) );
		}
		$read = NewVersion::read( $post->post_content, true );

		return [
			'title'      => \wp_strip_all_tags( $post->post_title ),
			'words'      => NewVersion::told( $post->post_content ),
			'too_long'   => NewVersion::too_long( $read['words'], $post->post_content ),
			'links_lost' => $read['lost'],
		];
	}

	/**
	 * Have the AI write the sections of one page. Nothing is saved. Billed as chat.
	 *
	 * The answer links to other pages as `/plume-page-<name>/`, which fill(), show() and preview()
	 * turn into addresses. A web address, email address or phone number that is not in `known` is
	 * never linked or written: the first such answer is sent back, a second is mended.
	 *
	 * @since NEXT_VERSION
	 * @param array $page {
	 *     The page to write.
	 *
	 *     @type string $title   Its title.
	 *     @type string $purpose What it is for, in a sentence.
	 *     @type array  $data    What else the AI is told, sent as JSON. A `left_out` entry in it, a list of
	 *                           names of details the person was asked for and did not give, is written
	 *                           around: never mentioned, and no placeholder stands in for it.
	 *     @type array  $links   Pages it may link to: name (letters, digits, `-`, `_`) => title.
	 *     @type string $known   What the person typed themselves, and nothing an AI or the library supplied.
	 *     @type int    $post_id Optional. A published page to write a new version of. It is read here: its
	 *                           title stands for `title`, its words are sent as `page_today`, and its
	 *                           links are named `k1`, `k2` and so on, so a name of that form in `links` is
	 *                           left out. `left_out` in `data` is not sent.
	 *     @type string $seen    Optional, with `post_id`: a `hash` from page_state(). Refused when the page
	 *                           has changed since.
	 * }
	 * @return array{sections: array<int, mixed>, to_check: array<int, array{label: string, text: string}>, credits: int}|array{code: string, message: string, credits?: int}
	 *         `sections` in the shape fill() takes. `to_check` lists what the person still has to fill
	 *         in. Codes as ask(). With `post_id` also `hash` of the content that was read, `paths`
	 *         (name => address of the page's own links, to merge into `links` for show() and replace()),
	 *         `links_left` (the words of the links the new version will not have: by name where the
	 *         answer left one out, then those that could not be kept) and `figures` (numbers
	 *         that are neither on the page nor typed); and the codes of page_state() and page_words(),
	 *         `locked`, `unsaved`, `changed` and `too_long`.
	 */
	public static function write( array $page ): array {
		$refusal = self::refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		if ( ! isset( $page['post_id'] ) ) {
			return self::writing_refusal() ?? PageAuthor::write( $page );
		}

		$post = PageReplacement::page( (int) $page['post_id'] );
		if ( \is_array( $post ) ) {
			return $post;
		}
		$refusal = PageReplacement::busy( $post );
		if ( null === $refusal && isset( $page['seen'] ) && md5( $post->post_content ) !== $page['seen'] ) {
			$refusal = PageReplacement::changed();
		}
		$refusal ??= self::writing_refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$today = self::page_words( $post->ID );
		if ( isset( $today['code'] ) ) {
			return $today;
		}
		if ( $today['too_long'] ) {
			return PageAuthor::no( 'too_long', \__( 'This page is too long to write again in one go, so it was left as it is.', 'plume' ) );
		}

		$read    = NewVersion::read( $post->post_content, true );
		$written = PageAuthor::write(
			$page,
			[
				'title'   => $today['title'],
				'content' => $post->post_content,
			] + $read
		);
		if ( isset( $written['code'] ) ) {
			return $written;
		}
		// A picture's or form's number is no figure of the page.
		$known = (string) preg_replace( '/\[(?:picture|form) \d+/', '[', $read['words'] );

		return $written + [
			'hash'       => md5( $post->post_content ),
			'paths'      => $read['paths'],
			'links_left' => array_merge( NewVersion::links_left( $written['sections'], $read['labels'] ), $read['lost'] ),
			'figures'    => WrittenWords::figures( $written['sections'], implode( "\n", [ $today['title'], $known, (string) ( $page['known'] ?? '' ) ] ) ),
		];
	}

	/**
	 * Whether a new version may be written over a published page now. Saves nothing.
	 *
	 * @since NEXT_VERSION
	 * @param int   $post_id Page.
	 * @param array $page {
	 *     The new version: what show() takes, and these two.
	 *
	 *     @type array  $to_check Details to fill in, from write().
	 *     @type string $seen     The `hash` from write(): the content the new version was written from.
	 * }
	 * @return array{hash: string, before: array{content: string, settings: array<string, mixed>}}|array{code: string, message: string}
	 *         `hash` is of the content that would be saved. `before` is all that put_back() needs: keep it
	 *         until the page is put back. Codes as page_state(), and `locked`, `unsaved`, `changed` and `gaps`.
	 */
	public static function may_replace( int $post_id, array $page ): array {
		return PageReplacement::may_replace( $post_id, $page, self::drawn( $page ) );
	}

	/**
	 * Write a new version over a published page. It stays published, at the same address, and only its
	 * content and the settings for its theme and design change. Call again with the same arguments
	 * after a request that was cut off.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $page    As for may_replace().
	 * @param array<string, mixed> $before  From may_replace(), stored by the caller before this call.
	 * @return array{url: string, hash: string}|array{code: string, message: string} `hash` is of the saved
	 *         content. Codes as may_replace(). Where a save fails the page is as it was.
	 */
	public static function replace( int $post_id, array $page, array $before ): array {
		return PageReplacement::replace( $post_id, $page, self::drawn( $page ), $before );
	}

	/**
	 * Make a replaced page what it was. Its status stays as it is. The writes and publishing settings
	 * do not stop it, because it only gives back what was there.
	 *
	 * @since NEXT_VERSION
	 * @param int                  $post_id Page.
	 * @param array<string, mixed> $before  The one replace() was called with.
	 * @return array{url: string, hash: string}|array{code: string, message: string, kept?: bool} Codes `not_allowed`,
	 *         `page_builder`, `locked`, `unsaved`, `changed` (`before` is not what replace() found),
	 *         `edited` (somebody has changed the page since, and the earlier content is kept among its
	 *         copies, which `kept` then says) and `would_alter`.
	 */
	public static function put_back( int $post_id, array $before ): array {
		return PageReplacement::put_back( $post_id, $before );
	}

	/**
	 * Make an empty draft page and hold its address, so that other pages can link to it.
	 *
	 * @since NEXT_VERSION
	 * @param string $title Title: one line of plain words, at most 60 characters.
	 * @param int    $order Place in the order of pages.
	 * @return array{post_id: int, path: string}|array{code: string, message: string} `path` as path() gives it.
	 *         Codes `not_allowed`, `writes_off` and `would_alter`.
	 */
	public static function reserve( string $title, int $order = 0 ): array {
		$refusal = self::refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$title  = trim( $title );
		$stored = PageMaker::title_is_usable( $title ) ? PageBuilder::as_stored( $title, '' ) : null;
		if ( null === $stored ) {
			return PageAuthor::no( 'would_alter', \__( 'WordPress cannot use this as a page title.', 'plume' ) );
		}

		$post_id = PageBuilder::insert( $title, '', \get_current_user_id(), $order );
		if ( ! \is_wp_error( $post_id ) && ! PageBuilder::finish( $post_id, '', $stored, ThemePages::for_page() ) ) {
			\wp_delete_post( $post_id, true );
			$post_id = 0;
		}
		if ( ! $post_id || \is_wp_error( $post_id ) ) {
			return PageAuthor::no( 'would_alter', \__( 'The page could not be saved, so nothing was made.', 'plume' ) );
		}

		return [
			'post_id' => $post_id,
			'path'    => self::path( $post_id ),
		];
	}

	/**
	 * Where a page is or will be once published, as it is now.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return string The path with the site's own folder, and the query where addresses are plain
	 *         (`/blog/services/` or `/blog/?page_id=12`). '' when the person may not edit the page.
	 */
	public static function path( int $post_id ): string {
		if ( null === self::page( $post_id ) ) {
			return '';
		}
		if ( ! \function_exists( 'get_sample_permalink' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		[ $link, $name ] = \get_sample_permalink( $post_id );
		$parts           = (array) \wp_parse_url( str_replace( [ '%pagename%', '%postname%' ], $name, $link ) );

		return ( $parts['path'] ?? '/' ) . ( isset( $parts['query'] ) ? '?' . $parts['query'] : '' );
	}

	/**
	 * Draw a page into a draft that is empty or still exactly as it was last built here.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id  Page, from reserve().
	 * @param array<int, mixed>     $sections Sections, from write().
	 * @param string                $design   An `id` from designs(). One that is not there gives the person's own choice.
	 * @param array<string, string> $links    Name => path. A link to a name that is not here is taken out.
	 * @param array<int, mixed>     $to_check Details to fill in, from write().
	 * @return array{hash: string, to_check: array<int, array{label: string, text: string}>, links: array<int, array{words: string, url: string, found: bool|null}>, contacts: array<int, array{words: string, url: string, found: bool|null}>, left_out: string[]}|array{code: string, message: string}
	 *         `hash` is of the saved content. `contacts` are the email and telephone links, `links`
	 *         the others. `left_out` says what could not be drawn. Codes `not_allowed`, `writes_off`,
	 *         `edited`, `published`, `not_a_draft`, `locked`, `page_builder` and `would_alter`.
	 */
	public static function fill( int $post_id, array $sections, string $design, array $links, array $to_check ): array {
		$post = self::draft_to_change( $post_id );
		if ( \is_array( $post ) ) {
			return $post;
		}
		$empty = '' === $post->post_content && ! \get_post_meta( $post_id, PageMaker::META, true ) && ! PageBuilder::has_unsaved_work( $post );
		if ( ! $empty && ! PageBuilder::is_as_built( $post ) ) {
			return self::edited();
		}

		[ $sections, $left_out ] = PageMaker::still_usable( self::linked( $sections, $links ) );
		$theme                   = ThemePages::for_page( ThemePages::is_bare( $post_id ) );
		$look                    = PageLooks::choose( $design );
		$settings                = PageLooks::settings( $look );
		$content                 = PageBuilder::draw( $sections, $settings, $theme['shows_title'] );
		if ( \is_wp_error( $content ) ) {
			return PageAuthor::no( 'would_alter', $content->get_error_message() );
		}
		$saved = PageWrites::would_alter( $post, $content ) ?? PageWrites::save( $post, $content );
		if ( \is_wp_error( $saved ) ) {
			return PageAuthor::no( 'would_alter', $saved->get_error_message() );
		}
		if ( ! PageBuilder::finish( $post_id, $content, $post->post_title, $theme ) ) {
			// Content with no record of it being built would count as edited from now on.
			$restored = PageWrites::save( \get_post( $post_id ), $post->post_content );

			return PageAuthor::no( 'would_alter', \is_wp_error( $restored ) ? self::not_restored() : \__( 'The page could not be saved as designed.', 'plume' ) );
		}

		\update_post_meta(
			$post_id,
			PageMaker::META,
			\wp_slash(
				[
					'to_check'     => PageTools::checks( $to_check, $content ),
					'left_out'     => $left_out,
					'conversation' => 0,
					'look'         => $look,
					'design'       => $settings,
					'built'        => md5( $content ),
					'sections'     => PageLooks::fingerprint( $sections ),
					'shows_title'  => $theme['shows_title'],
				]
			)
		);
		PageSource::keep( $post_id, $sections, $settings );

		return self::report( $post_id );
	}

	/**
	 * Point a draft's links at new addresses, after a page's address has changed. Only a link that
	 * still stands as it was written is changed. A page edited by hand stays marked as edited.
	 *
	 * @since NEXT_VERSION
	 * @param int                   $post_id Page.
	 * @param array<string, string> $paths   Old path => new path.
	 * @return array{hash: string, to_check: array<int, array{label: string, text: string}>, links: array<int, array{words: string, url: string, found: bool|null}>, contacts: array<int, array{words: string, url: string, found: bool|null}>, left_out: string[]}|array{code: string, message: string}
	 *         As fill(). Codes `not_allowed`, `writes_off`, `edited` (unsaved changes are waiting),
	 *         `published`, `not_a_draft`, `locked`, `page_builder` and `would_alter`.
	 */
	public static function relink( int $post_id, array $paths ): array {
		$post = self::draft_to_change( $post_id );
		if ( \is_array( $post ) ) {
			return $post;
		}
		if ( PageBuilder::has_unsaved_work( $post ) ) {
			return self::edited();
		}

		$tags = new \WP_HTML_Tag_Processor( $post->post_content );
		while ( $tags->next_tag( [ 'tag_name' => 'A' ] ) ) {
			$href = $tags->get_attribute( 'href' );
			if ( \is_string( $href ) && isset( $paths[ $href ] ) ) {
				$tags->set_attribute( 'href', $paths[ $href ] );
			}
		}
		$content = $tags->get_updated_html();
		$meta    = \get_post_meta( $post_id, PageMaker::META, true );
		$ours    = \is_array( $meta ) && md5( $post->post_content ) === ( $meta['built'] ?? '' );

		if ( $content !== $post->post_content ) {
			$saved = PageWrites::would_alter( $post, $content ) ?? PageWrites::save( $post, $content );
			if ( \is_wp_error( $saved ) ) {
				return PageAuthor::no( 'would_alter', $saved->get_error_message() );
			}
		}

		$kept = PageSource::of( $post_id );
		if ( null !== $kept ) {
			$sections = PageLinks::repointed( $kept['sections'], $paths );
			if ( \is_array( $meta ) && PageLooks::fingerprint( $kept['sections'] ) === ( $meta['sections'] ?? '' ) ) {
				$meta['sections'] = PageLooks::fingerprint( $sections );
			}
			PageSource::replace_sections( $post_id, $sections );
		}
		if ( \is_array( $meta ) ) {
			if ( $ours ) {
				$meta['built'] = md5( $content );
			}
			\update_post_meta( $post_id, PageMaker::META, \wp_slash( $meta ) );
		}

		return self::report( $post_id );
	}

	/**
	 * Why publish() would refuse this page now. Changes nothing.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array{code: string, message: string}|null Null when it would not. Codes `not_allowed`,
	 *         `writes_off`, `not_a_draft`, `locked` and `would_alter`.
	 */
	public static function may_publish( int $post_id ): ?array {
		$post = self::page( $post_id );
		if ( null === $post || ! \current_user_can( 'publish_pages' ) ) {
			return PageAuthor::no( 'not_allowed', \__( 'Your account is not allowed to publish this page.', 'plume' ) );
		}
		$off = self::publish_refusal();
		if ( null !== $off ) {
			return $off;
		}
		// A date ahead would schedule the page where it was asked to go live.
		if ( 'draft' !== $post->post_status || '' !== $post->post_password || \strtotime( $post->post_date_gmt . ' +0000' ) > \time() + MINUTE_IN_SECONDS ) {
			return PageAuthor::no( 'not_a_draft', \__( 'Only a draft without a password or a future date can be published here.', 'plume' ) );
		}

		return self::unsaveable( $post );
	}

	/**
	 * Publish a draft page.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Page.
	 * @return array{url: string, hash: string}|array{code: string, message: string} `hash` is of the content as
	 *         it went live. Codes as may_publish().
	 */
	public static function publish( int $post_id ): array {
		return self::may_publish( $post_id ) ?? self::move( \get_post( $post_id ), 'publish' );
	}

	/**
	 * Take a published page back to a draft, or publish again one that this method took offline.
	 *
	 * The writes and publishing settings do not stop it, because it only gives back what was there.
	 * Publishing again works only for the same page, unchanged since this method drafted it, so it
	 * is never a way round a setting that stops publishing.
	 *
	 * @since NEXT_VERSION
	 * @param int    $post_id Page.
	 * @param string $status  `draft` or `publish`.
	 * @return array{url: string, hash: string}|array{code: string, message: string} Codes `not_allowed`, `locked`,
	 *         `would_alter`, `not_put_aside` and `in_use`.
	 */
	public static function set_status( int $post_id, string $status ): array {
		$post = self::page( $post_id );
		if ( null === $post || ! \current_user_can( 'publish_pages' ) || ! \in_array( $status, [ 'draft', 'publish' ], true ) ) {
			return PageAuthor::no( 'not_allowed', \__( 'Your account is not allowed to change this page.', 'plume' ) );
		}
		$refusal = self::unsaveable( $post );
		if ( null !== $refusal ) {
			return $refusal;
		}

		if ( 'publish' === $status ) {
			$mark = \get_post_meta( $post_id, self::ASIDE, true );
			if ( 'draft' !== $post->post_status || self::mark( $post ) !== $mark ) {
				return self::not_put_aside();
			}
			$moved = self::move( $post, 'publish' );
			if ( ! isset( $moved['code'] ) ) {
				\delete_post_meta( $post_id, self::ASIDE );
			}

			return $moved;
		}

		if ( 'draft' === $post->post_status ) {
			return self::address( $post );
		}
		if ( 'publish' !== $post->post_status ) {
			return self::not_put_aside();
		}
		// Visitors would meet an error on the front page or the blog.
		if ( 'page' === \get_option( 'show_on_front' )
			&& \in_array( $post_id, [ (int) \get_option( 'page_on_front' ), (int) \get_option( 'page_for_posts' ) ], true )
		) {
			return PageAuthor::no( 'in_use', \__( 'This page is the front page or the posts page, so it stays published.', 'plume' ) );
		}
		$moved = self::move( $post, 'draft' );
		if ( ! isset( $moved['code'] ) ) {
			\update_post_meta( $post_id, self::ASIDE, self::mark( \get_post( $post_id ) ) );
		}

		return $moved;
	}

	/**
	 * Turn this front end request into a page, with the theme around it, for the signed-in person.
	 * Nothing is saved. Check your own nonce first, in a `parse_request` handler.
	 *
	 * @since NEXT_VERSION
	 * @param \WP   $request The request.
	 * @param array $page    `post_id` of a saved page, or a page not saved: `title`, `sections` (from
	 *                       write()), `links` (name => path) and `design` (an id from designs(), or settings).
	 *                       `post_id` together with `sections` shows that page with that content instead,
	 *                       in the theme's menu and place.
	 * @return bool False when nothing was changed, because the person may not see it or it cannot be built.
	 */
	public static function show( \WP $request, array $page ): bool {
		if ( \is_admin() ) {
			return false;
		}
		$saved = isset( $page['post_id'] ) ? self::page( (int) $page['post_id'] ) : null;
		if ( isset( $page['post_id'] ) && null === $saved ) {
			return false;
		}
		if ( null !== $saved && ! isset( $page['sections'] ) ) {
			FrontFrame::serve( $request, $saved );

			return true;
		}
		$drawn = self::drawn( $page );
		if ( null === $drawn ) {
			return false;
		}
		if ( null === $saved ) {
			FrontFrame::serve( $request, FrontFrame::page( FrontFrame::new_id(), $drawn['title'], $drawn['content'], $drawn['theme'] ) );
		} else {
			FrontFrame::swap( $request, $saved, $drawn['content'], $drawn['theme'] );
		}

		return true;
	}

	/**
	 * A page as a whole document for a sandboxed frame, without the theme's header and footer.
	 *
	 * @since NEXT_VERSION
	 * @param array $page As for show().
	 * @return string '' when the person may not see it or it cannot be built.
	 */
	public static function preview( array $page ): string {
		if ( isset( $page['post_id'] ) ) {
			$saved = self::page( (int) $page['post_id'] );
			$drawn = null === $saved ? null : [
				'title'   => $saved->post_title,
				'content' => $saved->post_content,
				'theme'   => ThemePages::for_page( ThemePages::is_bare( $saved->ID ) ),
			];
			if ( null !== $saved && isset( $page['sections'] ) ) {
				$drawn = self::drawn( [ 'title' => $saved->post_title ] + $page );
			}
		} else {
			$drawn = self::drawn( $page );
		}

		return null === $drawn ? '' : PagePreview::of_content( $drawn['content'], $drawn['theme']['shows_title'], $drawn['title'], isset( $page['post_id'] ) && ! isset( $page['sections'] ) && PageSource::light( (int) $page['post_id'] ) );
	}

	/**
	 * A page the person may edit.
	 *
	 * @param int $post_id Page.
	 * @return \WP_Post|null
	 */
	private static function page( int $post_id ): ?\WP_Post {
		$post = $post_id > 0 ? \get_post( $post_id ) : null;

		return null !== $post && 'page' === $post->post_type && \current_user_can( 'edit_post', $post_id ) ? $post : null;
	}

	/**
	 * A draft whose content may be replaced, or why not.
	 *
	 * @param int $post_id Page.
	 * @return \WP_Post|array{code: string, message: string}
	 */
	private static function draft_to_change( int $post_id ): \WP_Post|array {
		$refusal = self::refusal();
		if ( null !== $refusal ) {
			return $refusal;
		}
		$post = self::page( $post_id );
		if ( null === $post ) {
			return PageAuthor::no( 'not_allowed', \__( 'Your account is not allowed to change this page.', 'plume' ) );
		}
		$locked = PageWrites::locked_by_someone( $post );
		if ( null !== $locked ) {
			return PageAuthor::no( 'locked', $locked->get_error_message() );
		}
		if ( null !== LayoutGuard::page_builder( $post ) ) {
			return PageAuthor::no( 'page_builder', \__( 'This page is kept by a page builder, so it was left as it is.', 'plume' ) );
		}
		if ( \in_array( $post->post_status, [ 'publish', 'private', 'future' ], true ) ) {
			return PageAuthor::no( 'published', \__( 'This page is published, so it was left as it is.', 'plume' ) );
		}

		return 'draft' === $post->post_status ? $post : PageAuthor::no( 'not_a_draft', \__( 'This page is not a draft, so it was left as it is.', 'plume' ) );
	}

	/**
	 * Why a status change would not save this page as it is.
	 *
	 * @param \WP_Post $post Page.
	 * @return array{code: string, message: string}|null
	 */
	private static function unsaveable( \WP_Post $post ): ?array {
		$locked = PageWrites::locked_by_someone( $post );
		if ( null !== $locked ) {
			return PageAuthor::no( 'locked', $locked->get_error_message() );
		}
		$altered = PageWrites::would_alter( $post, $post->post_content );

		return null === $altered ? null : PageAuthor::no( 'would_alter', $altered->get_error_message() );
	}

	/**
	 * Change a page's status, and put it back if WordPress did something else with it.
	 *
	 * @param \WP_Post $post   Page as it is now.
	 * @param string   $status New status.
	 * @return array{url: string, hash: string}|array{code: string, message: string}
	 */
	private static function move( \WP_Post $post, string $status ): array {
		$save  = static fn( array $fields ): mixed => \wp_update_post(
			// An empty template stays as it is. Naming one the theme no longer has fails after the save.
			\wp_slash( $fields + [ 'page_template' => '' ] ),
			true
		);
		$save(
			[
				'ID'          => $post->ID,
				'post_status' => $status,
			]
		);
		$after = \get_post( $post->ID );
		if ( $status === $after->post_status && $post->post_content === $after->post_content ) {
			return self::address( $after );
		}
		$save(
			[
				'ID'           => $post->ID,
				'post_status'  => $post->post_status,
				'post_content' => $post->post_content,
			]
		);
		$back = \get_post( $post->ID );

		return PageAuthor::no(
			'would_alter',
			$back->post_status === $post->post_status && $back->post_content === $post->post_content
				? \__( 'Something on this site changes the page as it is saved, so it was left as it was.', 'plume' )
				: self::not_restored()
		);
	}

	/**
	 * What a person is told when a page was changed by a save and stayed changed.
	 *
	 * @return string
	 */
	private static function not_restored(): string {
		return \__( 'Something on this site changed the page as it was saved, and it could not be put back. Please check the page and its revisions.', 'plume' );
	}

	/**
	 * A page's address and a hash of its content.
	 *
	 * @param \WP_Post $post Page.
	 * @return array{url: string, hash: string}
	 */
	private static function address( \WP_Post $post ): array {
		return [
			'url'  => (string) \get_permalink( $post ),
			'hash' => md5( $post->post_content ),
		];
	}

	/**
	 * What says that a draft is the very page set_status() took offline. A copy has another ID, and
	 * an edited or binned one another date.
	 *
	 * @param \WP_Post $post Page.
	 * @return array{id: int, hash: string, modified: string}
	 */
	private static function mark( \WP_Post $post ): array {
		return [
			'id'       => $post->ID,
			'hash'     => md5( $post->post_content ),
			'modified' => $post->post_modified_gmt,
		];
	}

	/**
	 * What a filled page holds.
	 *
	 * @param int $post_id Page.
	 * @return array<string, mixed> As fill() returns.
	 */
	private static function report( int $post_id ): array {
		$content  = (string) \get_post( $post_id )->post_content;
		$meta     = (array) \get_post_meta( $post_id, PageMaker::META, true );
		$links    = [];
		$contacts = [];
		foreach ( PageLinks::in( $content ) as $link ) {
			if ( 1 === preg_match( '/^(mailto|tel):/i', $link['url'] ) ) {
				$contacts[] = $link;
			} else {
				$links[] = $link;
			}
		}

		return [
			'hash'     => md5( $content ),
			'to_check' => (array) ( $meta['to_check'] ?? [] ),
			'links'    => $links,
			'contacts' => $contacts,
			'left_out' => (array) ( $meta['left_out'] ?? [] ),
		];
	}

	/**
	 * Sections with each page name turned into its path, and links to other names taken out.
	 *
	 * @param array<int, mixed>     $sections Sections.
	 * @param array<string, string> $links    Name => path.
	 * @return array<int, mixed>
	 */
	private static function linked( array $sections, array $links ): array {
		$paths = [];
		foreach ( $links as $name => $path ) {
			$paths[ "/plume-page-{$name}/" ] = (string) $path;
		}

		return PageLinks::repointed( WrittenWords::mend( $sections, $links, null )['sections'], $paths );
	}

	/**
	 * Draw a page that is saved nowhere.
	 *
	 * @param array<string, mixed> $page As for show().
	 * @return array{title: string, content: string, theme: array{shows_title: bool, template: string, meta: array<string, string|array<string, string>>}, sections: array<int, mixed>, left_out: string[], look: string, settings: array<string, string>}|null
	 */
	private static function drawn( array $page ): ?array {
		if ( null !== self::refusal() ) {
			return null;
		}
		$design   = $page['design'] ?? '';
		$look     = \is_array( $design ) ? '' : PageLooks::choose( (string) $design );
		$settings = \is_array( $design ) ? DesignSettings::clean( $design ) : PageLooks::settings( $look );

		[ $sections, $left_out ] = PageMaker::still_usable( self::linked( (array) ( $page['sections'] ?? [] ), (array) ( $page['links'] ?? [] ) ) );
		$theme                   = ThemePages::for_page( isset( $page['post_id'] ) && ThemePages::is_bare( (int) $page['post_id'] ) );
		$content                 = PageBuilder::draw( $sections, $settings, $theme['shows_title'] );

		return \is_wp_error( $content ) ? null : [
			'title'    => \sanitize_text_field( (string) ( $page['title'] ?? '' ) ),
			'content'  => $content,
			'theme'    => $theme,
			'sections' => $sections,
			'left_out' => $left_out,
			'look'     => '' === $look ? $settings['style'] : $look,
			'settings' => $settings,
		];
	}

	/**
	 * The refusal for a page somebody has worked on.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function edited(): array {
		return PageAuthor::no( 'edited', \__( 'This page has been edited, so it was left as it is.', 'plume' ) );
	}

	/**
	 * The refusal for a page that may not be published again from here.
	 *
	 * @return array{code: string, message: string}
	 */
	private static function not_put_aside(): array {
		return PageAuthor::no( 'not_put_aside', \__( 'This page was not taken offline here, or has changed since. Publish it from the editor.', 'plume' ) );
	}
}
