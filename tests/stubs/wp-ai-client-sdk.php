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
 * that WordPress 7.0 ships. The signature of `isConfigured()` was checked by reflection against the SDK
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
