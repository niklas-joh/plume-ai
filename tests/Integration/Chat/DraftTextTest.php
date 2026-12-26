<?php
/**
 * Integration tests for the text of a chat draft, from the model's tool call to the saved post.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;
use Plume\Tools\ToolExecutor;
use Plume\Tools\ToolRegistry;

/**
 * Only real kses shows whether "<" and ">" survive, so these go through the plan builder, the
 * approval route and the database.
 *
 * @since NEXT_VERSION
 */
class DraftTextTest extends IntegrationTestCase {

	/** Markdown that was damaged when it was filtered as HTML before it was converted. */
	private const MARKDOWN = <<<'MARKDOWN'
> A quoted line

Use `if (a > b)` here.

```
if (i < 10 && j > 2) { s = 'x'; }
```

We take orders < 50 euros and > 20 euros.

See <https://example.com/page> or write to <hello@example.com>.
MARKDOWN;

	/** Markup that must never reach a saved post. */
	private const UNSAFE = <<<'MARKDOWN'
Safe words.

<script>alert(1)</script>

<p onclick="alert(2)">Tap <img src="x.png" onerror="alert(3)"> here</p>

<iframe src="https://example.com/frame"></iframe>

<form action="https://example.com/steal"><input type="password" name="pw"></form>

[click](javascript:alert(4)) and <a href="javascript:alert(5)">this</a>
MARKDOWN;

	/**
	 * The people a draft is saved for: WordPress filters an author's post a second time.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{string}>
	 */
	public static function roles(): array {
		return [
			'editor, who may save any HTML' => [ 'editor' ],
			'author, who may not'           => [ 'author' ],
		];
	}

	/**
	 * Sign in as a new user of a role.
	 *
	 * @since NEXT_VERSION
	 * @param string $role Role name.
	 * @return int User ID.
	 */
	private function sign_in( string $role ): int {
		$user_id = self::factory()->user->create( [ 'role' => $role ] );
		wp_set_current_user( $user_id );

		return $user_id;
	}

	/**
	 * The version a read for an edit gives out, which a rewrite has to hand back.
	 *
	 * @since NEXT_VERSION
	 * @param int $post_id Post.
	 * @param int $user_id Person reading.
	 * @return string
	 */
	private function read_version( int $post_id, int $user_id ): string {
		$read = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'get_post_content',
			[
				'post_id'  => $post_id,
				'for_edit' => true,
			],
			$user_id
		);

