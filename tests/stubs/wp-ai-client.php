<?php
/**
 * Signature-only stubs for the WordPress AI Client, for static analysis only.
 *
 * Listed under `scanFiles` in phpstan.neon and never under `bootstrapFiles`:
 * `scanFiles` only parses a file for the symbols it declares, whereas
 * `bootstrapFiles` are executed, and executing this file would make
 * `function_exists( 'wp_ai_client_prompt' )` true inside PHPStan's own run.
 *
 * Only the symbols Plume will call are declared. **The 7.0 check this file asked for
 * has now been done**, because `Providers\WordPressAi\Client` is the first real
 * consumer. Both tarballs were read on 4 December 2026: `wp_ai_client_prompt()` is at
 * `wp-includes/ai-client.php:60` in each with the same signature, the wrapper's
 * `$generating_methods` and `$support_check_methods` maps both carry `@since 7.0.0`
 * and both list the methods declared below, and the two wrapper files differ in
 * exactly one line, inside `using_abilities()`, which Plume's image path does not
 * touch. The SDK files Plume reads, `PromptBuilder`, `GenerativeAiResult`, `File` and
 * `ModelMetadata`, are byte-identical between the two releases. So these signatures
 * hold on 7.0 as well as 7.1.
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
	 * Proxy any other builder method through to the underlying SDK builder.
	 *
	 * Declared with no return type, matching core.
	 *
	 * @param string       $name      Method name, in snake_case.
	 * @param array<mixed> $arguments Method arguments.
	 */
	public function __call( string $name, array $arguments ) {}
}
