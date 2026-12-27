<?php
/**
 * What the tests of a site that has pages share.
 *
 * @package Plume\Pro\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\SiteSetup;

use Plume\Pro\SiteSetup\Drafts;
use Plume\Pro\SiteSetup\SetupStore;

/**
 * A bakery's pages on Twenty Twenty-Five, as a visitor gets them, and the managed service faked.
 */
abstract class ExistingSiteTestCase extends SetupTestCase {

	protected const ABOUT = 'We are a family bakery in Ely and we bake sourdough bread, rye bread, rolls and seeded loaves every morning from flour milled a few miles away. Our doors open at seven and we close when the shelves are empty, which is often before lunch. On Saturdays we also sell cinnamon buns and coffee.';

	/**
	 * Pages a visitor does not get.
	 *
	 * @var int[]
	 */
	protected array $unseen = [];

	public function set_up(): void {
		parent::set_up();
		$this->unseen = [];
		$this->use_block_theme();
	}

	public function service( $preempt, array $args, string $url ): array {
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			return parent::service( $preempt, $args, $url );
		}

		// The site as a visitor gets it.
		parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $query );
		$id   = (int) ( $query['page_id'] ?? 0 );
		$home = untrailingslashit( home_url() ) === untrailingslashit( strtok( $url, '?' ) ) && ! $query;
		if ( $home && 'page' === get_option( 'show_on_front' ) ) {
			$id = (int) get_option( 'page_on_front' );
		}
		$post = $id && ! in_array( $id, $this->unseen, true ) && 'publish' === get_post_status( $id ) ? get_post( $id ) : null;
		$body = $post ? '<h1>' . $post->post_title . '</h1>' . apply_filters( 'the_content', $post->post_content ) : '';

		return [
			'headers'  => [ 'content-type' => 'text/html' ],
			'body'     => '<html><body><main>' . ( $home && ! $post ? 'Latest posts' : $body ) . '</main></body></html>',
			'response' => [
				'code'    => $post || $home ? 200 : 404,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	protected static function page( string $title, string $content = '', array $post = [] ): int {
		return self::factory()->post->create(
			$post + [
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => $title,
				'post_content' => '' === $content ? self::paragraph( self::ABOUT ) : $content,
			]
		);
	}

	protected static function paragraph( string $text ): string {
		return "<!-- wp:paragraph -->\n<p>{$text}</p>\n<!-- /wp:paragraph -->";
	}

	/**
	 * A front page, an About and a Contact page.
	 *
	 * @return array{0: int, 1: int, 2: int}
	 */
	protected static function bakery(): array {
		$home    = self::page( 'Welcome', self::paragraph( 'Fresh bread in Ely.' ) );
		$about   = self::page( 'About us' );
		$contact = self::page( 'Contact', self::paragraph( 'Call 01353 123456 or write to hello@example.com. See https://example.com/map today.' ) );
		update_option( 'show_on_front', 'page' );
		update_option( 'page_on_front', $home );

		return [ $home, $about, $contact ];
	}

	protected static function call( string $method, string $path = '', array $params = [] ): array {
		$request = new \WP_REST_Request( $method, '/plume-pro/v1/site-setup' . $path );
		if ( 'GET' === $method || 'DELETE' === $method ) {
			$request->set_query_params( $params );
		} else {
			$request->set_header( 'content-type', 'application/json' );
			$request->set_body( (string) wp_json_encode( $params ) );
		}
		$response = rest_get_server()->dispatch( $request );

		return [ $response->get_status(), (array) json_decode( (string) wp_json_encode( rest_get_server()->response_to_data( $response, false ) ), true ) ];
	}

	/**
	 * The AI's answer about the bakery. Page 1 is the front page, 2 About us, 3 Contact.
	 */
	protected static function reading( array $change = [], int $credits = 5 ): array {
		return self::reply(
			'answer',
			$change + [
				'sentence'  => 'You run a family bakery in Ely.',
				'found'     => [
					[
						'id'    => 'offer',
						'words' => 'sourdough bread, rye bread, rolls',
						'page'  => 2,
					],
					[
						'id'    => 'phone',
						'words' => '01353 123456',
						'page'  => 3,
					],
					[
						'id'    => 'email',
						'words' => 'orders@example.net',
						'page'  => 3,
					],
				],
				'answered'  => [],
				'questions' => [ 'offer', 'area', 'story' ],
				'kinds'     => [
					[
						'page' => 2,
						'kind' => 'about',
					],
					[
						'page' => 3,
						'kind' => 'home',
					],
				],
				'missing'   => [
					[
						'kind'    => 'services',
						'title'   => 'Our bread',
						'purpose' => 'What we bake.',
					],
					[
						'kind'    => 'about',
						'title'   => 'About Us',
						'purpose' => 'Who we are.',
					],
					[
						'kind'    => 'other',
						'title'   => 'Privacy policy',
						'purpose' => 'Law.',
					],
				],
			],
			$credits
		);
	}

	/**
	 * The bakery read, confirmed and every ticked page written and drawn, as an administrator.
	 *
	 * @param string[] $also Suggested new pages to tick as well.
	 * @return array{0: int, 1: int, 2: int} The pages there were.
	 */
	protected function versions( array $also = [] ): array {
		$this->editor = self::factory()->user->create( [ 'role' => 'administrator' ] );
		wp_set_current_user( $this->editor );
		$pages         = self::bakery();
		$this->replies = [ self::reading() ];
		$state         = self::call( 'POST', '/read' )[1];
		$state         = self::call(
			'POST',
			'/answers',
			[
				'version'  => $state['version'],
				'sentence' => 'We are a bakery in Ely.',
				'answers'  => [],
			]
		)[1];
		$state         = self::call(
			'POST',
			'/choices',
			[
				'version' => $state['version'],
				'design'  => $state['design'],
				'pages'   => array_fill_keys( $also, true ),
			]
		)[1];
		foreach ( array_merge( [ 'p1', 'p2', 'p3' ], $also ) as $name ) {
			self::call( 'POST', "/pages/{$name}" );
		}
		Drafts::make( (int) SetupStore::read()['version'] );

		return $pages;
	}
}
