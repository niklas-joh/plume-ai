<?php
/**
 * Integration test: what the messages route does to the `content` argument.
 *
 * The unit suite stubs the sanitisers, so this is the test that proves the real
 * wp_kses_post / sanitize_textarea_field behaviour on a prompt shaped like the one
 * Ask Plume sends. It runs the route's own sanitize_params() without dispatching,
 * so no provider is called.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Tests\Integration\IntegrationTestCase;

/**
 * Integration test for the messages route's `content` sanitiser.
 *
 * @since NEXT_VERSION
 */
class MessageContentSanitiseTest extends IntegrationTestCase {

	private const ROUTE = '/plume/v1/conversations/(?P<id>\\d+)/messages';

	/**
	 * A buildPrompt-shaped prompt: markers, a link, bold, a %2F sample and two attacks.
	 *
	 * @return string
	 */
	private function prompt(): string {
		return "Shorten the following content while preserving the key message.\n\n"
			. "My text:\n[plume-source]\n"
			. 'See <a href="https://example.com/a%2Fb">this link</a> and <strong>bold</strong>, '
			. '<em>italic</em>, <mark>marked</mark> and <kbd>Ctrl</kbd>.'
			. '<img src="x" onerror="alert(1)"><script>alert(2)</script>'
			. "\n[/plume-source]\n\nFORMAT (follow exactly):\n"
			. 'Start your reply with [plume-rewrite] and end it with [/plume-rewrite]. '
			. 'Example: [plume-rewrite]The new text.[/plume-rewrite]';
	}

	/**
	 * Run the route's real argument sanitisation and return the resulting content.
	 *
	 * @param string|null $surface Surface param, or null for none.
	 * @return string
	 */
	private function sanitised( ?string $surface ): string {
		$handlers = rest_get_server()->get_routes()[ self::ROUTE ] ?? [];
		$handler  = null;
		foreach ( $handlers as $candidate ) {
			if ( isset( $candidate['methods']['POST'] ) ) {
				$handler = $candidate;
			}
		}
		$this->assertNotNull( $handler, 'The messages route is registered.' );

		$request = new \WP_REST_Request( 'POST', '/plume/v1/conversations/1/messages' );
		$request->set_attributes( $handler );
		$params = [
			'content'  => $this->prompt(),
			'provider' => 'claude',
		];
		if ( null !== $surface ) {
			$params['surface'] = $surface;
		}
		$request->set_body_params( $params );
		$request->sanitize_params();

		return (string) $request->get_param( 'content' );
	}

	/**
	 * Ask Plume keeps its markers and the block's links and bold, and loses the attacks.
	 *
	 * Also documents, by assertion, whether wp_kses_post keeps <mark> and <kbd>.
	 *
	 * @return void
	 */
	public function test_editor_block_keeps_markers_and_inline_formatting(): void {
		$out = $this->sanitised( 'editor_block' );

		foreach ( [ '[plume-source]', '[/plume-source]', '[plume-rewrite]', '[/plume-rewrite]' ] as $marker ) {
			$this->assertStringContainsString( $marker, $out );
		}
		$this->assertStringContainsString( '<a href="https://example.com/a%2Fb">this link</a>', $out );
		$this->assertStringContainsString( '<strong>bold</strong>', $out );
		$this->assertStringContainsString( '<em>italic</em>', $out );
		$this->assertStringNotContainsString( '<script', $out );
		$this->assertStringNotContainsString( 'onerror', $out );
		// Recorded behaviour of wp_kses_post (the post allow-list), not an assumption.
		$this->assertSame(
			str_contains( $out, '<mark>' ),
			wp_kses_post( '<mark>m</mark>' ) === '<mark>m</mark>',
			'<mark> survives exactly when wp_kses_post keeps it.'
		);
		$this->assertSame(
			str_contains( $out, '<kbd>' ),
			wp_kses_post( '<kbd>k</kbd>' ) === '<kbd>k</kbd>',
			'<kbd> survives exactly when wp_kses_post keeps it.'
		);
	}

	/**
	 * Text with no lone "<" gets exactly sanitize_textarea_field on every other surface.
	 *
	 * @return void
	 */
	public function test_other_surfaces_keep_todays_behaviour(): void {
		$expected = sanitize_textarea_field( $this->prompt() );

		foreach ( [ 'editor_chat', 'admin_chat', null ] as $surface ) {
			$this->assertSame( $expected, $this->sanitised( $surface ) );
		}
		$this->assertStringContainsString( '[plume-source]', $expected );
		$this->assertStringNotContainsString( '<a ', $expected );
	}
}
