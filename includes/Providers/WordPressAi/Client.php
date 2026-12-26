<?php
/**
 * Plume's one point of contact with the WordPress AI Client.
 *
 * @package Plume
 */

declare( strict_types=1 );

namespace Plume\Providers\WordPressAi;

use Plume\Providers\ProviderException;
use Plume\Providers\ProviderFactory;
use WordPress\AiClient\AiClient;
use WordPress\AiClient\Providers\Models\DTO\ModelRequirements;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Asks core's AI Client whether this site can generate an image, and for the image.
 *
 * **Everything goes through core's wrapper, never the bundled SDK directly.** The
 * wrapper (`wp_ai_client_prompt()` → `WP_AI_Client_Prompt_Builder`) proxies every
 * builder method through `__call()` in snake_case, turns the SDK's exceptions into
 * `WP_Error`, and fires `wp_ai_client_prevent_prompt`, which is a site owner's kill
 * switch. Calling the SDK directly would skip all three, and would make Plume name
 * SDK classes that do not exist on WordPress 6.9, where sites stay on Plume's own
 * providers.
 *
 * The wrapper takes a conversation and its tools as SDK objects only, so `Conversation` builds
 * those. This class names no SDK class, with **one exception**: `provider_configured()`
 * calls the SDK's public `AiClient::isConfigured()`, because the provider registry is
 * reachable no other way. It is guarded by `function_exists( 'wp_ai_client_prompt' )`,
 * `class_exists()` and `method_exists()`, so WordPress 6.9 never touches it, and being a
 * read-only status check it deliberately skips `wp_ai_client_prevent_prompt`, which
 * governs prompts. A result object that comes back from a prompt is read duck-typed, by
 * `ResultMapper`.
 *
 * @since 2.4.0
 */
final class Client {

