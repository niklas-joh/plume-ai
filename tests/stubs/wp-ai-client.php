<?php
/**
 * Signature-only stubs for the WordPress AI Client, for static analysis only.
 *
 * Listed under `scanFiles` in phpstan.neon and never under `bootstrapFiles`:
 * `scanFiles` only parses a file for the symbols it declares, whereas
 * `bootstrapFiles` are executed, and executing this file would make
 * `function_exists( 'wp_ai_client_prompt' )` true inside PHPStan's own run.
 *
 * Only the symbols Plume will call are declared. The signatures were read from
 * WordPress 7.1's shipped source, which is the version that was available to read;
 * the plugin's AI Client floor is 7.0, and the two are not the same claim, so do
 * not restate this as "verified against 7.0". A 7.0 install bundles an earlier SDK
 * release, so a signature difference between the two is possible and is a thing to
 * check when the first real consumer lands. Every other builder method is proxied
 * through `__call()` on the real class, so declaring explicit signatures for them
 * here would encode contracts that no consumer, and therefore no CI check, can
 * verify yet. They are added where a consumer exists.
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
	 * Proxy any other builder method through to the underlying SDK builder.
	 *
	 * Declared with no return type, matching core.
	 *
	 * @param string       $name      Method name, in snake_case.
	 * @param array<mixed> $arguments Method arguments.
	 */
	public function __call( string $name, array $arguments ) {}
}
