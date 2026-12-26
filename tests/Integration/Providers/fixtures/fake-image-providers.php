<?php
/**
 * Stand-in AI providers, registered with the real WordPress AI Client registry.
 *
 * The registry cannot forget a provider, so each one only counts as set up while
 * `FakeProvider::$on` is true.
 *
 * @package Plume\Tests\Integration
 */

declare( strict_types=1 );

namespace Plume\Tests\Integration\Providers\Fixtures;

use WordPress\AiClient\Files\DTO\File;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\Models\ImageGeneration\Contracts\ImageGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

/** A provider with one model. */
abstract class FakeProvider implements ProviderInterface {

	/** @var bool Whether the providers count as set up. */
	public static bool $on = false;

	/** @var list<array{provider: string, ratio: string|null}> Pictures asked for. */
	public static array $asked = [];

	/** The provider id. */
	abstract protected static function id(): string;

	/** Its one model. */
	abstract protected static function model_metadata(): ModelMetadata;

	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( static::id(), static::id(), ProviderTypeEnum::cloud() );
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new class() implements ProviderAvailabilityInterface {
			public function isConfigured(): bool {
				return FakeProvider::$on;
			}
		};
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new class( static::model_metadata() ) implements ModelMetadataDirectoryInterface {
			public function __construct( private ModelMetadata $model ) {}
			public function listModelMetadata(): array {
				return [ $this->model ];
			}
			public function hasModelMetadata( string $model_id ): bool {
				return $this->model->getId() === $model_id;
			}
			public function getModelMetadata( string $model_id ): ModelMetadata {
				return $this->model;
			}
		};
	}

	public static function model( string $model_id, ?ModelConfig $config = null ): ModelInterface {
		return new FakeImageModel( static::metadata(), static::model_metadata(), $config ?? new ModelConfig() );
	}

	/**
	 * A picture model that takes these shapes.
	 *
	 * @param string[] $shapes Shapes.
	 */
	protected static function picture_model( array $shapes ): ModelMetadata {
		return new ModelMetadata(
			static::id() . '-model',
			static::id(),
			[ CapabilityEnum::imageGeneration() ],
			[
				new SupportedOption( OptionEnum::inputModalities(), [ [ ModalityEnum::text() ] ] ),
				new SupportedOption( OptionEnum::outputModalities(), [ [ ModalityEnum::image() ] ] ),
				new SupportedOption( OptionEnum::outputMediaAspectRatio(), $shapes ),
			]
		);
	}
}

/** Writes text only. */
final class WordsProvider extends FakeProvider {
	protected static function id(): string {
		return 'plume-test-words';
	}
	protected static function model_metadata(): ModelMetadata {
		return new ModelMetadata( 'plume-test-words-model', 'Words', [ CapabilityEnum::textGeneration() ], [] );
	}
}

/** Makes square and 16:9 pictures. Registered first, so it is what an unpinned request would get. */
final class FirstPictureProvider extends FakeProvider {
	protected static function id(): string {
		return 'plume-test-first';
	}
	protected static function model_metadata(): ModelMetadata {
		return static::picture_model( [ '1:1', '16:9' ] );
	}
}

/** Makes square and 3:2 pictures. */
final class NarrowPictureProvider extends FakeProvider {
	protected static function id(): string {
		return 'plume-test-narrow';
	}
	protected static function model_metadata(): ModelMetadata {
		return static::picture_model( [ '1:1', '3:2' ] );
	}
}

/** Records what it was asked and answers with a one pixel picture. */
final class FakeImageModel implements ModelInterface, ImageGenerationModelInterface {

	public function __construct( private ProviderMetadata $provider, private ModelMetadata $model, private ModelConfig $config ) {}

	public function metadata(): ModelMetadata {
		return $this->model;
	}

	public function providerMetadata(): ProviderMetadata {
		return $this->provider;
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}

	public function generateImageResult( array $prompt ): GenerativeAiResult {
		FakeProvider::$asked[] = [
			'provider' => $this->provider->getId(),
			'ratio'    => $this->config->getOutputMediaAspectRatio(),
		];

		return new GenerativeAiResult(
			'plume-test',
			[
				new Candidate(
					new ModelMessage(
						[ new MessagePart( new File( 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ) ) ]
					),
					FinishReasonEnum::stop()
				),
			],
			new TokenUsage( 0, 0, 0 ),
			$this->provider,
			$this->model
		);
	}
}
