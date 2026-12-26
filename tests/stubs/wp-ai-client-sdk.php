<?php
/**
 * Signature-only stubs for the WordPress AI Client SDK classes Plume names, for static
 * analysis only.
 *
 * Listed under `scanFiles` in phpstan.neon and never under `bootstrapFiles`, for the reason
 * given in `wp-ai-client.php`. It is a separate file because that one declares global
 * functions and classes, and a namespaced class would force a namespace block around all of it.
 *
 * Only what Plume calls is declared. `Message`, `ModelConfig` and `FunctionDeclaration` signatures are copied from the SDK
 * that WordPress 7.0 ships. The classes used to ask one provider about pictures are copied from the source
 * of the SDK in WordPress 7.2, and `WordPressAiImageSupportTest` calls them for real. The signature of `isConfigured()` was checked by reflection against the SDK
 * that WordPress 7.0 ships (the output is on the pull request that added this file), because
 * a stub written by hand proves nothing about the real one.
 *
 * @package Plume
 */

namespace WordPress\AiClient {

/** The SDK's entry point. */
class AiClient {

	/**
	 * Whether a provider is configured and available for use.
	 *
	 * @param mixed $availabilityOrIdOrClassName A provider id, class name or availability object.
	 */
	public static function isConfigured( $availabilityOrIdOrClassName ): bool {}

	/** The registry the provider plugins register with. */
	public static function defaultRegistry(): \WordPress\AiClient\Providers\ProviderRegistry {}
}
}

namespace WordPress\AiClient\Providers {

/** The providers registered with the SDK. */
class ProviderRegistry {

	/**
	 * Whether a provider is registered. SDK: `ProviderRegistry::hasProvider( string ): bool`.
	 *
	 * @param string $id_or_class_name Provider id or class name.
	 */
	public function hasProvider( string $id_or_class_name ): bool {}

	/**
	 * The models of one configured provider that meet the requirements.
	 *
	 * @param string                                                        $id_or_class_name Provider id or class name.
	 * @param \WordPress\AiClient\Providers\Models\DTO\ModelRequirements $model_requirements What is needed.
	 * @return list<\WordPress\AiClient\Providers\Models\DTO\ModelMetadata>
	 */
	public function findProviderModelsMetadataForSupport( string $id_or_class_name, \WordPress\AiClient\Providers\Models\DTO\ModelRequirements $model_requirements ): array {}
}
}

namespace WordPress\AiClient\Providers\Models\Enums {

/** What a model can do. */
class CapabilityEnum {

	/** Making pictures. */
	public static function imageGeneration(): self {}
}

/** A setting a model takes. */
class OptionEnum {

	/** Whether this is the output shape. */
	public function isOutputMediaAspectRatio(): bool {}
}
}

namespace WordPress\AiClient\Messages\DTO {

/** A message of a conversation. */
class Message {

	/**
	 * Build a message from its array shape.
	 *
	 * @param array<string, mixed> $array `role` and `parts`.
	 */
	final public static function fromArray( array $array ): self {}

	/**
	 * The array shape of the message.
	 *
	 * @return array<string, mixed>
	 */
	public function toArray(): array {}
}
}

namespace WordPress\AiClient\Providers\Models\DTO {

/** Settings for a model. */
class ModelConfig {

	/**
	 * Set one option the provider takes beyond the SDK's own. SDK: `ModelConfig::setCustomOption( string, mixed ): void`.
	 *
	 * @param string $key   Option name.
	 * @param mixed  $value Option value.
	 */
	public function setCustomOption( string $key, $value ): void {}
}

/** What a model must be able to do. */
class ModelRequirements {

	/**
	 * Constructor.
	 *
	 * @param list<\WordPress\AiClient\Providers\Models\Enums\CapabilityEnum> $required_capabilities Capabilities.
	 * @param list<mixed>                                                    $required_options Options.
	 */
	public function __construct( array $required_capabilities, array $required_options ) {}
}

/** One model of a provider. */
class ModelMetadata {

	/**
	 * The settings the model takes.
	 *
	 * @return list<SupportedOption>
	 */
	public function getSupportedOptions(): array {}
}

/** One setting a model takes, and its allowed values. */
class SupportedOption {

	/** Which setting. */
	public function getName(): \WordPress\AiClient\Providers\Models\Enums\OptionEnum {}

	/**
	 * Whether a value is allowed.
	 *
	 * @param mixed $value Value.
	 */
	public function isSupportedValue( $value ): bool {}
}
}

namespace WordPress\AiClient\Tools\DTO {

/** A tool the model may call. */
class FunctionDeclaration {

	/**
	 * Constructor.
	 *
	 * @param string                    $name        Tool name.
	 * @param string                    $description What the tool does.
	 * @param array<string, mixed>|null $parameters  JSON schema.
	 */
	public function __construct( string $name, string $description, ?array $parameters = null ) {}
}
}
