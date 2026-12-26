<?php
/**
 * Stand-ins for the AI Client SDK classes Plume builds.
 *
 * @package Plume\Tests\Helpers
 */

declare( strict_types=1 );

namespace Plume\Tests\Helpers;

/**
 * Keeps the array a message was built from, as the real `Message::fromArray()` does.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 */
final class SdkMessageDouble {

	public function __construct( private array $shape ) {}

	public static function fromArray( array $shape ): self {
		return new self( $shape );
	}

	public function toArray(): array {
		return $this->shape;
	}
}

/** Same constructor as the real `FunctionDeclaration`. */
final class SdkDeclarationDouble {

	public function __construct( public string $name, public string $description, public ?array $parameters = null ) {}
}

/** Same `setCustomOption()` as the real `ModelConfig`. */
final class SdkModelConfigDouble {

	public array $options = [];

	public function setCustomOption( string $key, $value ): void {
		$this->options[ $key ] = $value;
	}
}

/** Aliases the doubles under the SDK's names; the SDK ships with WordPress, not with Plume. */
final class SdkDoubles {

	public static function install( bool $model_config = true ): void {
		$doubles = [
			'WordPress\\AiClient\\Messages\\DTO\\Message'          => SdkMessageDouble::class,
			'WordPress\\AiClient\\Tools\\DTO\\FunctionDeclaration' => SdkDeclarationDouble::class,
		];
		if ( $model_config ) {
			$doubles['WordPress\\AiClient\\Providers\\Models\\DTO\\ModelConfig'] = SdkModelConfigDouble::class;
		}

		foreach ( $doubles as $name => $double ) {
			if ( ! class_exists( $name, false ) ) {
				class_alias( $double, $name );
			}
		}
	}
}
