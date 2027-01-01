<?php
/**
 * Integration tests for approving a suggestion on Plume's card inside another AI app.
 *
 * @package Plume\Tests\Integration\Tools
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Tools;

use Plume\DB\ConversationStore;
use Plume\DB\Schema;
use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\OutsideApps;
use Plume\Tools\OutsideCard;
use Plume\Tools\OutsideServer;
use Plume\Tools\OutsideSuggestion;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolPermissions;

/**
 * Tests OutsideCard and OutsideApps.
 *
 * @since NEXT_VERSION
 */
class OutsideCardTest extends IntegrationTestCase {

	private const POST = [
		'title'   => 'Autumn menu',
		'content' => 'Soup is back.',
	];

	/**
	 * The person whose password the app holds.
	 *
	 * @var int
	 */
	private int $admin;

	/**
	 * The application password the app signs in with.
	 *
	 * @var string
	 */
	private string $app;

	/**
	 * Stand-ins for the built card, made only where the plugin has not been built.
	 *
	 * @var string[]
	 */
	private array $stand_ins = [];

	/**
	 * Sign in an administrator, as their browser and their app.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		Schema::create_tables();
		$this->admin = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->admin );
		ToolPermissions::set( ToolPermissions::CREATE_POST, ToolPermissions::MODE_ASK );
		ToolPermissions::set( ToolPermissions::UPDATE_POST, ToolPermissions::MODE_ASK );
		ToolPermissions::set( ToolPermissions::PUBLISH_POST, ToolPermissions::MODE_ASK );
		$_COOKIE[ LOGGED_IN_COOKIE ] = wp_generate_auth_cookie( $this->admin, time() + HOUR_IN_SECONDS, 'logged_in' );
		$this->app                   = $this->password( 'Claude Desktop' );
		$this->use_app( $this->app );

		// The card is only offered once it has been built, and these tests do not need the build.
		$built = [
			'index.js'        => '',
			'index.css'       => '',
			'index.asset.php' => "<?php return [ 'dependencies' => [ 'wp-i18n' ], 'version' => '1' ];",
		];
		foreach ( $built as $name => $content ) {
			$file = PLUME_DIR . 'assets/card/' . $name;
			if ( ! is_readable( $file ) ) {
				wp_mkdir_p( dirname( $file ) );
				file_put_contents( $file, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- A test file.
				$this->stand_ins[] = $file;
			}
		}
	}

	/**
	 * Forget the sign-ins and the stand-in file.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		unset( $_COOKIE[ LOGGED_IN_COOKIE ], $GLOBALS['wp_rest_application_password_uuid'] );
		array_map( 'wp_delete_file', $this->stand_ins );
		parent::tear_down();
	}

	/**
	 * Drawing cards shows the text. The person has to allow the app before it gets a code.
	 *
	 * @return void
	 */
	public function test_an_app_approves_only_once_the_person_allows_it(): void {
		$this->connect();
		$first = $this->suggest( self::POST );

		$shown = $this->show( $first );
		$this->assertSame( 'review', $shown['status'] );
		$this->assertSame( 'Autumn menu', $shown['title'] );
		$this->assertStringContainsString( 'Soup is back.', $shown['after'] );
		$this->assertArrayNotHasKey( 'code', $shown );
		$this->assertArrayNotHasKey( 'saves_as', $shown );
		$this->assertSame( 'Claude Desktop', $shown['approve_in'] );
		$this->assertSame( 'refused', $this->decide( $first, 'guess' )['status'] );

		unset( $GLOBALS['wp_rest_application_password_uuid'] );
		$saved = $this->rest_do( 'POST', '/plume/v1/settings', [ 'other_ai_apps_allowed' => [ $this->app ] ] );
		$this->assertSame( 200, $saved->get_status() );
		$this->use_app( $this->app );
		$this->connect();

		$shown = $this->show( $first );
		$this->assertSame( 'waiting', $shown['status'] );
		$this->assertStringContainsString( 'Soup is back.', $shown['after'] );
		$this->assertSame( 'draft', $shown['saves_as'] );

		$done = $this->decide( $first, $shown['code'] );
		$this->assertSame( 'approved', $done['status'] );
		$this->assertSame( 'draft', $done['post_status'] );
		$this->assertSame( 'refused', $this->decide( $first, $shown['code'] )['status'] );
		$this->assertCount( 1, $this->posts_titled( 'Autumn menu' ) );

		$chat = ( new ConversationStore() )->get_messages( $first['suggestion'] );
		$this->assertContains( 'Approved from Claude Desktop.', array_column( $chat, 'content' ) );
		$checked = OutsideServer::call( 'check_suggestion', [ 'suggestion' => $first['suggestion'] ] );
		$this->assertSame( 'approved', $checked['status'] );
		$this->assertSame( 'The person approved it on Plume\'s card.', $checked['note'] );
	}

