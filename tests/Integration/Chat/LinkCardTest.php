<?php
/**
 * Integration tests: an add-on's chat tool may answer with a card that leads to a Plume screen.
 *
 * @package Plume\Tests\Integration\Chat
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Chat;

use Plume\Extension\Content;
use Plume\Tests\Integration\IntegrationTestCase;

/**
 * On real WordPress, with the managed service's replies faked.
 *
 * @since NEXT_VERSION
 * @group integration
 */
class LinkCardTest extends IntegrationTestCase {

	private const ABILITY = 'plume-pro-test/change-detail';

	/**
	 * Calls made to the AI service.
	 *
	 * @var int
	 */
	private int $calls = 0;

	/**
	 * The last request made of the AI service.
	 *
	 * @var string
	 */
	private string $asked = '';

	/**
	 * Times the model asks for the tool in one reply.
	 *
	 * @var int
	 */
	private int $asked_for = 1;

	/**
	 * Times the tool ran.
	 *
	 * @var int
	 */
	private int $runs = 0;

	/**
	 * The card the tool answers with.
	 *
	 * @var array<string, string>
	 */
	private array $card = [];

	/**
	 * Offer a tool as an add-on does, to an administrator.
	 *
	 * @return void
	 */
	public function set_up(): void {
		parent::set_up();
		wp_set_current_user( self::factory()->user->create( [ 'role' => 'administrator' ] ) );
		$this->calls     = 0;
		$this->runs      = 0;
		$this->asked_for = 1;
		$this->card      = [
			'title'  => 'Your old address is in 15 places.',
			'from'   => "14 Mill Lane\nHopton",
			'to'     => '3 Station Road',
			'button' => 'See the changes',
			'url'    => admin_url( 'admin.php?page=plume-changes&id=4' ),
			'note'   => 'About 5 credits',
		];
		$this->during_abilities_init(
			fn() => wp_register_ability(
				self::ABILITY,
				[
					'label'               => 'Change a detail',
					'description'         => 'Change a contact detail across the site.',
					'category'            => 'plume-content',
					'input_schema'        => [ 'type' => 'object' ],
					'execute_callback'    => function (): array {
						++$this->runs;

						return [
							'status' => Content::CARD,
							'card'   => $this->card,
							'places' => 15,
						];
					},
					'permission_callback' => '__return_true',
					'meta'                => [
						'plume' => [
							'tool'       => 'change_contact_detail',
							'capability' => 'edit_posts',
							'writes'     => true,
						],
					],
				]
			)
		);
		add_filter( 'pre_http_request', [ $this, 'service' ], 10, 3 );
	}

	/**
	 * Withdraw the tool.
	 *
	 * @return void
	 */
	public function tear_down(): void {
		remove_filter( 'pre_http_request', [ $this, 'service' ], 10 );
		wp_unregister_ability( self::ABILITY );
		parent::tear_down();
	}

	/**
	 * Ask for the tool on the first call, and answer in words after that.
	 *
	 * @param mixed                $preempt Unused.
	 * @param array<string, mixed> $args    Request.
	 * @param string               $url     Address.
	 * @return array<string, mixed>
	 */
	public function service( $preempt, array $args, string $url ): array {
		$reply = [];
		if ( str_ends_with( $url, '/v1/chat' ) ) {
			++$this->calls;
			$this->asked = (string) $args['body'];
			$reply = 1 === $this->calls
				? [
					'tool_calls' => array_map(
						static fn( int $number ): array => [
							'id'        => "call_{$number}",
							'name'      => 'change_contact_detail',
							'arguments' => [ 'from' => '14 Mill Lane' ],
						],
						range( 1, $this->asked_for )
					),
				]
				: [ 'content' => 'I have changed it everywhere.' ];
		}

		return [
			'headers'  => [ 'content-type' => 'application/json' ],
			'body'     => (string) wp_json_encode( $reply ),
			'response' => [
				'code'    => 200,
				'message' => 'OK',
			],
			'cookies'  => [],
		];
	}

	/**
	 * Send one message in a new conversation.
	 *
	 * @return array{0: array<string, mixed>, 1: array<string, mixed>} The reply, and the same reply reloaded.
	 */
	private function send(): array {
		$conversation = (int) $this->rest_do( 'POST', '/plume/v1/conversations', [ 'title' => 'Moved' ] )->get_data()['id'];
		$route        = "/plume/v1/conversations/{$conversation}/messages";
		$reply        = $this->rest_do( 'POST', $route, [ 'content' => 'We have moved.' ] );
		$this->assertSame( 200, $reply->get_status() );
		$rows = $this->rest_do( 'GET', $route )->get_data();

		return [ $reply->get_data(), (array) end( $rows ) ];
	}

	/**
	 * The card ends the turn, its title is the reply, and it is there again after a reload.
	 *
	 * @return void
	 */
	public function test_a_card_ends_the_turn_and_is_kept_with_the_reply(): void {
		$posts = wp_count_posts()->draft;

		[ $reply, $stored ] = $this->send();

		$this->assertSame( 1, $this->calls, 'The model is not asked again, so it cannot claim a change.' );
		$this->assertSame( 'Your old address is in 15 places.', $reply['content'] );
		$this->assertSame( $this->card['url'], $reply['link_card']['url'] );
		$this->assertSame( "14 Mill Lane\nHopton", $reply['link_card']['from'] );
		$this->assertSame( $reply['link_card'], $stored['link_card'] );
		$this->assertSame( 'Looking through your site', $stored['steps'][0]['label'] );
		$this->assertNull( $reply['pending_plan'] );
		$this->assertSame( $posts, wp_count_posts()->draft );
	}

	/**
	 * The turn ends at the card, so a tool asked for beside it is not run.
	 *
	 * @return void
	 */
	public function test_only_the_first_card_tool_in_a_reply_runs(): void {
		$this->asked_for = 2;

		[ $reply ] = $this->send();

		$this->assertSame( 1, $this->runs );
		$this->assertSame( 'Your old address is in 15 places.', $reply['content'] );
	}

	/**
	 * A card that would lead anywhere but a Plume screen of this site is not shown.
	 *
	 * @dataProvider other_addresses
	 * @param string $url Address, or the end of one inside the admin.
	 * @return void
	 */
	public function test_a_card_leading_elsewhere_is_left_out( string $url ): void {
		$this->card['url'] = str_starts_with( $url, 'admin:' ) ? admin_url( substr( $url, 6 ) ) : $url;

		[ $reply, $stored ] = $this->send();

		$this->assertArrayNotHasKey( 'link_card', $reply );
		$this->assertArrayNotHasKey( 'link_card', $stored );
		$this->assertSame( 2, $this->calls, 'With no card to show, the turn goes on.' );
		$this->assertStringContainsString( 'Nothing was changed.', $this->asked );
	}

	/**
	 * @return array<string, array{0: string}>
	 */
	public static function other_addresses(): array {
		return [
			'another site'          => [ 'https://example.com/wp-admin/admin.php?page=plume' ],
			'a script'              => [ 'javascript:alert(1)' ],
			'another admin screen'  => [ 'admin:options-general.php?page=plume' ],
			'another plugin screen' => [ 'admin:admin.php?page=other' ],
		];
	}
}
