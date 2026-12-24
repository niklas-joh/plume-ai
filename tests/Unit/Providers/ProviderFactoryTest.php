<?php
namespace Plume\Tests\Unit\Providers;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Providers\ProviderFactory;
use Plume\Providers\ClaudeProvider;
use Plume\Providers\OpenAIProvider;
use Plume\Providers\GeminiProvider;
use Plume\Providers\OllamaProvider;
use Plume\Providers\ProviderException;
use Plume\Providers\WordPressAiProvider;
use Plume\Settings\ProviderSettings;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

class ProviderFactoryTest extends TestCase {

    protected function setUp(): void    { parent::setUp(); Monkey\setUp(); \Plume\Tiers\WorkerConfig::reset_memo(); }
    protected function tearDown(): void { Monkey\tearDown(); parent::tearDown(); }

    private function make_settings(): ProviderSettings {
        // ProviderSettings reads from wp_options — mock get_option to return empty (no key).
        Functions\when( 'get_option' )->justReturn( [] );
        Functions\when( 'sanitize_key' )->alias( fn($v) => $v );
        return new ProviderSettings();
    }


    /**
     * Build a factory over a fake ProviderSettings and a stubbed catalogue.
     *
     * @param string[]    $keys        Providers the site has its own key for.
     * @param string      $tier        Site tier.
     * @param string[]    $enabled     Providers the Worker reports as enabled.
     * @param string|bool $default     Stored plume_default_provider (false = unset).
     * @param string|bool $image       Stored plume_image_provider (false = unset).
     */
    private function make_factory( array $keys, string $tier, array $enabled, $default = 'claude', $image = false ): ProviderFactory {
        $stored = WorkerAnswers::remembered( 'pro_managed' === $tier ? $tier : 'free', [], [ 'enabled_providers' => $enabled ] );
        Functions\when( 'get_option' )->alias(
            fn( $k, $d = null ) => match ( $k ) {
                'plume_worker_config'    => $stored,
                'plume_default_provider' => $default,
                'plume_image_provider'   => $image,
                'plume_site_tier'        => $tier,
                default                  => ( is_array( $d ) ? $d : '' ),
            }
        );
        Functions\when( 'get_transient' )->justReturn( false );
        return new ProviderFactory( $this->make_settings_double( $keys ) );
    }

    /**
     * The ProviderSettings double the factory helpers share.
     *
     * Extracted from make_factory() so make_ai_factory() can hand the same double to a
     * subclass, rather than wrapping a built factory and delegating methods one by one.
     * A wrapper would leave the parent's readonly $settings uninitialised, and the
     * first method that reads it, such as is_managed_route(), would fail on a detail
     * that has nothing to do with the test.
     *
     * @param string[] $keys Providers the site has its own key for.
     */
    private function make_settings_double( array $keys ): ProviderSettings {
        return new class( $keys ) extends ProviderSettings {
            /** @param string[] $keys */
            public function __construct( private array $keys ) {}
            public function has_key( string $provider ): bool {
                return in_array( $provider, $this->keys, true );
            }
            public function has_any_key(): bool {
                return array() !== $this->keys;
            }
            public function get_api_key( string $provider ): string {
                return $this->has_key( $provider ) ? 'key' : '';
            }
        };
    }

    /**
     * The same factory, but with the WordPress AI Client reported as available.
     *
     * A subclass rather than an injected dependency because ai_client_available() is
     * protected for exactly this purpose: the production body is one `return false`,
     * and the phase that makes the AI Client available replaces that body and not the signature, so
     * this subclass keeps working without being rewritten.
     *
     * It declares no constructor, so it inherits the real one and the parent's readonly
     * $settings is properly initialised. Every other method therefore behaves exactly
     * as in production.
     *
     * @param string[]    $keys  Providers the site has its own key for.
     * @param string      $tier  Site tier.
     * @param string|bool $image Stored plume_image_provider.
     */
    private function make_ai_factory( array $keys, string $tier, $image ): ProviderFactory {
        // Reuse make_factory() purely for its option and transient stubbing, then build
        // the subclass over the same settings double.
        $this->make_factory( $keys, $tier, [ 'claude' ], 'claude', $image );

        return new class( $this->make_settings_double( $keys ) ) extends ProviderFactory {
            protected function ai_client_available( string $capability ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
                return true;
            }
        };
    }

    /**
     * The real factory, with only the uncached question to core answered by the test.
     *
     * Everything above that question runs as in production, including the transient the
     * answer is kept in, which is stubbed as a store the test can read back. Core is
     * answered by overriding the probe rather than defining `wp_ai_client_prompt`,
     * because Brain Monkey makes that a real global for the rest of the PHPUnit process.
     *
     * @param bool                                          $answer What core says about an image.
     * @param string|bool                                   $image  Stored plume_image_provider.
     * @param array<string, array{value: mixed, ttl: int}> &$store  Transients written during the test.
     * @return ProviderFactory&object{probes: int}
     */
    private function make_probe_factory( bool $answer, $image, array &$store = [] ): ProviderFactory {
        $this->make_factory( [], 'free', [ 'claude' ], 'claude', $image );
        Functions\when( 'get_transient' )->alias(
            static function ( string $key ) use ( &$store ) {
                return $store[ $key ]['value'] ?? false;
            }
        );
        Functions\when( 'set_transient' )->alias(
            static function ( string $key, $value, int $ttl ) use ( &$store ): bool {
                $store[ $key ] = [
                    'value' => $value,
                    'ttl'   => $ttl,
                ];
                return true;
            }
        );

        return new class( $this->make_settings_double( [] ), $answer ) extends ProviderFactory {
            public int $probes = 0;
            public function __construct( ProviderSettings $settings, private bool $answer ) {
                parent::__construct( $settings );
            }
            protected function probe_ai_client_image(): bool {
                ++$this->probes;
                return $this->answer;
            }
            public function ask( string $capability ): bool {
                return $this->ai_client_available( $capability );
            }
        };
    }