	/**
	 * A card that cannot approve leaves the waiting change as it was, so that what the person was
	 * last shown in Plume is still what a later approval is checked against.
	 *
	 * @return void
	 */
	public function test_a_card_that_cannot_approve_leaves_the_plan_alone(): void {
		$this->connect();
		$post  = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => 'Old words.',
			]
		);
		$first = $this->suggest_change( $post, 'New words.' );
		$key   = ToolExecutor::plan_transient_key( $this->admin, $first['version'] );
		$plan  = get_transient( $key );

		$shown = $this->show( $first );

		$this->assertSame( 'review', $shown['status'] );
		$this->assertStringContainsString( 'Old words.', $shown['before'] );
		$this->assertStringContainsString( 'New words.', $shown['after'] );
		$this->assertFalse( $shown['is_new'] );
		$this->assertSame( 'publish', $shown['post_status'] );
		$this->assertSame( $plan, get_transient( $key ) );
	}

	/**
	 * The AI is not asked to repeat text that a card shows.
	 *
	 * @return void
	 */
	public function test_the_app_repeats_the_text_only_without_a_card(): void {
		OutsideCard::seen( null );
		$plain = OutsideServer::call( 'plan_post', self::POST );
		$this->assertStringStartsWith( 'Show the person this title and text', $plain['note'] );

		$this->connect();
		$drawn = OutsideServer::call( 'plan_post', self::POST );
		$this->assertStringContainsString( 'Do not repeat the text. Give them the link', $drawn['note'] );
	}

	/**
	 * A code is good for one try, only for what the card showed, and only for a while.
	 *
	 * @return void
	 */
	public function test_a_code_is_good_for_one_try_at_what_was_shown(): void {
		$this->allow();
		$first = $this->suggest( self::POST );
		$key   = "plume_plan_{$this->admin}_{$first['version']}";

		$code = $this->show( $first )['code'];
		$this->assertSame( 'refused', $this->decide( $first, 'wrong' )['status'] );
		$this->assertSame( 'refused', $this->decide( $first, $code )['status'] );

		$code          = $this->show( $first )['code'];
		$plan          = get_transient( $key );
		$plan['title'] = 'Winter menu';
		set_transient( $key, $plan, HOUR_IN_SECONDS );
		$this->assertSame( 'refused', $this->decide( $first, $code )['status'] );

		$code                  = $this->show( $first )['code'];
		$plan                  = get_transient( $key );
		$plan['card']['until'] = time() - 1;
		set_transient( $key, $plan, HOUR_IN_SECONDS );
		$this->assertSame( 'refused', $this->decide( $first, $code )['status'] );

		$code = $this->show( $first )['code'];
		$this->assertSame( 'refused', $this->decide( $first, $code, 'publish it' )['status'] );

		$this->assertSame( [], $this->posts_titled( 'Autumn menu' ) );
		$this->assertSame( [], $this->posts_titled( 'Winter menu' ) );
	}

	/**
	 * An allowed app gets no code on a connection that says it draws no cards.
	 *
	 * @return void
	 */
	public function test_a_connection_that_draws_no_cards_gets_no_code(): void {
		$this->allow();
		$first = $this->suggest( self::POST );
		OutsideCard::seen( null );

		$shown = $this->show( $first );

		$this->assertSame( 'review', $shown['status'] );
		$this->assertArrayNotHasKey( 'code', $shown );
	}

	/**
	 * Once the time to approve has passed, showing the card again gives no code.
	 *
	 * @return void
	 */
	public function test_no_code_after_the_time_to_approve(): void {
		$this->allow();
		$first = $this->suggest( self::POST );
		$chats = new ConversationStore();
		foreach ( $chats->get_messages( $first['suggestion'] ) as $message ) {
			$meta = json_decode( (string) $message['meta'], true );
			if ( isset( $meta[ OutsideSuggestion::META_KEY ] ) ) {
				$meta[ OutsideSuggestion::META_KEY ]['until'] = time() - 1;
				$chats->update_message_meta( $first['suggestion'], (int) $message['id'], $meta );
			}
		}

		$shown = $this->show( $first );

		$this->assertSame( 'review', $shown['status'] );
		$this->assertStringContainsString( 'Soup is back.', $shown['after'] );
		$this->assertArrayNotHasKey( 'code', $shown );
		$this->assertArrayNotHasKey( 'approve_in', $shown );
	}

	/**
	 * Only someone who can change Settings is told to.
	 *
	 * @return void
	 */
	public function test_an_author_is_not_sent_to_settings(): void {
		$author = self::factory()->user->create( [ 'role' => 'author' ] );
		$made   = \WP_Application_Passwords::create_new_application_password( $author, [ 'name' => 'Claude Desktop' ] );
		wp_set_current_user( $author );
		$this->use_app( (string) $made[1]['uuid'] );
		$this->connect();

		$shown = $this->show( $this->suggest( self::POST ) );

		$this->assertSame( 'review', $shown['status'] );
		$this->assertArrayNotHasKey( 'approve_in', $shown );
	}

	/**
	 * A suggestion belongs to the app that made it.
	 *
	 * @return void
	 */
	public function test_another_app_can_neither_see_nor_press(): void {
		$this->allow();
		$first = $this->suggest( self::POST );
		$code  = $this->show( $first )['code'];

		$other = $this->password( 'Another' );
		$this->use_app( $other );
		$this->allow();

		$this->assertInstanceOf( \WP_Error::class, OutsideCard::show( $first ) );
		$this->assertInstanceOf(
			\WP_Error::class,
			OutsideCard::decide(
				$first + [
					'code'     => $code,
					'decision' => 'approve',
				]
			)
		);
		$this->assertSame( [], $this->posts_titled( 'Autumn menu' ) );
	}

	/**
	 * An older card has nothing to press once the app has sent a newer version.
	 *
	 * @return void
	 */
	public function test_an_older_version_cannot_be_approved(): void {
		$this->allow();
		$first = $this->suggest( self::POST );
		$code  = $this->show( $first )['code'];

		$second = $this->suggest( [ 'replaces' => $first['suggestion'] ] + self::POST );

		$this->assertSame( 'replaced', $this->show( $first )['status'] );
		$this->assertSame( 'refused', $this->decide( $first, $code )['status'] );
		$this->assertSame( 'waiting', $this->show( $second )['status'] );
		$this->assertSame( [], $this->posts_titled( 'Autumn menu' ) );
	}

	/**
	 * Discarding leaves nothing to approve, and says so to the app.
	 *
	 * @return void
	 */
	public function test_discarding_saves_nothing(): void {
		$this->allow();
		$first = $this->suggest( self::POST );

		$done = $this->decide( $first, $this->show( $first )['code'], 'discard' );

		$this->assertSame( 'discarded', $done['status'] );
		$this->assertSame( 'discarded', $this->show( $first )['status'] );
		$this->assertSame( 'The person discarded it on Plume\'s card.', OutsideServer::call( 'check_suggestion', [ 'suggestion' => $first['suggestion'] ] )['note'] );
		$this->assertSame( [], $this->posts_titled( 'Autumn menu' ) );
	}

	/**
	 * A change to a published post says Publish, and is refused if the post was saved since.
	 *
	 * @return void
	 */
	public function test_a_change_to_a_published_post_is_published_from_the_card(): void {
		$this->allow();
		$post = self::factory()->post->create(
			[
				'post_author'  => $this->admin,
				'post_content' => 'Old words.',
			]
		);

		$first = $this->suggest_change( $post, 'New words.' );
		$shown = $this->show( $first );
		$this->assertSame( 'publish', $shown['saves_as'] );
		$this->assertFalse( $shown['is_new'] );
		$this->assertStringContainsString( 'Old words.', $shown['before'] );

		$this->assertSame( 'publish', $this->decide( $first, $shown['code'] )['post_status'] );
		$this->assertStringContainsString( 'New words.', get_post( $post )->post_content );

		$second = $this->suggest_change( $post, 'Newer words.' );
		$code   = $this->show( $second )['code'];
		wp_update_post(
			[
				'ID'           => $post,
				'post_content' => 'Typed by hand.',
			]
		);
		$this->assertSame( 'refused', $this->decide( $second, $code )['status'] );
		$this->assertSame( 'Typed by hand.', get_post( $post )->post_content );
	}

	/**
	 * The app is told that the card's two tools are for the card, not for its AI.
	 *
	 * @return void
	 */
	public function test_the_cards_tools_are_offered_to_the_card_only(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/mcp-adapter.php';

		$tools = array_map( 'get_object_vars', OutsideCard::tools() );

		$this->assertSame( [ 'plume-card-show', 'plume-card-decide' ], array_column( $tools, 'name' ) );
		foreach ( $tools as $tool ) {
			$this->assertSame( [ 'app' ], $tool['meta']['ui']['visibility'] );
		}
	}

	/**
	 * An app cannot load scripts from the site, so those of WordPress that the card runs on come
	 * inside its page.
	 *
	 * @return void
	 */
	public function test_the_cards_page_carries_what_it_runs_on(): void {
		require_once dirname( __DIR__, 2 ) . '/stubs/mcp-adapter.php';

		$page = ( OutsideCard::resources()[0]->handler )()[0]['text'];

		$i18n = ABSPATH . ltrim( wp_scripts()->registered['wp-i18n']->src, '/' );
		$this->assertStringContainsString( (string) file_get_contents( $i18n ), $page ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- A core file.
	}

	/**
	 * Deleting an app's password forgets that it was allowed.
	 *
	 * @return void
	 */
	public function test_deleting_the_password_forgets_the_app(): void {
		OutsideApps::register_hooks();
		$this->allow();
		$this->assertTrue( OutsideApps::is_allowed( $this->admin, $this->app ) );

		\WP_Application_Passwords::delete_application_password( $this->admin, $this->app );

		$this->assertFalse( OutsideApps::is_allowed( $this->admin, $this->app ) );
		$this->assertSame( [], OutsideApps::listed( $this->admin )['apps'] );
	}

	/**
	 * Make an application password for the person.
	 *
	 * @param string $name What they called it.
	 * @return string Its UUID.
	 */
	private function password( string $name ): string {
		$made = \WP_Application_Passwords::create_new_application_password( $this->admin, [ 'name' => $name ] );

		return (string) $made[1]['uuid'];
	}

	/**
	 * Make the calls that follow come from an app.
	 *
	 * @param string $uuid The password it signs in with.
	 * @return void
	 */
	private function use_app( string $uuid ): void {
		$GLOBALS['wp_rest_application_password_uuid'] = $uuid;
	}

	/**
	 * Connect as an app that says it draws cards, as the MCP plugin passes it on.
	 *
	 * @return void
	 */
	private function connect(): void {
		OutsideCard::seen(
			new class() {
				/**
				 * What the app declared.
				 *
				 * @return object
				 */
				public function client_capabilities(): object {
					return (object) [ 'extensions' => (object) [ 'io.modelcontextprotocol/ui' => (object) [] ] ];
				}
			}
		);
	}

	/**
	 * Connect the app and allow it, as the switch in Settings does.
	 *
	 * @return void
	 */
	private function allow(): void {
		$app = (string) $GLOBALS['wp_rest_application_password_uuid'];
		$this->connect();
		OutsideApps::allow( $this->admin, array_merge( OutsideApps::listed( $this->admin )['allowed'], [ $app ] ) );
		$this->connect();
	}

	/**
	 * Suggest a post as the app.
	 *
	 * @param array<string, mixed> $args For plan_post.
	 * @return array{suggestion: int, version: string}
	 */
	private function suggest( array $args ): array {
		return $this->which( OutsideServer::call( 'plan_post', $args ) );
	}

	/**
	 * Suggest a change to a post as the app.
	 *
	 * @param int    $post  The post.
	 * @param string $words Its new content.
	 * @return array{suggestion: int, version: string}
	 */
	private function suggest_change( int $post, string $words ): array {
		$read = OutsideServer::call(
			'get_post_content',
			[
				'post_id'  => $post,
				'for_edit' => true,
			]
		);

		return $this->which(
			OutsideServer::call(
				'plan_update',
				[
					'post_id'      => $post,
					'changes'      => $words,
					'content'      => $words,
					'base_version' => $read['base_version'],
				]
			)
		);
	}

	/**
	 * What names a suggestion, from the answer to the app.
	 *
	 * @param array<string, mixed>|\WP_Error $answer The answer.
	 * @return array{suggestion: int, version: string}
	 */
	private function which( $answer ): array {
		$this->assertIsArray( $answer, is_wp_error( $answer ) ? $answer->get_error_message() : '' );

		return [
			'suggestion' => (int) $answer['suggestion'],
			'version'    => (string) $answer['version'],
		];
	}

	/**
	 * What the card shows.
	 *
	 * @param array{suggestion: int, version: string} $which The suggestion.
	 * @return array<string, mixed>
	 */
	private function show( array $which ): array {
		$shown = OutsideCard::show( $which );
		$this->assertIsArray( $shown );

		return $shown;
	}

	/**
	 * Press a button on the card.
	 *
	 * @param array{suggestion: int, version: string} $which    The suggestion.
	 * @param string                                  $code     The code the card holds.
	 * @param string                                  $decision `approve` or `discard`.
	 * @return array<string, mixed>
	 */
	private function decide( array $which, string $code, string $decision = 'approve' ): array {
		$done = OutsideCard::decide(
			$which + [
				'code'     => $code,
				'decision' => $decision,
			]
		);
		$this->assertIsArray( $done );

		return $done;
	}

	/**
	 * The posts with a title, whatever their status.
	 *
	 * @param string $title The title.
	 * @return array<int, \WP_Post>
	 */
	private function posts_titled( string $title ): array {
		return get_posts(
			[
				'title'       => $title,
				'post_status' => 'any',
			]
		);
	}
}
