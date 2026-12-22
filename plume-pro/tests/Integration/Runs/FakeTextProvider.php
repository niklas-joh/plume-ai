<?php
/**
 * A text provider a test controls, for background drafting.
 *
 * @package Plume\Pro\Tests\Integration\Runs
 */

declare( strict_types=1 );

namespace Plume\Pro\Tests\Integration\Runs;

use Plume\Providers\CompletionRequest;
use Plume\Providers\CompletionResponse;
use Plume\Providers\GeneratedImage;
use Plume\Providers\ProviderException;
use Plume\Providers\ProviderInterface;
use Plume\Providers\StreamControl;
use Plume\Background\BackgroundScope;

/**
 * Answers the calendar idea prompt with one idea and every other prompt with a short Markdown post.
 *
 * @since NEXT_VERSION
 */
class FakeTextProvider implements ProviderInterface {

	/**
	 * Features of the calls made, in order: `chat` for the idea, `generator` for the post.
	 *
	 * @var string[]
	 */
	public array $calls = [];

	/**
	 * Credits every answer reports.
	 *
	 * @var int
	 */
	public int $credits = 0;

	/**
	 * Report the credits only for this feature (`chat` or `generator`). Empty means every call.
	 *
	 * @var string
	 */
	public string $charge_on = '';

	/**
	 * What to do: ok, garbage (an unreadable idea), rate_limit (throw) or empty (a blank answer).
	 *
	 * @var string
	 */
	public string $mode = 'ok';

	/**
	 * The code a call throws when the mode is `error`, for example a refusal from the background lane.
	 *
	 * @var string
	 */
	public string $error_code = '';

	/**
	 * The run id the background scope held at each call, 0 when it was off.
	 *
	 * @var int[]
	 */
	public array $scope = [];

	/**
	 * Build the provider.
	 *
	 * @since NEXT_VERSION
	 * @param string $slug Provider slug it reports.
	 */
	public function __construct( public string $slug = 'ollama' ) {}

	/**
	 * Answer a request.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest $request The request.
	 * @return CompletionResponse
	 * @throws ProviderException When the mode is rate_limit.
	 */
	public function complete( CompletionRequest $request ): CompletionResponse {
		$feature       = (string) ( $request->metadata['feature'] ?? '' );
		$this->calls[] = $feature;
		$this->scope[] = BackgroundScope::run_id();
		if ( 'error' === $this->mode ) {
			throw new ProviderException( 'Refused', $this->slug, 0, [], null, $this->error_code );
		}
		$credits       = ( '' === $this->charge_on || $feature === $this->charge_on ) ? $this->credits : 0;
		if ( 'rate_limit' === $this->mode ) {
			throw new ProviderException( 'Slow down', $this->slug, 429, [], null, 'rate_limit_exceeded' );
		}

		$prompt = (string) ( $request->messages[0]['content'] ?? '' );
		if ( str_contains( $prompt, 'Suggest one new blog post topic' ) ) {
			if ( in_array( $this->mode, [ 'garbage', 'empty' ], true ) ) {
				return new CompletionResponse( 'empty' === $this->mode ? ' ' : 'nonsense', 'm', 1, 1, [], null, 0, 0, $credits );
			}
			preg_match( '/\d{4}-\d{2}-\d{2}/', $prompt, $day );
			$idea = [
				'date'     => $day[0],
				'title'    => 'Winter gardening tips',
				'category' => '',
				'reason'   => 'Fits your garden posts.',
			];

			return new CompletionResponse( (string) wp_json_encode( [ $idea ] ), 'm', 1, 1, [], null, 0, 0, $credits );
		}

		$body = 'empty' === $this->mode ? '   ' : "## Start with the soil\n\nWrite about soil.\n\n## Keep it warm\n\nCover the beds.";

		return new CompletionResponse( $body, 'm', 1, 1, [], null, 0, 0, $credits );
	}

	/**
	 * Streaming is not offered.
	 *
	 * @since NEXT_VERSION
	 * @param CompletionRequest  $request  The request.
	 * @param callable           $on_event Unused.
	 * @param StreamControl|null $control  Unused.
	 * @return CompletionResponse
	 */
	public function stream( CompletionRequest $request, callable $on_event, ?StreamControl $control = null ): CompletionResponse {
		return $this->complete( $request );
	}

	/**
	 * Streaming is not offered.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function supports_streaming(): bool {
		return false;
	}

	/**
	 * Images are not offered.
	 *
	 * @since NEXT_VERSION
	 * @param string               $prompt  Unused.
	 * @param array<string, mixed> $options Unused.
	 * @return GeneratedImage
	 * @throws \LogicException Always.
	 */
	public function generate_image( string $prompt, array $options = [] ): GeneratedImage {
		throw new \LogicException( 'Not offered.' );
	}

	/**
	 * Provider slug.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function get_slug(): string {
		return $this->slug;
	}

	/**
	 * Models.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string>
	 */
	public function get_models(): array {
		return [ 'm' => 'M' ];
	}

	/**
	 * Default model.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public function get_default_model(): string {
		return 'm';
	}

	/**
	 * Always available.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function is_available(): bool {
		return true;
	}

	/**
	 * No tools.
	 *
	 * @since NEXT_VERSION
	 * @return bool
	 */
	public function supports_tools(): bool {
		return false;
	}

	/**
	 * No images.
	 *
	 * @since NEXT_VERSION
	 * @param string $text   Unused.
	 * @param string $mime   Unused.
	 * @param string $base64 Unused.
	 * @return array<string, mixed>|null
	 */
	public function image_message( string $text, string $mime, string $base64 ): ?array {
		return null;
	}
}
