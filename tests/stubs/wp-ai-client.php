<?php
/**
 * Signature-only stubs for the WordPress AI Client, for static analysis only.
 *
 * Listed under `scanFiles` in phpstan.neon and never under `bootstrapFiles`:
 * `scanFiles` only parses a file for the symbols it declares, whereas
 * `bootstrapFiles` are executed, and executing this file would make
 * `function_exists( 'wp_ai_client_prompt' )` true inside PHPStan's own run.
 *
 * Only the symbols Plume will call are declared, and these signatures are the same
 * on WordPress 7.0 as on 7.1. Both releases were compared method by method on
 * 4 December 2026, which the plugin's minimum of 7.0 for this path depends on; the
 * comparison is written up on the pull request that added the first consumer.
 *
 * Every other builder method is still proxied through `__call()` on the real class,
 * so declaring signatures for them here would encode contracts no consumer, and
 * therefore no CI check, can verify. They are added where a consumer exists.
 *
 * There is deliberately no ABSPATH guard. The file is never loaded: `tests/` is kept
 * out of the built plugin by `.distignore` and by the rsync allowlist in
 * `bin/build-wporg.sh`, and `phpunit.xml`'s only suite is `tests/Unit`. If the file
 * were ever mis-listed under `bootstrapFiles`, an `exit` here would fire before any
 * symbol was declared and PHPStan would fail obscurely instead of reporting the
 * mistake.
 *
 * @package Plume
 */

/** Whether this site supports AI through the WordPress AI Client. */
function wp_supports_ai(): bool {}

/**
 * Begin building an AI Client prompt.
 *
 * @param mixed $prompt Optional initial prompt text or message.
 */
function wp_ai_client_prompt( $prompt = null ): WP_AI_Client_Prompt_Builder {}

/**
 * The AI connectors registered on this site.
 *
 * @return array<mixed>
 */
function wp_get_connectors(): array {}

/** Fluent builder for an AI Client prompt. */
class WP_AI_Client_Prompt_Builder {

	/**
	 * Restrict the prompt to the given abilities.
	 *
	 * @param mixed ...$abilities Ability names or ability instances.
	 */
	public function using_abilities( ...$abilities ): self {}

	/**
	 * Whether this prompt can be served as an image generation request.
	 *
	 * Returns false, rather than raising, when a filter prevents the prompt.
	 */
	public function is_supported_for_image_generation(): bool {}

	/**
	 * Prefer one or more models, by id.
	 *
	 * Not `using_model()`: the SDK's `usingModel()` takes a model object, and a string
	 * is a TypeError. The preference list takes ids and may substitute silently, so the
	 * model that ran is read off the result.
	 *
	 * @param mixed ...$preferred_models Model ids, model objects or [provider, model] pairs.
	 */
	public function using_model_preference( ...$preferred_models ): self {}

	/**
	 * Restrict model selection to one provider. SDK: `PromptBuilder::usingProvider( string ): self`.
	 *
	 * @param string $provider_id_or_class_name Provider id or class name.
	 */
	public function using_provider( string $provider_id_or_class_name ): self {}

	/**
	 * Ask for a picture shape, such as `16:9`.
	 *
	 * @param string $aspect_ratio The shape.
	 */
	public function as_output_media_aspect_ratio( string $aspect_ratio ): self {}

	/**
	 * Declare the tools the model may call. SDK: `PromptBuilder::usingFunctionDeclarations( FunctionDeclaration ...$declarations ): self`.
	 *
	 * @param \WordPress\AiClient\Tools\DTO\FunctionDeclaration ...$function_declarations Declarations.
	 */
	public function using_function_declarations( \WordPress\AiClient\Tools\DTO\FunctionDeclaration ...$function_declarations ): self {}

	/**
	 * Merge settings into the prompt; what the builder was told itself wins. SDK: `PromptBuilder::usingModelConfig( ModelConfig ): self`.
	 *
	 * @param \WordPress\AiClient\Providers\Models\DTO\ModelConfig $config Settings.
	 */
	public function using_model_config( \WordPress\AiClient\Providers\Models\DTO\ModelConfig $config ): self {}

	/**
	 * Run the prompt as an image generation request.
	 *
	 * Typed `mixed`, as the real class is: this is reached through the wrapper's
	 * `__call()`, which declares no return type. A narrower type would contradict the
	 * guards in `Client` and name a class absent on WordPress 6.9.
	 *
	 * @return mixed
	 */
	public function generate_image_result() {}

	/**
	 * Whether this prompt can be served as a text generation request.
	 *
	 * Listed in core's `$support_check_methods` and documented there as `@method bool`
	 * (WordPress 7.0, `class-wp-ai-client-prompt-builder.php`).
	 */
	public function is_supported_for_text_generation(): bool {}

	/**
	 * Set the system instruction. SDK: `PromptBuilder::usingSystemInstruction( string ): self`.
	 *
	 * @param string $system_instruction The system instruction.
	 */
	public function using_system_instruction( string $system_instruction ): self {}

	/**
	 * Set the temperature. SDK: `PromptBuilder::usingTemperature( float ): self`.
	 *
	 * @param float $temperature Sampling temperature.
	 */
	public function using_temperature( float $temperature ): self {}

	/**
	 * Set the most tokens to write. SDK: `PromptBuilder::usingMaxTokens( int ): self`.
	 *
	 * @param int $max_tokens Token limit.
	 */
	public function using_max_tokens( int $max_tokens ): self {}

	/**
	 * Run the prompt as a text generation request.
	 *
	 * Typed `mixed` for the same reason as `generate_image_result()`: it is reached through
	 * `__call()`, which is where the `WP_Error` for a failure comes from.
	 *
	 * @return mixed
	 */
	public function generate_text_result() {}

	/**
	 * Proxy any other builder method through to the underlying SDK builder.
	 *
	 * Declared with no return type, matching core.
	 *
	 * @param string       $name      Method name, in snake_case.
	 * @param array<mixed> $arguments Method arguments.
	 */
	public function __call( string $name, array $arguments ) {}
}
