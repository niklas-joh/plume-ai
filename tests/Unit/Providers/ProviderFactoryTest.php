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
     * The same factory, with every connection in WordPress reported ready and the question
     * about pictures answered by the test. Everything above those two seams runs as in
     * production, including the transient the answer is kept in.
     *
     * @param string[]                                      $keys     Providers the site has its own key for.
     * @param string|bool                                   $image    Stored plume_image_provider.
     * @param bool                                          $pictures What a connected AI says about pictures.
     * @param string                                        $tier     Site tier.
     * @param array<string, array{value: mixed, ttl: int}> &$store    Transients written during the test.
     * @return ProviderFactory&object{probes: int}
     */
    private function make_connected_factory( array $keys, $image, bool $pictures = true, string $tier = 'free', array &$store = [] ): ProviderFactory {
        // Reuse make_factory() for its option stubbing, then build the subclass over the same double.
        $this->make_factory( $keys, $tier, [ 'claude' ], 'claude', $image );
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

        return new class( $this->make_settings_double( $keys ), $pictures ) extends ProviderFactory {
            public int $probes = 0;
            public function __construct( ProviderSettings $settings, private bool $pictures ) {
                parent::__construct( $settings );
            }
            protected function image_connector_ready( string $connector_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
                return true;
            }
            protected function probe_connector_image( string $connector_id ): bool { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.Found -- Mirrors the signature it overrides.
                ++$this->probes;
                return $this->pictures;
            }
            public function ask( string $capability ): bool {
                return $this->ai_client_available( $capability );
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

    public function test_a_site_that_never_chose_keeps_its_own_gemini_key(): void {
        $factory = $this->make_factory( [ 'gemini' ], 'free', [ 'claude' ], 'claude', false );
        $this->assertSame( 'gemini', $factory->image_choice() );
        $this->assertInstanceOf( GeminiProvider::class, $factory->make_image_provider() );
    }

    /**
     * A connection in WordPress is never used without a choice.
     *
     * @dataProvider falsy_stored_values
     * @param mixed $stored Stored plume_image_provider value.
     */
    public function test_nothing_is_chosen_without_a_choice_or_a_gemini_key( $stored ): void {
        Functions\when( '__' )->returnArg();
        $factory = $this->make_connected_factory( [ 'openai' ], $stored );

        $this->assertSame( '', $factory->image_choice() );
        $this->assertSame( '', $factory->resolve_image_slug() );
        $this->assertFalse( $factory->image_ready() );

        try {
            $factory->make_image_provider();
            $this->fail( 'Expected a ProviderException.' );
        } catch ( ProviderException $e ) {
            $this->assertSame( 'image_ai_not_chosen', $e->get_error_code() );
            $this->assertSame( 422, $e->get_http_status() );
        }
        $this->assertSame( 0, $factory->probes );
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

    /** @return array<string, array{0: string}> */
    public static function former_automatic_values(): array {
        return [
            'auto'  => [ 'auto' ],
            'wp_ai' => [ ProviderFactory::AI_CLIENT_SLUG ],
        ];
    }

    /**
     * What used to mean "whatever is connected" now means Google Gemini, and no other AI.
     *
     * @dataProvider former_automatic_values
     * @param string $stored Stored value.
     */
    public function test_a_former_automatic_choice_now_means_gemini( string $stored ): void {
        $own = $this->make_connected_factory( [ 'gemini' ], $stored );
        $this->assertSame( 'gemini', $own->resolve_image_slug() );

        $connected = $this->make_connected_factory( [], $stored );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $connected->resolve_image_slug() );
        $this->assertSame( 'google', $connected->image_connector() );
    }

    public function test_an_own_key_is_used_before_the_same_companys_connection(): void {
        $factory = $this->make_connected_factory( [ 'openai' ], 'openai' );
        $this->assertSame( 'openai', $factory->resolve_image_slug() );
        $this->assertInstanceOf( OpenAIProvider::class, $factory->make_image_provider() );
    }

    /** Neither tier nor the managed route changes it: images never go through the Plume service. */
    public function test_without_an_own_key_the_chosen_company_is_reached_through_wordpress(): void {
        foreach ( [ 'free', 'pro_byok', 'pro_managed' ] as $tier ) {
            $factory = $this->make_connected_factory( [], 'openai', true, $tier );
            $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug(), $tier );
            $this->assertSame( 'openai', $factory->image_connector(), $tier );
            $this->assertInstanceOf( WordPressAiProvider::class, $factory->make_image_provider() );
        }
    }

    public function test_another_connected_ai_is_used_only_when_chosen_by_name(): void {
        $factory = $this->make_connected_factory( [ 'gemini' ], 'wp:openrouter' );
        $this->assertSame( ProviderFactory::AI_CLIENT_SLUG, $factory->resolve_image_slug() );
        $this->assertSame( 'openrouter', $factory->image_connector() );
        $this->assertInstanceOf( WordPressAiProvider::class, $factory->make_image_provider() );
    }

    public function test_a_chosen_ai_that_cannot_make_pictures_is_refused_without_a_fallback(): void {
        Functions\when( '__' )->returnArg();
        Functions\when( 'sanitize_text_field' )->returnArg();
        $factory = $this->make_connected_factory( [ 'gemini' ], 'wp:openrouter', false );

        try {
            $factory->make_image_provider();
            $this->fail( 'Expected a ProviderException.' );
        } catch ( ProviderException $e ) {
            $this->assertSame( 'ai_client_unavailable', $e->get_error_code() );
            $this->assertSame( 422, $e->get_http_status() );
            $this->assertFalse( $e->is_retryable() );
        }
    }

    /**
     * A stored value Plume does not know still fails in make() and reaches no AI (issue #1274).
     */
    public function test_resolve_image_slug_passes_an_unknown_value_through(): void {
        $factory = $this->make_connected_factory( [], 'banana' );
        $this->assertSame( 'banana', $factory->resolve_image_slug() );

        $this->expectException( \InvalidArgumentException::class );
        $factory->make_image_provider();
    }

    /** @return array<string, array{0: string, 1: bool}> */
    public static function image_choices(): array {
        return [
            'openai'                  => [ 'openai', true ],
            'gemini'                  => [ 'gemini', true ],
            'former automatic'        => [ 'auto', true ],
            'nothing'                 => [ '', false ],
            'junk'                    => [ 'banana', false ],
            'google by connector'     => [ 'wp:google', false ],
            'openai by connector'     => [ 'wp:openai', false ],
            'anthropic by connector'  => [ 'wp:anthropic', false ],
            'an AI that is not there' => [ 'wp:not-installed', false ],
        ];
    }

    /** @dataProvider image_choices */
    public function test_only_a_usable_image_ai_can_be_saved( string $value, bool $allowed ): void {
        $this->assertSame( $allowed, ProviderFactory::is_image_choice( $value ) );
    }

    /** Reading a picture for alt text never goes through this route: a failure there is silent. */
    public function test_alt_text_is_always_read_by_a_native_provider(): void {
        foreach ( [ false, 'claude', 'openai', 'gemini', 'ollama', 'auto', 'wp_ai', 'wp:openrouter' ] as $stored ) {
            $factory = $this->make_connected_factory( [], $stored );
            $this->assertContains( $factory->resolve_vision_slug(), ProviderFactory::NATIVE_PROVIDERS, (string) $stored );
        }
    }

    /** Asking may send a model-list request to the provider, so a screen must not pay for it twice. */
    public function test_the_answer_about_pictures_is_kept_for_five_minutes_for_each_ai(): void {
        $store   = [];
        $factory = $this->make_connected_factory( [], 'wp:openrouter', true, 'free', $store );

        $this->assertTrue( $factory->connector_can_picture( 'openrouter' ) );
        $this->assertTrue( $factory->connector_can_picture( 'openrouter' ) );
        $this->assertTrue( $factory->connector_can_picture( 'google' ) );

        $this->assertSame( 2, $factory->probes );
        $this->assertSame(
            [
                'openrouter' => true,
                'google'     => true,
            ],
            $store['plume_wp_ai_image_available']['value']
        );
        $this->assertSame( 300, $store['plume_wp_ai_image_available']['ttl'] );
    }

    public function test_a_no_about_pictures_is_kept_as_well(): void {
        $factory = $this->make_connected_factory( [], 'wp:openrouter', false );

        $this->assertFalse( $factory->connector_can_picture( 'openrouter' ) );
        $this->assertFalse( $factory->connector_can_picture( 'openrouter' ) );

        $this->assertSame( 1, $factory->probes );
    }

    public function test_a_stored_answer_of_the_wrong_shape_is_asked_again(): void {
        $store   = [ 'plume_wp_ai_image_available' => [ 'value' => '1', 'ttl' => 300 ] ];
        $factory = $this->make_connected_factory( [], 'wp:openrouter', true, 'free', $store );

        $this->assertTrue( $factory->connector_can_picture( 'openrouter' ) );
        $this->assertSame( 1, $factory->probes );
    }

    public function test_only_text_is_asked_of_the_claude_availability_check(): void {
        $factory = $this->make_connected_factory( [], 'gemini' );

        $this->assertFalse( $factory->ask( 'image' ) );
        $this->assertFalse( $factory->ask( 'video' ) );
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
     * @param string[]             $keys       Providers the site has its own key for.
     * @param string               $tier       Site tier.
     * @param string               $default    Stored plume_default_provider.
     * @param array<string, mixed> &$store     Options written during the test.
     * @param string               $connection Stored plume_connection: the route an administrator chose.
     * @param bool                 $text       What core says about text.
     * @param bool                 $present    Whether core has an AI Client at all.
     * @return ProviderFactory&object{probes: int}
     */
    private function make_text_factory( array $keys, string $tier, string $default, array &$store, string $connection = '', bool $text = true, bool $present = true ): ProviderFactory {
        Functions\when( '__' )->returnArg();
        $stored = WorkerAnswers::remembered( 'pro_managed' === $tier ? $tier : 'free', [], [ 'enabled_providers' => [ 'claude', 'openai', 'gemini' ], 'models' => [] ] );
        Functions\when( 'get_option' )->alias(
            static function ( string $k, $d = null ) use ( $tier, $default, $connection, &$store, $stored ) {
                return match ( $k ) {
                    'plume_worker_config'    => $stored,
                    'plume_default_provider' => $default,
                    'plume_site_tier'        => $tier,
                    'plume_connection'       => $connection,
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
        Functions\when( 'delete_option' )->alias(
            static function ( string $k ) use ( &$store ): bool {
                unset( $store[ $k ] );
                return true;
            }
        );
        Functions\when( 'get_transient' )->justReturn( false );

        return new class( $this->make_settings_double( $keys ), $text, $present ) extends ProviderFactory {
            public int $probes = 0;
            public function __construct( ProviderSettings $settings, private bool $text, private bool $present ) {
                parent::__construct( $settings );
            }
            public function ai_client_present(): bool {
                return $this->present;
            }
            protected function probe_ai_client_text( string $provider = '' ): bool {
                ++$this->probes;
                return $this->text;
            }
        };
    }

    /**
     * Whether make_default() refuses because Claude is not available through WordPress.
     */
    private function assert_connection_unavailable( ProviderFactory $factory, string $message = '' ): void {
        try {
            $factory->make_default();
            $this->fail( 'Expected the connected route to refuse. ' . $message );
        } catch ( ProviderException $e ) {
            $this->assertSame( 'ai_client_unavailable', $e->get_error_code(), $message );
        }
    }

    /** TX1: a connected provider is not used until an administrator chooses it, on every tier. */
    public function test_text_never_goes_to_a_provider_nobody_chose(): void {
        foreach ( [ '', 'managed' ] as $connection ) {
            foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
                foreach ( [ 'claude', 'openai', 'gemini' ] as $default ) {
                    $store   = [];
                    $factory = $this->make_text_factory( [], $tier, $default, $store, $connection );
                    $case    = "{$default} on {$tier}, route '{$connection}'";

                    $this->assertNotInstanceOf( WordPressAiProvider::class, $factory->make_default(), $case );
                    $this->assertSame( 0, $factory->probes, $case );
                }
            }
        }
    }

    /** TX2: the connected route writes through Claude in WordPress and nothing else stands in for it. */
    public function test_text_on_the_connected_route_is_written_through_wordpress(): void {
        foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
            $store = [];
            $this->assertInstanceOf(
                WordPressAiProvider::class,
                $this->make_text_factory( [], $tier, 'claude', $store, 'connected' )->make_default(),
                $tier
            );

            $store = [];
            $this->assert_connection_unavailable( $this->make_text_factory( [], $tier, 'claude', $store, 'connected', false ), $tier );
        }
    }

    /** TX4: an own key for the requested provider wins. */
    public function test_text_with_an_own_key_stays_native(): void {
        $store = [];
        $this->assertInstanceOf( ClaudeProvider::class, $this->make_text_factory( [ 'claude' ], 'pro_byok', 'claude', $store, 'connected' )->make_default() );
    }

    /** TX5: an own key for a different provider still keeps prompts off the AI Client. */
    public function test_text_with_an_own_key_for_another_provider_stays_native(): void {
        $store   = [];
        $factory = $this->make_text_factory( [ 'openai' ], 'pro_byok', 'openai', $store, 'managed' );

        $this->assertNotInstanceOf( WordPressAiProvider::class, $factory->make_default() );
        $this->assertSame( 0, $factory->probes );
    }

    /** TX6: Ollama stays native, and an unknown slug still fails closed in make(). */
    public function test_text_for_ollama_and_unknown_slugs_never_reaches_the_ai_client(): void {
        $store = [];
        $this->assertInstanceOf( OllamaProvider::class, $this->make_text_factory( [], 'pro_byok', 'ollama', $store, 'connected' )->make_default() );

        $this->expectException( \InvalidArgumentException::class );
        $this->make_text_factory( [], 'pro_byok', 'banana', $store, 'connected' )->make_default();
    }

    /** TX8: the answer is kept for five minutes, without autoload, and a 6.9 site never asks or writes. */
    public function test_the_text_answer_is_kept_and_a_site_without_the_ai_client_never_asks(): void {
        $store   = [];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, 'connected' );
        $factory->make_default();
        $factory->make_default();

        $this->assertSame( 1, $factory->probes );
        $this->assertTrue( $store['plume_wp_ai_text_available']['value']['ok'] );
        $this->assertFalse( $store['plume_wp_ai_text_available']['autoload'] );

        $store   = [ 'plume_wp_ai_text_available' => [ 'value' => [ 'at' => time() - 301, 'ok' => true ] ] ];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, 'connected', false );
        $this->assert_connection_unavailable( $factory );
        $this->assertSame( 1, $factory->probes, 'an answer older than five minutes is asked again' );
        $this->assertFalse( $store['plume_wp_ai_text_available']['value']['ok'] );

        $store   = [ 'plume_wp_ai_text_available' => [ 'value' => [ 'at' => time() + 3600, 'ok' => true ] ] ];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, 'connected', false );
        $this->assert_connection_unavailable( $factory );
        $this->assertSame( 1, $factory->probes, 'an answer from the future is not believed' );

        $store   = [];
        $factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store, 'connected', true, false );
        $this->assert_connection_unavailable( $factory );
        $this->assertSame( 0, $factory->probes );
        $this->assertSame( [], $store );
    }

    /** TX9: the chat route cannot reach the AI Client, whatever it is asked for. */
    public function test_make_still_refuses_the_ai_client_slug_for_text(): void {
        $store = [];
        $this->expectException( \InvalidArgumentException::class );
        $this->make_text_factory( [], 'pro_byok', 'claude', $store )->make( ProviderFactory::AI_CLIENT_SLUG );
    }

	/** TR1: the screen says connected only on the chosen route, and reading it asks nobody and writes nothing. */
	public function test_text_route_is_connected_only_on_the_connected_route(): void {
		foreach ( [ 'free', 'pro_managed', 'pro_byok' ] as $tier ) {
			$store   = [];
			$factory = $this->make_text_factory( [], $tier, 'claude', $store, 'connected' );

			$this->assertSame( 'connected', $factory->text_route( 'claude', $tier ), $tier );
			$this->assertSame( 0, $factory->probes, "{$tier}: no probe" );
			$this->assertSame( [], $store, "{$tier}: nothing written" );
		}

		foreach ( [ '', 'managed' ] as $connection ) {
			$store   = [ 'plume_wp_ai_text_available' => [ 'value' => [ 'at' => time() - 60, 'ok' => true ] ] ];
			$factory = $this->make_text_factory( [], 'free', 'claude', $store, $connection );

			$this->assertSame( 'managed', $factory->text_route( 'claude', 'free' ), "route '{$connection}'" );
		}
	}

	/** TR2: a key of any kind and Ollama keep the answer they had before. */
	public function test_text_route_follows_the_same_rules_as_the_request(): void {
		// A key for another provider still spends credits for this one, so it is managed and not own.
		$store   = [];
		$factory = $this->make_text_factory( [ 'openai' ], 'free', 'claude', $store, 'managed' );
		$this->assertSame( 'managed', $factory->text_route( 'claude', 'free' ), 'key for another provider' );

		$factory = $this->make_text_factory( [ 'claude' ], 'free', 'claude', $store, 'connected' );
		$this->assertSame( 'own', $factory->text_route( 'claude', 'free' ), 'own key for this provider' );

		$factory = $this->make_text_factory( [], 'free', 'ollama', $store, 'connected' );
		$this->assertSame( 'own', $factory->text_route( 'ollama', 'free' ), 'Ollama' );

		$factory = $this->make_text_factory( [], 'pro_byok', 'claude', $store );
		$this->assertSame( 'own', $factory->text_route( 'claude', 'pro_byok' ), 'keyless pro_byok that chose nothing' );
	}
}
