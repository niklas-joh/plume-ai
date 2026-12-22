<?php
/**
 * A background draft's request must not change when its code moves.
 *
 * @package Plume\Tests\Unit\Content
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Content;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Mockery;
use PHPUnit\Framework\TestCase;
use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\ProviderInterface;
use Plume\Background\BackgroundRoute;
use Plume\Extension\BackgroundText;

class PostDraftingUnchangedPromptsTest extends TestCase {

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		Functions\when( '__' )->returnArg();
		Functions\when( 'get_option' )->alias(
			static fn( $key, $default = null ) => 'plume_site_token' === $key ? 'site-token' : ( 'plume_default_provider' === $key ? 'claude' : $default )
		);
		Functions\when( 'get_current_user_id' )->justReturn( 1 );
		Functions\when( 'get_user_meta' )->justReturn( '' );
		Functions\when( 'get_bloginfo' )->justReturn( 'Test Site' );
		Functions\when( 'get_locale' )->justReturn( 'en_GB' );
	}

	protected function tearDown(): void {
		( new \ReflectionProperty( BackgroundText::class, 'route' ) )->setValue( null, null );
		Monkey\tearDown();
		Mockery::close();
		parent::tearDown();
	}

	public function test_a_background_draft_asks_the_same_as_before(): void {
		$sent     = null;
		$provider = Mockery::mock( ProviderInterface::class );
		$provider->shouldReceive( 'get_default_model' )->andReturn( 'model-x' );
		$provider->shouldReceive( 'complete' )->andReturnUsing(
			static function ( CompletionRequest $request ) use ( &$sent ) {
				$sent = get_object_vars( $request );
				return new CompletionResponse( 'Text', 'model-x', 1, 1 );
			}
		);
		$route = Mockery::mock( BackgroundRoute::class );
		$route->shouldReceive( 'resolve' )->andReturn( [ 'provider' => $provider, 'managed' => false, 'skip' => '' ] );
		( new \ReflectionProperty( BackgroundText::class, 'route' ) )->setValue( null, $route );
		Functions\when( 'user_can' )->justReturn( true );

		BackgroundText::write(
			[
				'kind'  => 'draft',
				'title' => 'Winter',
				'angle' => 'soil, frost',
			],
			1,
			7,
			100
		);

		$this->assertSame(
			<<<'JSON'
{"messages":[{"role":"user","content":"Write a complete blog post with the following specifications:\n\nTitle: Winter\nKeywords to include: soil, frost\nTone: professional\nLength: approximately 600\u2013900 words\n\nWrite the post in Markdown. Use ## for main section headings and ### for sub-headings. Return only the post body \u2014 no title, no preamble, no code fence around the post."}],"system":"You are an AI writing assistant. Follow these guidelines:\nLanguage: British English. Use it unless the person writes in another language, then use theirs.\nDo not insert hyperlinks or URLs in generated content unless the user explicitly asks for one, or a tool result provides one. Never invent internal permalinks.\n\nPost generation","model":"model-x","temperature":0.7,"max_tokens":4096,"metadata":{"feature":"generator","post_title":"Winter","surface":""},"tools":[],"timeout":120}
JSON
			,
			json_encode( $sent )
		);
	}
}
