<?php

declare( strict_types=1 );

namespace Plume\Tests\Unit\Modules\Chat;

use Brain\Monkey;
use Brain\Monkey\Functions;
use Plume\Modules\Chat\ChatRestController;
use Plume\Tools\ToolRegistry;
use Plume\Tools\ToolExecutor;
use Plume\Tests\Helpers\WpdbStubFactory;
use Plume\Telemetry\Telemetry;
use Plume\Tests\Helpers\WorkerAnswers;
use PHPUnit\Framework\TestCase;

/**
 * Set up and controller doubles shared by the chat controller tests.
 */
abstract class ChatControllerTestCase extends TestCase {

    protected ToolRegistry $tool_registry;
    protected ToolExecutor $tool_executor;

    /**
     * What the site lets chat read, for code that asks the filter rather than the registry mock.
     *
     * @var string[]
     */
    protected array $allowed_post_types = [ 'post', 'page' ];

    protected function setUp(): void {
        parent::setUp();
        Monkey\setUp();
        // The post's state has its own integration tests.
        \Patchwork\redefine( 'Plume\\Content\\PostState::of', fn() => [] );
        $this->allowed_post_types = [ 'post', 'page' ];
        \Plume\Tiers\WorkerConfig::reset_memo();
        WorkerAnswers::unreachable();
        // Reply rows get a display name for their model id (ModelLabels).
        Functions\when( 'sanitize_text_field' )->alias( fn( $v ) => $v );
        // The post types chat may read, and the cleaner for the attached post's title.
        \Brain\Monkey\Filters\expectApplied( 'plume_allowed_post_types' )->zeroOrMoreTimes()->andReturnUsing( fn() => $this->allowed_post_types );
        Functions\when( 'wp_strip_all_tags' )->alias( fn( $v ) => trim( strip_tags( (string) $v ) ) );
        // A successful turn returns credit_status (CreditStatus::for_user()), which reads
        // this month's counter and the cached credit limit. Tests override as needed.
        Functions\when( 'get_user_meta' )->justReturn( '' );
        Functions\when( 'get_transient' )->justReturn( false );
        Functions\when( 'set_transient' )->justReturn( true );
        $this->tool_registry = $this->createMock( ToolRegistry::class );
        $this->tool_executor = $this->createMock( ToolExecutor::class );
        // Ensure a valid $wpdb stub is always present — other test classes (e.g.
        // AbstractProviderTest) replace it with a bare stdClass without restoring it.
        global $wpdb;
        $wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
    }

    protected function tearDown(): void {
        global $wpdb;
        $wpdb = WpdbStubFactory::create(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited
        Telemetry::reset();
        Monkey\tearDown();
        parent::tearDown();
    }

    protected function make_controller(
        \Plume\DB\ConversationStore $store,
        \Plume\Providers\ProviderFactory $factory,
        \Plume\Voice\VoiceInjector $voice
    ): ChatRestController {
        return new class(
            $this->tool_registry,
            $this->tool_executor,
            $store,
            $factory,
            $voice
        ) extends ChatRestController {
            private \Plume\DB\ConversationStore $store_override;
            private \Plume\Providers\ProviderFactory $factory_override;
            private \Plume\Voice\VoiceInjector $voice_override;

            public function __construct(
                ToolRegistry $tr,
                ToolExecutor $te,
                \Plume\DB\ConversationStore $store,
                \Plume\Providers\ProviderFactory $factory,
                \Plume\Voice\VoiceInjector $voice
            ) {
                parent::__construct( $tr, $te );
                $this->store_override   = $store;
                $this->factory_override = $factory;
                $this->voice_override   = $voice;
            }
            protected function make_store(): \Plume\DB\ConversationStore {
                return $this->store_override;
            }
            protected function make_provider_factory(): \Plume\Providers\ProviderFactory {
                return $this->factory_override;
            }
            protected function make_voice_injector(): \Plume\Voice\VoiceInjector {
                return $this->voice_override;
            }
        };
    }

    /**
     * Build a ProviderSettings double that reports own keys for the given providers.
     *
     * @param string[] $keys Providers with an own API key.
     * @return \Plume\Settings\ProviderSettings
     */
    protected function fake_settings( array $keys ): \Plume\Settings\ProviderSettings {
        return new class( $keys ) extends \Plume\Settings\ProviderSettings {
            /** @param string[] $keys */
            public function __construct( private array $keys ) {}
            public function has_key( string $provider ): bool {
                return in_array( $provider, $this->keys, true );
            }
            public function has_any_key(): bool {
                return [] !== $this->keys;
            }
            public function get_api_key( string $provider ): string {
                return $this->has_key( $provider ) ? 'key' : '';
            }
        };
    }

    /**
     * Stub the options of a free-tier site, with what the Worker said remembered.
     *
     * @param string[]                           $enabled Providers the Worker enables.
     * @param array<string, string[]>            $models  Worker allow-lists per provider.
     */
    protected function stub_catalogue( array $enabled, array $models = [] ): void {
        $stored = WorkerAnswers::remembered( 'free', [], [ 'enabled_providers' => $enabled, 'models' => $models ] );
        Functions\when( 'get_option' )->alias(
            fn( $key, $default = '' ) => match ( $key ) {
                'plume_worker_config'    => $stored,
                'plume_site_tier'        => 'free',
                'plume_default_provider' => 'claude',
                default                  => $default,
            }
        );
        Functions\when( '__' )->returnArg();
    }
}
