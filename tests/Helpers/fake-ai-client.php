<?php
/**
 * A stand-in for the parts of the WordPress AI Client SDK that ask one provider about
 * pictures. Require it only from a test that runs in its own process, because the classes
 * would otherwise stay defined for every later test. The integration tests ask the real SDK.
 *
 * Set `$GLOBALS['plume_fake_shapes']` to the shapes the one picture model takes.
 *
 * @package Plume\Tests
 */

namespace WordPress\AiClient {

	class AiClient {
		public static function defaultRegistry(): object {
			return new class() {
				public function hasProvider( string $id ): bool {
					return 'openrouter' === $id;
				}
				public function findProviderModelsMetadataForSupport( string $id, object $requirements ): array {
					return [
						new class() {
							public function getSupportedOptions(): array {
								return [
									new class() {
										public function getName(): object {
											return new class() {
												public function isOutputMediaAspectRatio(): bool {
													return true;
												}
											};
										}
										public function isSupportedValue( $value ): bool {
											return in_array( $value, $GLOBALS['plume_fake_shapes'] ?? [], true );
										}
									},
								];
							}
						},
					];
				}
			};
		}
	}
}

namespace WordPress\AiClient\Providers\Models\DTO {

	class ModelRequirements {
		public function __construct( array $capabilities, array $options ) {}
	}
}

namespace WordPress\AiClient\Providers\Models\Enums {

	class CapabilityEnum {
		public static function imageGeneration(): self {
			return new self();
		}
	}
}