		return $read['base_version'];
	}

	/**
	 * Propose a new post or a rewrite, then approve it as the review card does.
	 *
	 * @since NEXT_VERSION
	 * @param string $tool    `plan_post` or `plan_update`.
	 * @param string $content Body the model wrote.
	 * @param int    $user_id Person approving.
	 * @return string The saved post content.
	 */
	private function save( string $tool, string $content, int $user_id ): string {
		$args = [
			'title'   => 'Draft',
			'content' => $content,
		];
		if ( 'plan_update' === $tool ) {
			$post_id = self::factory()->post->create( [ 'post_author' => $user_id ] );
			$args    = [
				'post_id'      => $post_id,
				'changes'      => 'Rewrite it.',
				'base_version' => $this->read_version( $post_id, $user_id ),
				'content'      => $content,
			];
		}

		$plan = ( new ToolExecutor( new ToolRegistry() ) )->execute( $tool, $args, $user_id );
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		// The card sends the body of a new post back; a rewrite is applied from the stored plan.
		if ( 'plan_post' === $tool ) {
			$request->set_param( 'content', $plan['content'] );
		}
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$post_id = $response->get_data()['post_id'];
		clean_post_cache( $post_id );

		return get_post( $post_id )->post_content;
	}

	/**
	 * Quotes, code, comparisons and addresses are saved as they were written.
	 *
	 * @dataProvider roles
	 *
	 * @since NEXT_VERSION
	 * @param string $role Role of the person approving.
	 * @return void
	 */
	public function test_saving_a_draft_keeps_its_words_and_formatting( string $role ): void {
		$user_id = $this->sign_in( $role );

		foreach ( [ 'plan_post', 'plan_update' ] as $tool ) {
			$saved = $this->save( $tool, self::MARKDOWN, $user_id );

			$this->assertStringContainsString( '<!-- wp:quote -->', $saved, $tool );
			$this->assertStringContainsString( '<code>if (a &gt; b)</code>', $saved, $tool );
			$this->assertStringContainsString( 'if (i &lt; 10 &amp;&amp; j &gt; 2)', $saved, $tool );
			$this->assertStringContainsString( 'orders &lt; 50 euros and &gt; 20 euros', $saved, $tool );
			$this->assertStringContainsString( '<a href="https://example.com/page">', $saved, $tool );
			$this->assertStringContainsString( '<a href="mailto:hello@example.com">hello@example.com</a>', $saved, $tool );
		}
	}

	/**
	 * Scripts, event handlers, frames, forms and script addresses are removed on saving.
	 *
	 * @dataProvider roles
	 *
	 * @since NEXT_VERSION
	 * @param string $role Role of the person approving.
	 * @return void
	 */
	public function test_saving_a_draft_removes_unsafe_html( string $role ): void {
		$user_id = $this->sign_in( $role );

		foreach ( [ 'plan_post', 'plan_update' ] as $tool ) {
			$saved = $this->save( $tool, self::UNSAFE, $user_id );

			$this->assertStringContainsString( 'Safe words.', $saved, $tool );
			foreach ( [ '<script', 'onclick', 'onerror', '<iframe', '<form', '<input', 'javascript:' ] as $unsafe ) {
				$this->assertStringNotContainsString( $unsafe, $saved, "$tool kept $unsafe" );
			}
			$this->assertDoesNotMatchRegularExpression( '/<!-- wp:html -->\s*<!-- \/wp:html -->/', $saved, "$tool left an empty block" );
		}
	}

	/**
	 * A body that is not text is refused, so it cannot empty a post.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_body_that_is_not_text_is_refused(): void {
		$user_id = $this->sign_in( 'editor' );
		$post_id = self::factory()->post->create(
			[
				'post_author'  => $user_id,
				'post_content' => 'Original',
			]
		);
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_update',
			[
				'post_id'      => $post_id,
				'changes'      => 'Rewrite it.',
				'base_version' => $this->read_version( $post_id, $user_id ),
				'content'      => 'Replaced',
			],
			$user_id
		);

		foreach ( [ [ 'a' ], "broken \xC3 bytes" ] as $body ) {
			$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
			$request->set_param( 'new_content', $body );

			$this->assertSame( 400, rest_do_request( $request )->get_status() );
		}

		clean_post_cache( $post_id );
		$this->assertSame( 'Original', get_post( $post_id )->post_content );
	}

	/**
	 * A body that is not text is refused on the create path too, so it cannot create a junk post.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_a_non_text_body_is_refused_on_the_create_path(): void {
		$user_id = $this->sign_in( 'editor' );
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			[
				'title'   => 'Draft',
				'content' => 'Valid content',
			],
			$user_id
		);
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		$post_ids = get_posts( [ 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] );

		foreach ( [ [ 'a' ], "broken \xC3 bytes" ] as $body ) {
			$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
			$request->set_param( 'content', $body );

			$this->assertSame( 400, rest_do_request( $request )->get_status() );
		}

		$this->assertSame( $post_ids, get_posts( [ 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ] ) );
	}

	/**
	 * The review is drawn from what the server would save, so it is not drawn from
	 * text that saving would change.
	 *
	 * @since NEXT_VERSION
	 * @return void
	 */
	public function test_the_preview_shows_what_is_then_saved(): void {
		$user_id = $this->sign_in( 'editor' );
		$draft   = 'Text <template><a href="https://example.com/offer">offer</a></template> and '
			. '<iframe><a href="https://example.com/other">other</a></iframe> with a < b.';
		$plan    = ( new ToolExecutor( new ToolRegistry() ) )->execute(
			'plan_post',
			[
				'title'   => 'Draft',
				'content' => $draft,
			],
			$user_id
		);
		$this->assertArrayHasKey( 'id', $plan, $plan['error'] ?? 'The plan was not staged.' );

		$request = new \WP_REST_Request( 'GET', '/plume/v1/plans/' . $plan['id'] . '/preview' );
		$request->set_param( 'status', 'draft' );
		$preview = rest_do_request( $request );
		$this->assertSame( 200, $preview->get_status() );

		// The body as the person edited it is previewed the same way.
		$edited  = $draft . ' And <noscript><a href="https://example.com/more">more</a></noscript>.';
		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/preview' );
		$request->set_param( 'status', 'draft' );
		$request->set_param( 'content', $edited );
		$preview = rest_do_request( $request );
		$this->assertSame( 200, $preview->get_status() );

		$request = new \WP_REST_Request( 'POST', '/plume/v1/plans/' . $plan['id'] . '/execute' );
		$request->set_param( 'content', $edited );
		$response = rest_do_request( $request );
		$this->assertSame( 200, $response->get_status() );

		$this->assertSame( get_post( $response->get_data()['post_id'] )->post_content, $preview->get_data()['proposed'] );
	}
}