    public function test_make_returns_claude_provider(): void {
        $factory = new ProviderFactory( $this->make_settings() );
        $this->assertInstanceOf( ClaudeProvider::class, $factory->make( 'claude' ) );
    }

    public function test_make_returns_openai_provider(): void {
        $factory = new ProviderFactory( $this->make_settings() );
        $this->assertInstanceOf( OpenAIProvider::class, $factory->make( 'openai' ) );
    }

    public function test_make_returns_gemini_provider(): void {
        $factory = new ProviderFactory( $this->make_settings() );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make( 'gemini' ) );
    }

    public function test_make_throws_for_unknown_provider(): void {
        $factory = new ProviderFactory( $this->make_settings() );
        $this->expectException( \InvalidArgumentException::class );
        $factory->make( 'nonexistent' );
    }

    public function test_make_default_reads_from_options(): void {
        // An own OpenAI key makes the stored default honoured (no managed substitution).
        $factory = $this->make_factory( [ 'openai' ], 'free', [ 'claude' ], 'openai' );
        $this->assertInstanceOf( OpenAIProvider::class, $factory->make_default() );
    }

    public function test_default_slug_reads_an_empty_value_as_claude(): void {
        Functions\when( 'get_option' )->justReturn( '' );
        $this->assertSame( 'claude', ProviderFactory::default_slug() );

        Functions\when( 'get_option' )->justReturn( 'openai' );
        $this->assertSame( 'openai', ProviderFactory::default_slug() );
    }

    public function test_make_default_falls_back_to_claude(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], false );
        $this->assertInstanceOf( ClaudeProvider::class, $factory->make_default() );
    }

    public function test_make_image_provider_returns_gemini_by_default(): void {
        Functions\when( 'get_option' )->alias( fn( $k, $d = null ) =>
            in_array( $k, [ 'plume_image_provider', 'plume_default_provider' ], true ) ? false : ( is_array( $d ) ? $d : [] )
        );
        Functions\when( 'sanitize_key' )->alias( fn($v) => $v );
        $factory = new ProviderFactory( new ProviderSettings() );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make_image_provider() );
    }

    // ── resolve_text_slug ─────────────────────────────────────────────────────

    // Managed credits run on Claude only, so a keyless site with another provider stored
    // is answered by Claude. The Worker refuses OpenAI and Gemini by name.
    /**
     * @return array<string, array{string, string[], string, string[], string}>
     */
    public static function resolve_matrix(): array {
        return [
            'openai, no key, free, disabled'     => [ 'openai', [], 'free', [ 'claude' ], 'claude' ],
            'openai, no key, pro_managed'        => [ 'openai', [], 'pro_managed', [ 'claude' ], 'claude' ],
            'gemini, no key, free, disabled'     => [ 'gemini', [], 'free', [ 'claude' ], 'claude' ],
            'gemini, no key, pro_managed'        => [ 'gemini', [], 'pro_managed', [ 'claude' ], 'claude' ],
            'openai, own key, free, disabled'    => [ 'openai', [ 'openai' ], 'free', [ 'claude' ], 'openai' ],
            'openai, no key, pro_byok'           => [ 'openai', [], 'pro_byok', [ 'claude' ], 'openai' ],
            'gemini, no key, free, enabled'      => [ 'gemini', [], 'free', [ 'claude', 'gemini' ], 'gemini' ],
            'ollama'                             => [ 'ollama', [], 'free', [ 'claude' ], 'ollama' ],
            'empty slug'                         => [ '', [], 'free', [ 'claude' ], 'claude' ],
            'openai, only a Claude key (mixed)'  => [ 'openai', [ 'claude' ], 'free', [ 'claude' ], 'openai' ],
        ];
    }

    /**
     * @dataProvider resolve_matrix
     * @param string   $slug     Requested slug.
     * @param string[] $keys     Own keys.
     * @param string   $tier     Tier.
     * @param string[] $enabled  Enabled providers.
     * @param string   $expected Expected slug.
     */
    public function test_resolve_text_slug( string $slug, array $keys, string $tier, array $enabled, string $expected ): void {
        $factory = $this->make_factory( $keys, $tier, $enabled );
        $this->assertSame( $expected, $factory->resolve_text_slug( $slug, $tier ) );
    }

    // ── missing_key_for ───────────────────────────────────────────────────────

    // A site with no key at all is answered by Claude, so it is not told to add one.
    /**
     * @return array<string, array{string, string[], string, string[], bool}>
     */
    public static function missing_key_matrix(): array {
        return [
            'Claude key only, openai disabled' => [ 'openai', [ 'claude' ], 'free', [ 'claude' ], true ],
            'no keys at all'                   => [ 'openai', [], 'free', [ 'claude' ], false ],
            'OpenAI key present'               => [ 'openai', [ 'openai' ], 'free', [ 'claude' ], false ],
            'pro_byok'                         => [ 'openai', [ 'claude' ], 'pro_byok', [ 'claude' ], false ],
            'openai enabled'                   => [ 'openai', [ 'claude' ], 'free', [ 'claude', 'openai' ], false ],
            'ollama'                           => [ 'ollama', [ 'claude' ], 'free', [ 'claude' ], false ],
        ];
    }

    /**
     * @dataProvider missing_key_matrix
     * @param string   $slug     Requested slug.
     * @param string[] $keys     Own keys.
     * @param string   $tier     Tier.
     * @param string[] $enabled  Enabled providers.
     * @param bool     $expected Expected result.
     */
    public function test_missing_key_for( string $slug, array $keys, string $tier, array $enabled, bool $expected ): void {
        $factory = $this->make_factory( $keys, $tier, $enabled );
        $this->assertSame( $expected, $factory->missing_key_for( $slug, $tier ) );
    }

    // ── label ─────────────────────────────────────────────────────────────────

    public function test_label_returns_brand_names_and_falls_back_to_ucfirst(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ] );
        $this->assertSame( 'Claude', $factory->label( 'claude' ) );
        $this->assertSame( 'OpenAI', $factory->label( 'openai' ) );
        $this->assertSame( 'Gemini', $factory->label( 'gemini' ) );
        $this->assertSame( 'Ollama', $factory->label( 'ollama' ) );
        $this->assertSame( 'Mistral', $factory->label( 'mistral' ) );
    }

    // ── make_default / make_image_provider ────────────────────────────────────

    /**
     * @return array<string, array{string, string}>
     */
    public static function keyless_stored_providers(): array {
        return [
            'openai, free'        => [ 'openai', 'free' ],
            'gemini, free'        => [ 'gemini', 'free' ],
            'openai, pro_managed' => [ 'openai', 'pro_managed' ],
            'gemini, pro_managed' => [ 'gemini', 'pro_managed' ],
        ];
    }

    /**
     * @dataProvider keyless_stored_providers
     * @param string $slug Stored default provider.
     * @param string $tier Tier.
     */
    public function test_make_default_without_any_key_is_answered_by_claude( string $slug, string $tier ): void {
        $factory = $this->make_factory( [], $tier, [ 'claude' ], $slug );
        $this->assertInstanceOf( ClaudeProvider::class, $factory->make_default() );
    }

    public function test_make_default_on_a_mixed_site_throws_provider_key_missing(): void {
        Functions\when( '__' )->returnArg();
        $factory = $this->make_factory( [ 'claude' ], 'free', [ 'claude' ], 'openai' );

        try {
            $factory->make_default();
            $this->fail( 'Expected a ProviderException.' );
        } catch ( ProviderException $e ) {
            $this->assertSame( 'provider_key_missing', $e->get_error_code() );
            $this->assertSame(
                'You have not added an API key for OpenAI. Add one under Settings → Providers, or choose another model or provider there.',
                $e->getMessage()
            );
        }
    }

    public function test_make_image_provider_is_not_affected_by_managed_catalogue(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'gemini' );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make_image_provider() );

        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'openai' );
        $this->assertInstanceOf( OpenAIProvider::class, $factory->make_image_provider() );
    }

    // ── resolve_image_slug / make_image_provider ──────────────────────────────

    /**
     * IA1: a falsy stored value keeps the historic Gemini default.
     *
     * The get_option() stub in this suite ignores its default argument, so this models
     * "unset" as `false`, which is what the stub returns. The real unset path is covered
     * by reasoning: the default is '', which is empty, so it resolves as `false` does.
     */
    public function test_resolve_image_slug_defaults_to_gemini_when_option_unset(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', false );
        $this->assertSame( 'gemini', $factory->resolve_image_slug() );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make_image_provider() );
    }

    /**
     * IA2: a falsy stored value keeps the historic Gemini default.
     *
     * The data provider covers '' and the two values a strict `'' === $stored`
     * comparison would have missed. The method this replaced guarded with
     * `! empty( $slug )`, and ImagesModule calls make_image_provider() outside any
     * try, so sending a falsy value to make() would be a 500 rather than a quiet
     * fallback. That is why the guard is `empty()` and why this is a data provider
     * rather than one case.
     *
     * @dataProvider falsy_stored_values
     * @param mixed $stored Stored plume_image_provider value.
     * @return void
     */
    public function test_resolve_image_slug_treats_falsy_as_unset( $stored ): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', $stored );
        $this->assertSame( 'gemini', $factory->resolve_image_slug() );
    }

    /** @return array<string, array{0: mixed}> */
    public static function falsy_stored_values(): array {
        return [
            'empty string'  => [ '' ],
            'string zero'   => [ '0' ],
            'integer zero'  => [ 0 ],
            'boolean false' => [ false ],
        ];
    }

    /**
     * IA3: a stored native slug is honoured unchanged.
     *
     * @dataProvider native_image_slugs
     * @param string $stored Stored slug.
     * @param string $class  Provider class it must build.
     * @return void
     */
    public function test_resolve_image_slug_honours_native_slugs( string $stored, string $class ): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', $stored );
        $this->assertSame( $stored, $factory->resolve_image_slug() );
        $this->assertInstanceOf( $class, $factory->make_image_provider() );
    }

    /** @return array<string, array{0: string, 1: class-string}> */
    public static function native_image_slugs(): array {
        return [
            'claude' => [ 'claude', ClaudeProvider::class ],
            'openai' => [ 'openai', OpenAIProvider::class ],
            'gemini' => [ 'gemini', GeminiProvider::class ],
            'ollama' => [ 'ollama', OllamaProvider::class ],
        ];
    }

    /**
     * IA4: 'auto' generates images through Gemini when the AI Client cannot serve one.
     *
     * That is most sites, because core ships no provider of its own.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_resolve_image_slug_maps_auto_to_gemini_when_the_ai_client_cannot_serve(): void {
        $factory = $this->make_probe_factory( false, 'auto' );
        $this->assertSame( 'gemini', $factory->resolve_image_slug() );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make_image_provider() );
    }

    public function test_no_provider_is_asked_about_images_while_the_site_waits(): void {
        $factory = $this->make_probe_factory( true, 'auto' );
        $options = [ 'plume_image_provider' => 'auto', 'plume_own_writer' => 1 ];
        Functions\when( 'get_option' )->alias( static fn( $key, $default = null ) => $options[ $key ] ?? $default );

        $this->assertSame( 'gemini', $factory->resolve_image_slug() );
        $this->assertSame( 0, $factory->probes );
    }

    /**
     * IA5: an unrecognised stored value still fails closed in make().
     *
     * Pins the pre-existing behaviour recorded in issue #1274 rather than fixing it.
     * resolve_image_slug() passes the value through, and make() throws, which is what
     * happens today.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_resolve_image_slug_passes_an_unknown_value_through(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'banana' );
        $this->assertSame( 'banana', $factory->resolve_image_slug() );

        $this->expectException( \InvalidArgumentException::class );
        $factory->make_image_provider();
    }

    /**
     * IA-extra: a stored AI_CLIENT_SLUG throws ProviderException, not InvalidArgumentException,
     * while the AI Client cannot serve an image.
     *
     * Plume never writes the slug, but it can be stored: the onboarding route's `enum` is
     * disabled by its `sanitize_callback` (issue #1272). This is what stops such a site
     * making a live, billed call through the provider the factory can now build, because
     * make_ai_client_provider() asks ai_client_available() itself. The factory here is
     * the real one, with core answering that it cannot serve an image. A 422
     * ProviderException is also a better surface than a 500 InvalidArgumentException.
     *
     * @return void
     */
    public function test_stored_ai_client_slug_throws_provider_exception(): void {
        // make_ai_client_provider() calls __(), which Brain Monkey does not define by default.
        Functions\when( '__' )->returnArg();

        $factory = $this->make_probe_factory( false, ProviderFactory::AI_CLIENT_SLUG );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug() );

        try {
            $factory->make_image_provider();
            $this->fail( 'Expected ProviderException for a stored AI_CLIENT_SLUG.' );
        } catch ( ProviderException $e ) {
            $this->assertSame( 'ai_client_unavailable', $e->get_error_code() );
            $this->assertSame( 422, $e->get_http_status() );
            $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $e->get_provider() );
            $this->assertFalse( $e->is_retryable() );
        }
    }

    /**
     * IA6: the routing is unchanged from the expression it replaced, value by value.
     *
     * The old body was `make( ! empty( $slug ) ? $slug : 'gemini' )` over
     * `get_option( 'plume_image_provider', 'gemini' )`. Every value except 'auto' must
     * resolve identically, and 'auto' is the single intended difference, so the loop
     * asserts the parity directly rather than trusting the comment above the guard.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_resolve_image_slug_matches_the_expression_it_replaced(): void {
        foreach ( [ false, '', '0', 0, 'claude', 'openai', 'gemini', 'ollama', 'banana' ] as $stored ) {
            $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', $stored );
            $expected = ! empty( $stored ) ? (string) $stored : 'gemini';
            $this->assertSame(
                $expected,
                $factory->resolve_image_slug(),
                sprintf( 'Stored %s must resolve as it did before.', var_export( $stored, true ) )
            );
        }
    }

    /**
     * IA7: image_provider_choices() is the native list plus 'auto', in order.
     *
     * The order is asserted because the constant it builds on is load-bearing: see the
     * PHPDoc on NATIVE_PROVIDERS. 'auto' goes last so the native slugs keep their
     * existing positions.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_image_provider_choices_is_the_native_list_plus_auto(): void {
        $this->assertSame(
            [ 'claude', 'openai', 'gemini', 'ollama', 'auto' ],
            ProviderFactory::image_provider_choices()
        );
    }

    // ── the AI Client route ───────────────────────────────────────────────────

    /** IB1: 'auto' takes the AI Client once it can serve an image. */
    public function test_resolve_image_slug_takes_the_ai_client_when_available(): void {
        $factory = $this->make_ai_factory( [], 'free', 'auto' );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug() );
    }

    /**
     * IB2: a site with its own key still takes the AI Client on Automatic.
     *
     * Images have no own-key check by design, unlike text. The site chose Automatic,
     * and that choice is the consent; substituting its stored key would make the
     * setting mean something different on a site that happens to have one.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_an_own_key_does_not_override_the_auto_image_route(): void {
        $factory = $this->make_ai_factory( [ 'gemini' ], 'pro_byok', 'auto' );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug() );
    }

    /**
     * IB3: a managed, keyless site still takes the AI Client on Automatic.
     *
     * is_managed_route( 'gemini', 'free' ) is true here, and it is deliberately not an
     * input to image routing: images never go through the managed proxy, so there is no
     * billed path to divert away from. This is the one rule where image routing and
     * text routing differ, so it gets its own case rather than a comment.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_the_managed_route_does_not_override_the_auto_image_route(): void {
        $factory = $this->make_ai_factory( [], 'free', 'auto' );
        $this->assertTrue( $factory->is_managed_route( 'gemini', 'free' ) );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug() );
    }

    /**
     * IB4: tier does not gate the image route.
     *
     * The loop is the assertion: a per-tier rule added later would have to break this
     * test to get in, which is the point. Text routing is tier-sensitive and is not
     * touched here.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_tier_does_not_gate_the_auto_image_route(): void {
        foreach ( [ 'free', 'pro', 'pro_byok', 'business' ] as $tier ) {
            $factory = $this->make_ai_factory( [], $tier, 'auto' );
            $this->assertSame(
                ProviderFactory::AI_CLIENT_SLUG,
                $factory->resolve_image_slug(),
                "Tier '{$tier}' must not change the image route."
            );
        }
    }

    /**
     * IB5: with the AI Client reported as available, the seam builds its provider.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_the_ai_client_route_builds_the_provider_when_available(): void {
        $factory = $this->make_ai_factory( [], 'free', 'auto' );

        $provider = $factory->make_image_provider();

        $this->assertInstanceOf( WordPressAiProvider::class, $provider );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $provider->get_slug() );
    }

    /**
     * IB6: reading an image never takes the AI Client, even when it is available.
     *
     * The counterpart to IB1 and the reason the two resolvers exist separately. If this
     * ever fails, alt text switches off silently rather than loudly, because
     * SeoModule::fallback_image_provider() swallows every Throwable into null.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_vision_never_takes_the_ai_client_even_when_available(): void {
        foreach ( ProviderFactory::image_provider_choices() as $stored ) {
            $factory = $this->make_ai_factory( [], 'free', $stored );
            $this->assertContains(
                $factory->resolve_vision_slug(),
                ProviderFactory::NATIVE_PROVIDERS,
                "Stored '{$stored}' must still read images through a native provider."
            );
        }
    }

    /**
     * IB8: the answer is asked of core once, then kept, so an admin screen never pays for it twice.
     *
     * Core's own cache is the object cache, which a site without a persistent one loses
     * between requests, and a cold check may be a model-list request to the provider.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_the_availability_answer_is_kept_for_five_minutes(): void {
        $store   = [];
        $factory = $this->make_probe_factory( true, 'auto', $store );

        $this->assertTrue( $factory->ask( 'image' ) );
        $this->assertTrue( $factory->ask( 'image' ) );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug() );

        $this->assertSame( 1, $factory->probes );
        $this->assertSame( '1', $store['plume_wp_ai_image_available']['value'] );
        $this->assertSame( 300, $store['plume_wp_ai_image_available']['ttl'] );
    }

    /** IB9: a no is kept too, because most sites answer no and each would otherwise pay on every screen. */
    public function test_a_no_is_kept_as_well(): void {
        $store   = [];
        $factory = $this->make_probe_factory( false, 'auto', $store );

        $this->assertFalse( $factory->ask( 'image' ) );
        $this->assertFalse( $factory->ask( 'image' ) );

        $this->assertSame( 1, $factory->probes );
        $this->assertSame( '0', $store['plume_wp_ai_image_available']['value'] );
    }

    /** IB10: something else stored under the key, such as a transient from another plugin's bug, is not believed. */
    public function test_a_stored_value_that_is_not_one_or_zero_is_asked_again(): void {
        $store   = [ 'plume_wp_ai_image_available' => [ 'value' => 'maybe', 'ttl' => 300 ] ];
        $factory = $this->make_probe_factory( true, 'auto', $store );

        $this->assertTrue( $factory->ask( 'image' ) );
        $this->assertSame( 1, $factory->probes );
    }

    /** IB11: only images and text are served, so anything else is a no and never asks core. */
    public function test_a_capability_other_than_image_or_text_is_never_available(): void {
        $store   = [];
        $factory = $this->make_probe_factory( true, 'auto', $store );

        $this->assertFalse( $factory->ask( 'video' ) );
        $this->assertSame( 0, $factory->probes );
        $this->assertSame( [], $store );
    }

    /** IB12: a stored wp_ai builds the provider once core says yes, through the same switch as the routing. */
    public function test_a_stored_ai_client_slug_builds_the_provider_when_core_says_yes(): void {
        $factory = $this->make_probe_factory( true, ProviderFactory::AI_CLIENT_SLUG );

        $this->assertInstanceOf( WordPressAiProvider::class, $factory->make_image_provider() );
    }

    /** IB7: the AI Client gets a brand name, not ucfirst( 'wp_ai' ). */
    public function test_label_names_the_ai_client(): void {
        $factory = new ProviderFactory( $this->make_settings() );
        $this->assertSame( 'WordPress AI', $factory->label( ProviderFactory::AI_CLIENT_SLUG ) );
    }

    // ── resolve_vision_slug / make_vision_provider ────────────────────────────

    /** T17: an unset plume_image_provider keeps the historic Gemini default. */
    public function test_resolve_vision_slug_defaults_to_gemini_when_option_unset(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', false );
        $this->assertSame( 'gemini', $factory->resolve_vision_slug() );
    }

    /**
     * T17b: a falsy stored value keeps the historic Gemini default.
     *
     * make_image_provider() guards with `! empty( $slug )`, and '0' is falsy in PHP,
     * so it has always resolved to Gemini. resolve_vision_slug() must match, or a
     * site with '0' stored would start throwing in make(), which
     * SeoModule::fallback_image_provider() swallows into null: alt text would
     * silently switch off. This pins the parity rather than trusting the comment.
     */
    public function test_resolve_vision_slug_treats_a_falsy_stored_value_as_unset(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', '0' );
        $this->assertSame( 'gemini', $factory->resolve_vision_slug() );
    }

    /** T17c: an explicitly empty stored value keeps the historic Gemini default. */
    public function test_resolve_vision_slug_treats_empty_string_as_unset(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', '' );
        $this->assertSame( 'gemini', $factory->resolve_vision_slug() );
    }

    /** T17d: integer zero is cast to '0' which is falsy; keeps the historic Gemini default. */
    public function test_resolve_vision_slug_treats_integer_zero_as_unset(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 0 );
        $this->assertSame( 'gemini', $factory->resolve_vision_slug() );
    }

    /**
     * T18: 'auto' reads images through Gemini.
     *
     * This inverts the assertion the previous slice made, and deliberately so. There,
     * 'auto' was not yet selectable, and mapping it would have converted a throw that
     * nothing could reach into a billed Gemini call. Here the `image_provider` enum
     * admits 'auto' in the same change, so the mapping is the intended behaviour and
     * its absence would be the defect: a site that chooses Automatic and then has
     * 'auto' fall through to make() would lose alt text with nothing surfaced to it,
     * because SeoModule::fallback_image_provider() swallows the throw into null.
     *
     * @since NEXT_VERSION
     * @return void
     */
    public function test_resolve_vision_slug_maps_auto_to_gemini(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'auto' );
        $this->assertSame( 'gemini', $factory->resolve_vision_slug() );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make_vision_provider() );
    }

    /** T20: a stored native slug is honoured unchanged. */
    public function test_resolve_vision_slug_honours_stored_openai(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'openai' );
        $this->assertSame( 'openai', $factory->resolve_vision_slug() );
        $this->assertInstanceOf( OpenAIProvider::class, $factory->make_vision_provider() );
    }

    /** T21: Ollama is a native slug like any other on the vision route. */
    public function test_resolve_vision_slug_honours_stored_ollama(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'ollama' );
        $this->assertSame( 'ollama', $factory->resolve_vision_slug() );
        $this->assertInstanceOf( OllamaProvider::class, $factory->make_vision_provider() );
    }

    /**
     * T23: every selectable value resolves to a native provider, 'auto' included.
     *
     * The loop rather than a single case is the point: the guarantee is "never the
     * adapter, for any value the settings route accepts", not "not this one". It reads
     * the choice list from image_provider_choices(), so widening that list in a later
     * phase extends this guarantee automatically instead of silently escaping it.
     */
    public function test_resolve_vision_slug_always_returns_a_native_provider(): void {
        foreach ( ProviderFactory::image_provider_choices() as $stored ) {
            $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', $stored );
            $this->assertContains(
                $factory->resolve_vision_slug(),
                ProviderFactory::NATIVE_PROVIDERS,
                "Stored value '{$stored}' must resolve to a native provider."
            );
        }
    }

    /**
     * T24: an unrecognised stored value still fails closed in make().
     *
     * SeoModule catches this and returns null, exactly as it does today.
     */
    public function test_make_vision_provider_throws_for_an_unknown_stored_value(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ], 'claude', 'banana' );
        $this->expectException( \InvalidArgumentException::class );
        $factory->make_vision_provider();
    }

    // ── Factory closure ──────────────────────────────────────────────────────

    /** T25: the AI Client slug is never buildable through the public factory. */
    public function test_make_throws_for_the_ai_client_slug(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ] );
        $this->expectException( \InvalidArgumentException::class );
        $factory->make( 'wp_ai' );
    }

    /** T26: 'auto' is a stored route value and must never reach make(). */
    public function test_make_throws_for_auto(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ] );
        $this->expectException( \InvalidArgumentException::class );
        $factory->make( 'auto' );
    }

    /**
     * T28: get_all() returns exactly the four native providers, in order.
     *
     * The order is asserted, not just the membership: get_all() answers
     * GET /plume/v1/providers and ChatApp.jsx falls back to data[ 0 ].slug, so the
     * first element is the provider a fresh browser selects on some sites.
     */
    public function test_get_all_returns_the_native_providers_in_order(): void {
        $factory = $this->make_factory( [], 'free', [ 'claude' ] );
        $this->assertSame(
            [ 'claude', 'openai', 'gemini', 'ollama' ],
            array_map( fn( $p ) => $p->get_slug(), $factory->get_all() )
        );
    }

    /** T29: get_available() can only ever report native providers. */
    public function test_get_available_reports_only_native_providers(): void {
        $factory = $this->make_factory( [ 'claude', 'openai', 'gemini' ], 'free', [ 'claude' ] );
        $slugs   = array_map( fn( $p ) => $p->get_slug(), $factory->get_available() );

        $this->assertNotContains( 'wp_ai', $slugs );
        foreach ( $slugs as $slug ) {
            $this->assertContains( $slug, ProviderFactory::NATIVE_PROVIDERS );
        }
    }

    /**
     * A factory for the text route, with only the two questions to core answered by the test.
     *
     * Every routing row runs as in production. The kept answer is an option store the test can
     * read back, and the real option writer is stubbed to record the autoload flag.
     *
     * @param string[]             $keys    Providers the site has its own key for.
     * @param string               $tier    Site tier.
     * @param string               $default Stored plume_default_provider.
     * @param array<string, mixed> &$store  Options written during the test.
     * @param bool                 $text    What core says about text.
     * @param bool                 $image   What core says about images.
     * @param string               $route   Stored plume_text_route.
     * @param bool                 $present Whether core has an AI Client at all.
     * @return ProviderFactory&object{probes: int}
     */
    private function make_text_factory( array $keys, string $tier, string $default, array &$store, bool $text = true, bool $image = false, string $route = 'auto', bool $present = true ): ProviderFactory {
        Functions\when( '__' )->returnArg();
        $stored = WorkerAnswers::remembered( 'pro_managed' === $tier ? $tier : 'free', [], [ 'enabled_providers' => [ 'claude', 'openai', 'gemini' ], 'models' => [] ] );
        Functions\when( 'get_option' )->alias(
            static function ( string $k, $d = null ) use ( $tier, $default, $route, &$store, $stored ) {
                return match ( $k ) {
                    'plume_worker_config'    => $stored,
                    'plume_default_provider' => $default,
                    'plume_site_tier'        => $tier,
                    'plume_text_route'       => $route,
                    default                  => $store[ $k ]['value'] ?? ( is_array( $d ) ? $d : '' ),
                };
            }
        );
        Functions\when( 'update_option' )->alias(
            static function ( string $k, $value, $autoload = null ) use ( &$store ): bool {
                $store[ $k ] = [
                    'value'    => $value,
                    'autoload' => $autoload,
                ];
                return true;
            }
        );
        Functions\when( 'get_transient' )->justReturn( false );

        return new class( $this->make_settings_double( $keys ), $text, $image, $present ) extends ProviderFactory {
            public int $probes = 0;
            public function __construct( ProviderSettings $settings, private bool $text, private bool $image, private bool $present ) {
                parent::__construct( $settings );
            }
            public function ai_client_present(): bool {
                return $this->present;
            }
            protected function probe_ai_client_text( string $provider = '' ): bool {
                ++$this->probes;
                return $this->text;
            }
            protected function probe_ai_client_image(): bool {
                return $this->image;
            }
        };
    }

    /** TX1: a site with nothing of Plume's and a text-capable AI Client writes through it, even when images are not served. */
    public function test_text_takes_the_ai_client_when_the_site_has_nothing_of_plumes(): void {
        $store    = [];
        $provider = $this->make_text_factory( [], 'pro_byok', 'claude', $store )->make_default();

        $this->assertInstanceOf( WordPressAiProvider::class, $provider );
    }

    /** TX2: the kill switch, and any value that is not exactly `auto`, keeps text native. */
    public function test_text_stays_native_unless_the_route_is_auto(): void {
        foreach ( [ 'native', 'off', '' ] as $route ) {
            $store = [];
            $this->assertInstanceOf(
                ClaudeProvider::class,
                $this->make_text_factory( [], 'pro_byok', 'claude', $store, true, false, $route )->make_default(),
                "route '{$route}'"
            );
        }
    }

    /** TX3: a connected provider outranks the managed credits, on every tier, and a site without one stays on the managed service. */
    public function test_text_on_a_managed_site_takes_the_connected_provider_first(): void {
        foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
            $store = [];
            $this->assertInstanceOf(
                WordPressAiProvider::class,
                $this->make_text_factory( [], $tier, 'claude', $store )->make_default(),
                $tier
            );

            $store   = [];
            $factory = $this->make_text_factory( [], $tier, 'claude', $store, false );
            $this->assertInstanceOf( ClaudeProvider::class, $factory->make_default(), "{$tier} with no connection" );
        }
    }

    /** A provider connected in WordPress writes posts and SEO text whatever is stored, so nothing reaches the Worker. */
    public function test_text_with_openai_or_gemini_stored_takes_the_connected_provider(): void {
        foreach ( [ 'openai', 'gemini' ] as $stored ) {
            foreach ( [ 'free', 'pro_managed' ] as $tier ) {
                $store = [];
                $this->assertInstanceOf(
                    WordPressAiProvider::class,
                    $this->make_text_factory( [], $tier, $stored, $store )->make_default(),
                    "{$stored} on {$tier}"
                );
            }
        }
    }

    /** TX4: an own key for the requested provider wins. */
    public function test_text_with_an_own_key_stays_native(): void {
        $store = [];
        $this->assertInstanceOf( ClaudeProvider::class, $this->make_text_factory( [ 'claude' ], 'pro_byok', 'claude', $store )->make_default() );
    }

    /** TX5: an own key for a different provider still keeps prompts off the AI Client. */
    public function test_text_with_an_own_key_for_another_provider_stays_native(): void {
        $store   = [];
        $factory = $this->make_text_factory( [ 'openai' ], 'pro_byok', 'claude', $store );

        $this->assertNotInstanceOf( WordPressAiProvider::class, $factory->make_default() );
        $this->assertSame( 0, $factory->probes );
    }

    /** TX6: Ollama stays native, and an unknown slug still fails closed in make(). */
    public function test_text_for_ollama_and_unknown_slugs_never_reaches_the_ai_client(): void {
        $store = [];
        $this->assertInstanceOf( OllamaProvider::class, $this->make_text_factory( [], 'pro_byok', 'ollama', $store )->make_default() );

        $this->expectException( \InvalidArgumentException::class );
        $this->make_text_factory( [], 'pro_byok', 'banana', $store )->make_default();
    }

    /** TX7: when the AI Client cannot write text, the site keeps today's behaviour. */
    public function test_text_stays_native_when_the_ai_client_cannot_write_text(): void {
        $store = [];
        $this->assertNotInstanceOf( WordPressAiProvider::class, $this->make_text_factory( [], 'pro_byok', 'claude', $store, false, true )->make_default() );
    }

    /** TX8: the answer is kept for five minutes, without autoload, and a 6.9 site never asks or writes. */
    public function test_the_text_answer_is_kept_and_a_site_without_the_ai_client_never_asks(): void {
        $store   = [];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store );
        $factory->make_default();
        $factory->make_default();

        $this->assertSame( 1, $factory->probes );
        $this->assertTrue( $store['plume_wp_ai_text_available']['value']['ok'] );
        $this->assertFalse( $store['plume_wp_ai_text_available']['autoload'] );

        $store   = [ 'plume_wp_ai_text_available' => [ 'value' => [ 'at' => time() - 301, 'ok' => true ] ] ];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, false );
        $factory->make_default();
        $this->assertSame( 1, $factory->probes, 'an answer older than five minutes is asked again' );
        $this->assertFalse( $store['plume_wp_ai_text_available']['value']['ok'] );

        $store   = [ 'plume_wp_ai_text_available' => [ 'value' => [ 'at' => time() + 3600, 'ok' => true ] ] ];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, false );
        $factory->make_default();
        $this->assertSame( 1, $factory->probes, 'an answer from the future is not believed' );

        $store   = [];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, true, true, 'auto', false );
        $factory->make_default();
        $this->assertSame( 0, $factory->probes );
        $this->assertSame( [], $store );
    }

    /** TX9: the chat route cannot reach the AI Client, whatever it is asked for. */
    public function test_make_still_refuses_the_ai_client_slug_for_text(): void {
        $store = [];
        $this->expectException( \InvalidArgumentException::class );
        $this->make_text_factory( [], 'pro_byok', 'claude', $store )->make( ProviderFactory::AI_CLIENT_SLUG );
    }

	/**
	 * A kept text availability answer, as `text_available_cached()` writes it.
	 *
	 * @param int  $age Seconds ago it was kept.
	 * @param bool $ok  What it said.
	 * @return array<string, array{value: array{at: int, ok: bool}}>
	 */
	private function kept_text_answer( int $age, bool $ok = true ): array {
		return [ 'plume_wp_ai_text_available' => [ 'value' => [ 'at' => time() - $age, 'ok' => $ok ] ] ];
	}

	/** TR1: a recent yes means the screen says connected, and reading it asks nobody and writes nothing. */
	public function test_text_route_is_connected_on_a_recent_kept_yes_without_asking_core(): void {
		foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
			$store   = $this->kept_text_answer( 3600 );
			$before  = $store;
			$factory = $this->make_text_factory( [], $tier, 'claude', $store, false );

			$this->assertSame( 'connected', $factory->text_route( 'claude', $tier ), $tier );
			$this->assertSame( 0, $factory->probes, "{$tier}: no probe" );
			$this->assertSame( $before, $store, "{$tier}: nothing written" );
		}
	}

	/** TR2: no answer, a no, a stale yes and an old core all read as the status quo, never as free text. */
	public function test_text_route_is_managed_unless_a_recent_yes_is_kept(): void {
		$cases = [
			'nothing kept'          => [ [], true ],
			'a kept no'             => [ $this->kept_text_answer( 60, false ), true ],
			'a yes over a day old'  => [ $this->kept_text_answer( 2 * DAY_IN_SECONDS ), true ],
			'a yes from the future' => [ $this->kept_text_answer( -3600 ), true ],
			'core without a client' => [ $this->kept_text_answer( 60 ), false ],
		];
		foreach ( $cases as $name => [ $store, $present ] ) {
			$factory = $this->make_text_factory( [], 'free', 'claude', $store, true, false, 'auto', $present );

			$this->assertSame( 'managed', $factory->text_route( 'claude', 'free' ), $name );
			$this->assertSame( 0, $factory->probes, "{$name}: no probe" );
		}
	}

	/** TR3: the kill switch, a key of any kind and Ollama keep the answer they had before. */
	public function test_text_route_follows_the_same_rules_as_the_request(): void {
		$store   = $this->kept_text_answer( 60 );
		$factory = $this->make_text_factory( [], 'free', 'claude', $store, true, false, 'native' );
		$this->assertSame( 'managed', $factory->text_route( 'claude', 'free' ), 'kill switch' );

		// A key for another provider still spends credits for this one, so it is managed and not own.
		$store   = $this->kept_text_answer( 60 );
		$factory = $this->make_text_factory( [ 'openai' ], 'free', 'claude', $store );
		$this->assertSame( 'managed', $factory->text_route( 'claude', 'free' ), 'key for another provider' );

		$store   = $this->kept_text_answer( 60 );
		$factory = $this->make_text_factory( [ 'claude' ], 'free', 'claude', $store );
		$this->assertSame( 'own', $factory->text_route( 'claude', 'free' ), 'own key for this provider' );

		$store   = $this->kept_text_answer( 60 );
		$factory = $this->make_text_factory( [], 'free', 'ollama', $store );
		$this->assertSame( 'own', $factory->text_route( 'ollama', 'free' ), 'Ollama' );

		$store   = [];
		$factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store );
		$this->assertSame( 'own', $factory->text_route( 'claude', 'pro_byok' ), 'keyless pro_byok with nothing connected' );
	}
}