	/**
	 * Whether this site can generate an image through the AI Client right now.
	 *
	 * Deliberately not `wp_supports_ai()`, which is not an availability check: its
	 * whole body is `defined( 'WP_AI_SUPPORT' ) && ! WP_AI_SUPPORT` plus a filter
	 * defaulting to true, so it says yes on a site with no provider configured at all.
	 *
	 * `is_supported_for_image_generation()` is the configuration-aware one. It ends in
	 * `findModelsMetadataForSupport()`, which skips any provider that is not
	 * configured, so a non-empty answer means both "a model can do this" and "a
	 * Connector is set up for it". It also honours `wp_ai_client_prevent_prompt`,
	 * because the wrapper returns false from every `is_supported*` method when a
	 * filter prevents the prompt.
	 *
	 * `function_exists()` rather than `class_exists()` on an SDK class: on WordPress
	 * 6.9 another plugin can ship the SDK's classes without core's wrapper, and it is
	 * the wrapper this depends on.
	 *
	 * @since 2.4.0
	 * @return bool
	 */
	public static function is_available(): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return false;
		}

		try {
			// Cast because the real method is reached through the wrapper's `__call()`,
			// which is typed to return `mixed`. The stub declares `bool`, matching the
			// `@method` tag core documents it with, so the cast is belt and braces.
			return (bool) wp_ai_client_prompt()->is_supported_for_image_generation();
		} catch ( \Throwable ) {
			// The SDK's own check catches only InvalidArgumentException, so anything
			// else escapes. Core does the same try/catch around the same call in
			// connectors.php. An availability check must answer, never raise.
			return false;
		}
	}

	/**
	 * Which of some shapes one connected AI can be asked to make a picture in.
	 *
	 * Asked of the registry, one provider at a time, because the prompt builder's own support
	 * check ignores `using_provider()` and answers for every provider at once. It may cost a
	 * model-list request to that provider.
	 *
	 * @since NEXT_VERSION
	 * @param string   $connector_id Core's connector id.
	 * @param string[] $wanted       Shapes such as `16:9`, best first.
	 * @return string|null The first shape one of its picture models takes, '' for none of
	 *                     them, or null when it makes no pictures.
	 */
	public static function image_ratio( string $connector_id, array $wanted ): ?string {
		if (
			! function_exists( 'wp_ai_client_prompt' )
			|| ! class_exists( AiClient::class )
			// @phpstan-ignore function.alreadyNarrowedType (Older copies of the SDK may lack it; the stubs declare the newest.)
			|| ! method_exists( AiClient::class, 'defaultRegistry' )
		) {
			return null;
		}

		try {
			$models = AiClient::defaultRegistry()->findProviderModelsMetadataForSupport(
				$connector_id,
				new ModelRequirements( [ CapabilityEnum::imageGeneration() ], [] )
			);

			foreach ( $wanted as $ratio ) {
				foreach ( $models as $model ) {
					foreach ( $model->getSupportedOptions() as $option ) {
						if ( $option->getName()->isOutputMediaAspectRatio() && $option->isSupportedValue( $ratio ) ) {
							return $ratio;
						}
					}
				}
			}

			return [] === $models ? null : '';
		} catch ( \Throwable ) {
			// An availability check must answer, never raise.
			return null;
		}
	}

	/**
	 * Whether this site can write text through the AI Client right now.
	 *
	 * The same question as `is_available()`, asked for text: `is_supported_for_text_generation()`
	 * is in the wrapper's list of support checks (`class-wp-ai-client-prompt-builder.php`), so it
	 * skips any provider that is not configured and honours `wp_ai_client_prevent_prompt`. Text and
	 * image support differ per provider (the Anthropic plugin writes text and makes no images),
	 * so one answer cannot stand in for the other. It may cost a request to the provider, so the
	 * factory keeps the answer, and `generate_text()` asks again before any paid call.
	 *
	 * @since 2.5.0
	 * @since 2.7.0 Can ask about one provider.
	 * @param string $provider Connector id to ask about, or '' for any provider.
	 * @return bool
	 */
	public static function is_text_available( string $provider = '' ): bool {
		if ( ! function_exists( 'wp_ai_client_prompt' ) ) {
			return false;
		}

		try {
			return (bool) self::pinned( wp_ai_client_prompt(), $provider )->is_supported_for_text_generation();
		} catch ( \Throwable ) {
			// An availability check must answer, never raise.
			return false;
		}
	}

	/**
	 * Whether core's registry says a provider is configured, by its connector id.
	 *
	 * This is `defaultRegistry()->isProviderConfigured()`, the same question core's own
	 * Connectors screen asks, and it answers false for an id nothing has registered. No key
	 * passes through here: core authenticates the registry itself on `init`.
	 *
	 * **It can cost a request.** For the three official provider plugins the answer ends in a
	 * model-list request to the provider, kept only in the object cache, so a cold call is a
	 * round trip of a few seconds. It is skipped when no key is set, because building the
	 * request fails first. Callers keep the answer (see `Connectors`) and never ask from a
	 * cron or a front-end request.
	 *
	 * @since 2.5.0
	 * @param string $connector_id Core's connector id, such as 'openai'.
	 * @return bool
	 */
	public static function provider_configured( string $connector_id ): bool {
		if (
			! function_exists( 'wp_ai_client_prompt' )
			|| ! class_exists( AiClient::class )
			// @phpstan-ignore function.alreadyNarrowedType (Older copies of the SDK may lack it; the stubs declare the newest.)
			|| ! method_exists( AiClient::class, 'isConfigured' )
		) {
			return false;
		}

		try {
			return (bool) AiClient::isConfigured( $connector_id );
		} catch ( \Throwable ) {
			// An availability check must answer, never raise.
			return false;
		}
	}

	/**
	 * Whether a provider plugin has registered this id with core's registry.
	 *
	 * A lookup in memory: unlike `provider_configured()` it never asks the provider anything.
	 *
	 * @since 2.7.0
	 * @param string $connector_id Core's connector id.
	 * @return bool
	 */
	public static function provider_registered( string $connector_id ): bool {
		if (
			! function_exists( 'wp_ai_client_prompt' )
			|| ! class_exists( AiClient::class )
			// @phpstan-ignore function.alreadyNarrowedType (Older copies of the SDK may lack it; the stubs declare the newest.)
			|| ! method_exists( AiClient::class, 'defaultRegistry' )
		) {
			return false;
		}

		try {
			return (bool) AiClient::defaultRegistry()->hasProvider( $connector_id );
		} catch ( \Throwable ) {
			return false;
		}
	}

	// Every message thrown below is Plume's own translated sentence, going out as JSON
	// rather than HTML, so there is nothing to escape. A block, because the sniff fires
	// on the `throw`, not on the `new` inside `failure()`.
	// phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Generate an image and hand back the AI Client's own result object.
	 *
	 * Returns the result rather than a `GeneratedImage`, because turning one into the
	 * other is `ResultMapper`'s job and this class should not have two. The caller
	 * passes the result straight to `ResultMapper::first_image()`.
	 *
	 * **The model is a preference, not a pin.** The SDK's `usingModel()` takes a model
	 * *object*, which Plume cannot build without naming SDK classes, so a string passed
	 * to it is a `TypeError` that this method would then report as an unreadable answer
	 * on every call. `using_model_preference()` takes an id, and the SDK may substitute
	 * another model without saying so, which is why the caller reads the model that
	 * actually ran off the result (`ResultMapper::model_id()`) and never trusts the one
	 * it asked for. An empty `$model` leaves the choice to core, which is what the
	 * provider does today.
	 *
	 * @since 2.4.0
	 * @since NEXT_VERSION Takes the connector that must make the picture, and its shape.
	 * @param string $prompt       The image prompt.
	 * @param string $model        Preferred model id, or '' to let core choose.
	 * @param string $connector_id Connector that must make it, or '' for any.
	 * @param string $ratio        Shape to ask for, from image_ratio(), or '' for none.
	 * @return object The AI Client's result.
	 * @throws ProviderException When the prompt is refused, fails, or answers with something unusable.
	 */
	public static function generate_image( string $prompt, string $model = '', string $connector_id = '', string $ratio = '' ): object {
		// Checked here as well as by the factory that routes here: an in-process
		// registry lookup, and it buys a clear 422 rather than whatever a prompt
		// against an unconfigured site happens to produce.
		if ( ! self::is_available() ) {
			throw self::failure(
				__( 'The WordPress AI Client is not available on this site.', 'plume' ),
				'ai_client_unavailable',
				422
			);
		}

		try {
			$builder = self::pinned( wp_ai_client_prompt( $prompt ), $connector_id );

			if ( '' !== $model ) {
				$builder = $builder->using_model_preference( $model );
			}

			if ( '' !== $ratio ) {
				$builder = $builder->as_output_media_aspect_ratio( $ratio );
			}

			$result = $builder->generate_image_result();
		} catch ( \Throwable ) {
			// Core's wrapper catches `Exception` to build its WP_Error, so what reaches
			// here is an `Error`: a broken integration, possibly after the provider
			// answered and charged. Status 0 keeps it out of `is_retryable()`.
			throw self::failure(
				__( 'Plume could not read the answer from the AI image service. Please try again.', 'plume' ),
				'invalid_response',
				0
			);
		}

		if ( is_wp_error( $result ) ) {
			throw self::from_wp_error( $result );
		}

		if ( ! is_object( $result ) ) {
			throw self::failure(
				__( 'The AI did not return an image. Please try again.', 'plume' ),
				'invalid_response',
				0
			);
		}

		return $result;
	}

	/**
	 * Write text and hand back the AI Client's own result object.
	 *
	 * Takes plain values and never a `CompletionRequest`, like `generate_image()`. The caller
	 * passes the result to `ResultMapper::text_response()`. Availability is asked again here, so a
	 * stale cached yes in the factory can never reach a paid call.
	 *
	 * **The timeout is set through core's own filter.** Core reads
	 * `wp_ai_client_default_request_timeout` when the builder is constructed (30 seconds unless
	 * filtered), which is too short for a long post, and setting it on the builder would mean
	 * naming an SDK class. The filter is added just before the builder is made and removed in `finally`
	 * once the call ends, at the latest priority so another plugin's filter cannot shorten it.
	 *
	 * The model is a preference, not a pin (see `generate_image()`). An empty `$model` prefers
	 * `ModelChoice::preferences()`, and an empty `$system` or a non-positive `$timeout` is left
	 * to core. No temperature is set, for the reason given in `generate_conversation()`.
	 *
	 * @since 2.5.0
	 * @since 2.7.0 Takes no temperature, prefers Plume's balanced models and can pin a provider.
	 * @param string $prompt     The user prompt.
	 * @param string $system     System instruction, or ''.
	 * @param int    $max_tokens Most tokens to write.
	 * @param int    $timeout    HTTP timeout in seconds, or 0 for core's default.
	 * @param string $model      Preferred model id, or '' for Plume's preferences.
	 * @param string $provider   Only connector to use, or '' for any. A pin replaces $model with that
	 *                           provider's list in `ModelChoice`, after $model when it is a Claude
	 *                           model Plume knows.
	 * @return object The AI Client's result.
	 * @throws ProviderException When the prompt is refused, fails, or answers with something unusable.
	 */
	public static function generate_text( string $prompt, string $system, int $max_tokens, int $timeout, string $model = '', string $provider = '' ): object {
		return self::run_text(
			static function () use ( $prompt, $system, $max_tokens, $model, $provider ) {
				$builder = self::pinned( wp_ai_client_prompt( $prompt ), $provider );

				if ( '' !== $system ) {
					$builder = $builder->using_system_instruction( $system );
				}

				$builder = $builder->using_model_preference( ...self::model_preference( $model, $provider ) );

				return $builder
					->using_max_tokens( $max_tokens )
					->generate_text_result();
			},
			$timeout,
			$provider
		);
	}

	/**
	 * Continue a conversation, with tools, and hand back the AI Client's own result object.
	 *
	 * No temperature is set: the SDK treats it as a requirement when it picks a model, which
	 * would hide every model that refuses it. A `[provider, model]` pair keeps a conversation
	 * with the company that signed its earlier messages: the preference alone falls back to
	 * any provider, so the provider is fixed too and only the model can change.
	 *
	 * With tools, Claude is asked to store the request, so the next call of the turn can reuse
	 * its start. If that option is refused, the prompt is sent once more without it.
	 *
	 * @since 2.6.0
	 * @since 2.7.0 Asks Claude to store a request that has tools.
	 * @param array<int, mixed>                  $messages   Plume history items (see Conversation).
	 * @param array<int, array<string, mixed>>   $tools      Canonical tools.
	 * @param string                             $system     System instruction, or ''.
	 * @param int                                $max_tokens Most tokens to write.
	 * @param int                                $timeout    HTTP timeout in seconds, or 0 for core's default.
	 * @param array{0: string, 1: string}|string $model      `[provider id, model id]`, a preferred model id, or '' for Plume's preferences.
	 * @param string                             $provider   Only connector to use, or '' for any. A `[provider, model]` pair still wins.
	 * @return object The AI Client's result.
	 * @throws ProviderException When the history cannot be sent, or the prompt is refused or fails.
	 *
	 * phpcs:ignore Squiz.Commenting.FunctionCommentThrowTag.WrongNumber -- Every throw is a ProviderException; the sniff cannot resolve them.
	 */
	public static function generate_conversation( array $messages, array $tools, string $system, int $max_tokens, int $timeout, array|string $model, string $provider = '' ): object {
		try {
			$history      = Conversation::to_messages( $messages );
			$declarations = Conversation::to_declarations( $tools );

			if ( [] === $history ) {
				throw Conversation::unsupported();
			}
		} catch ( \Throwable $e ) {
			// The SDK refusing a shape, or missing altogether, happens before any request is made.
			throw $e instanceof ProviderException ? $e : Conversation::unsupported();
		}

		$pinned = is_array( $model ) ? $model[0] : $provider;

		return self::run_text(
			static function () use ( $history, $declarations, $system, $max_tokens, $model, $provider, $pinned ) {
				$send = static function ( ?object $config ) use ( $history, $declarations, $system, $max_tokens, $model, $provider, $pinned ) {
					$builder = self::pinned( wp_ai_client_prompt( $history ), $pinned );

					if ( '' !== $system ) {
						$builder = $builder->using_system_instruction( $system );
					}

					$builder = is_array( $model )
						? $builder->using_model_preference( $model )
						: $builder->using_model_preference( ...self::model_preference( $model, $provider ) );

					if ( [] !== $declarations ) {
						$builder = $builder->using_function_declarations( ...$declarations );
					}

					if ( null !== $config ) {
						$builder = $builder->using_model_config( $config );
					}

					return $builder
						->using_max_tokens( $max_tokens )
						->generate_text_result();
				};

				// Only Claude takes the option, and tools are what make a turn send the same start again.
				$config = Connectors::ROUTE_PROVIDER === $pinned && [] !== $declarations ? Conversation::reuse_config() : null;
				$result = $send( $config );

				// A second send is safe here: the request was refused before it was processed, so nothing was charged.
				return null !== $config && self::refused_reuse( $result ) ? $send( null ) : $result;
			},
			$timeout,
			$pinned
		);
	}

	/**
	 * Whether an answer is a refusal of the reuse option, by Claude or by a provider plugin
	 * that already sets it.
	 *
	 * @since 2.7.0
	 * @param mixed $result What core's builder returned.
	 * @return bool
	 */
	private static function refused_reuse( $result ): bool {
		return is_wp_error( $result )
			// Not a token limit error: that one is charged.
			&& in_array( $result->get_error_code(), [ 'prompt_client_error', 'prompt_invalid_argument' ], true )
			&& 400 === self::status_from( $result->get_error_data() )
			&& str_contains( $result->get_error_message(), 'cache_control' );
	}

	/**
	 * Keep a prompt with one provider.
	 *
	 * @since 2.7.0
	 * @param mixed  $builder  Core's prompt builder.
	 * @param string $provider Connector id, or '' to leave the choice to core.
	 * @return mixed The builder.
	 */
	private static function pinned( $builder, string $provider ) {
		return '' === $provider ? $builder : $builder->using_provider( $provider );
	}

	/**
	 * The model ids to prefer: the pinned provider's balanced models, else the one asked for,
	 * else all of Plume's balanced models. On Claude, a model asked for that Plume knows goes
	 * ahead of the balanced ones.
	 *
	 * When none of them is available, core chooses, and the reply names the model.
	 *
	 * @since 2.7.0
	 * @param string $model    Requested model id, or ''.
	 * @param string $provider Pinned connector id, or ''.
	 * @return string[]
	 */
	private static function model_preference( string $model, string $provider ): array {
		if ( '' !== $provider ) {
			$balanced = ModelChoice::MODELS[ (string) array_search( $provider, Connectors::PROVIDERS, true ) ] ?? [];

			return Connectors::ROUTE_PROVIDER === $provider && in_array( $model, ModelChoice::claude_models(), true )
				? array_values( array_unique( [ $model, ...$balanced ] ) )
				: $balanced;
		}

		return '' !== $model ? [ $model ] : ModelChoice::preferences( ProviderFactory::default_slug() );
	}

	/**
	 * Run a text prompt: availability, request timeout and error mapping.
	 *
	 * @since 2.6.0
	 * @param \Closure $prompt  Builds the prompt and runs it.
	 * @param int      $timeout  HTTP timeout in seconds, or 0 for core's default.
	 * @param string   $provider Pinned connector id, or ''.
	 * @return object The AI Client's result.
	 * @throws ProviderException When the prompt is refused, fails, or answers with something unusable.
	 */
	private static function run_text( \Closure $prompt, int $timeout, string $provider ): object {
		if ( ! self::is_text_available( $provider ) ) {
			throw self::failure(
				Connectors::ROUTE_PROVIDER === $provider
					? __( 'Claude is not available through WordPress right now. Check Settings → Connectors in WordPress, then try again.', 'plume' )
					: __( 'The AI provider connected in WordPress is not available right now. Check Settings → Connectors in WordPress, then try again.', 'plume' ),
				'ai_client_unavailable',
				422
			);
		}

		$timeout_filter = static fn(): float => (float) $timeout;

		try {
			if ( $timeout > 0 ) {
				add_filter( 'wp_ai_client_default_request_timeout', $timeout_filter, PHP_INT_MAX );
			}

			$result = $prompt();
		} catch ( \Throwable ) {
			// Core's wrapper catches `Exception`, so this is an `Error`: a broken integration,
			// possibly after the provider answered and charged. Status 0 keeps it out of retries.
			throw self::failure(
				__( 'Plume could not read the answer from the AI service. Please try again.', 'plume' ),
				'invalid_response',
				0
			);
		} finally {
			remove_filter( 'wp_ai_client_default_request_timeout', $timeout_filter, PHP_INT_MAX );
		}

		if ( is_wp_error( $result ) ) {
			throw self::from_wp_error( $result, 'text' );
		}

		if ( ! is_object( $result ) ) {
			throw self::failure(
				__( 'The AI did not return any text. Please try again.', 'plume' ),
				'invalid_response',
				0
			);
		}

		return $result;
	}

	// phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped

	/**
	 * Turn one of core's prompt errors into a Plume one.
	 *
	 * Core raises a closed set of codes from `exception_to_wp_error()`, plus
	 * `prompt_prevented` from the kill switch. Two get a Plume code, because
	 * `ErrorCodes` keys on the code before the status and on status alone a prevented
	 * prompt and a network failure both read as a generic server error. The rest keep
	 * core's code and status, which the status rules already categorise.
	 *
	 * **Core's message is never passed on.** It is the SDK's `$e->getMessage()`,
	 * written for a developer and able to carry a model id, a URL or prompt text.
	 *
	 * @since 2.4.0
	 * @since 2.5.0 Takes the kind of request, so a text failure does not talk about images.
	 * @param \WP_Error $error The error core returned.
	 * @param string    $kind  'image' or 'text'.
	 * @return ProviderException
	 */
	private static function from_wp_error( \WP_Error $error, string $kind = 'image' ): ProviderException {
		$code    = $error->get_error_code();
		$status  = self::status_from( $error->get_error_data() );
		$is_text = 'text' === $kind;

		if ( 'prompt_prevented' === $code ) {
			// Core sends 503, which `is_retryable()` counts as transient. It is the
			// opposite: the owner switched AI off, and a filter can refuse per request,
			// so a retry loop would hammer a deliberate no. 403 says refused.
			return self::failure(
				__( 'AI features are switched off on this site.', 'plume' ),
				'provider_unavailable',
				403
			);
		}

		if ( 'prompt_network_error' === $code ) {
			return self::failure(
				$is_text
					? __( 'The AI service could not be reached. Please try again.', 'plume' )
					: __( 'The AI image service could not be reached. Please try again.', 'plume' ),
				'http_request_failed',
				// A timeout is the common cause for a long post, and the provider may still be
				// writing, or have charged. Core sends 503, which would be re-sent up to three
				// times, so text is final. Images were never retried, so their status is kept.
				$is_text ? 0 : $status
			);
		}

		if ( $is_text && in_array( $status, [ 401, 403 ], true ) ) {
			// Plume-written and specific: "try again" is wrong advice for a refused key.
			return self::failure(
				__( 'The AI provider connected in WordPress refused the request. Check its key under Settings → Connectors in WordPress.', 'plume' ),
				self::is_core_code( $code ) ? $code : 'prompt_builder_error',
				$status
			);
		}

		return self::failure(
			$is_text
				? __( 'The AI could not write this text. Please try again.', 'plume' )
				: __( 'The AI could not generate this image. Please try again.', 'plume' ),
			self::is_core_code( $code ) ? $code : 'prompt_builder_error',
			$status
		);
	}

	/**
	 * Read an HTTP status off core's error data, failing closed.
	 *
	 * Anything that is not a plain HTTP error status becomes 0, which
	 * `ProviderException::is_retryable()` treats as final. It keys on the status alone,
	 * so an absent or malformed one defaulting to 500 would have the prompt re-sent
	 * three times for a fault no retry can fix.
	 *
	 * @since 2.4.0
	 * @param mixed $data Whatever core put in the WP_Error.
	 * @return int An HTTP status in 400 to 599, or 0.
	 */
	private static function status_from( $data ): int {
		if ( ! is_array( $data ) || ! isset( $data['status'] ) || ! is_numeric( $data['status'] ) ) {
			return 0;
		}

		$status = (int) $data['status'];

		return $status >= 400 && $status <= 599 ? $status : 0;
	}

	/**
	 * Whether a code looks like one of core's own, rather than arbitrary text.
	 *
	 * The code reaches telemetry and the REST body, and `get_error_code()` returns
	 * whatever built the WP_Error, which need not be core's. Anything else is reported
	 * under Plume's own generic code.
	 *
	 * @since 2.4.0
	 * @param mixed $code The code core reported.
	 * @return bool
	 */
	private static function is_core_code( $code ): bool {
		return is_string( $code ) && 1 === preg_match( '/^prompt_[a-z_]+$/', $code );
	}

	/**
	 * Build a ProviderException carrying this provider's slug.
	 *
	 * @since 2.4.0
	 * @param string $message Owner-readable, Plume-written.
	 * @param string $code    Error code for telemetry and the REST body.
	 * @param int    $status  HTTP status; 0 for a failure that retrying cannot fix.
	 * @return ProviderException
	 */
	private static function failure( string $message, string $code, int $status ): ProviderException {
		return new ProviderException( $message, ProviderFactory::AI_CLIENT_SLUG, $status, [], null, $code );
	}
}
