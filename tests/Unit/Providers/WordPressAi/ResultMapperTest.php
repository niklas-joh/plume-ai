<?php
/**
 * Tests for mapping a WordPress AI Client result to a GeneratedImage.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use PHPUnit\Framework\TestCase;
use Plume\Providers\ProviderException;
use Plume\Providers\WordPressAi\ResultMapper;
use Plume\Tests\Helpers\TestImages;

/**
 * Shaped like WordPress\AiClient\Files\DTO\File.
 *
 * A double rather than the real class: the SDK ships with WordPress, not with
 * Plume, so it is absent from the unit-test tree. Signatures were read from
 * WordPress 7.1's bundled wp-includes/php-ai-client, where getBase64Data() returns
 * plain base64 with no data-URI prefix, and null for a remote file.
 *
 * phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
 * phpcs:disable Squiz.Commenting.FunctionComment.Missing
 *
 * @since NEXT_VERSION
 */
final class FileDouble {

	/**
	 * Constructor.
	 *
	 * @param string|null $b64  Base64 payload, or null for a remote file.
	 * @param string      $mime The file's own claim about its type.
	 */
	public function __construct( private ?string $b64, private string $mime = 'image/png' ) {}

	public function getBase64Data(): ?string {
		return $this->b64;
	}

	public function getMimeType(): string {
		return $this->mime;
	}
}

/**
 * Shaped like WordPress\AiClient\Results\DTO\GenerativeAiResult.
 *
 * @since NEXT_VERSION
 */
final class ResultDouble {

	/**
	 * Constructor.
	 *
	 * @param array<int, object> $files Files the result carries.
	 */
	public function __construct( private array $files ) {}

	public function toFiles(): array {
		return $this->files;
	}
}

/**
 * A result that does not answer toFiles(), i.e. an SDK shape Plume does not know.
 *
 * @since NEXT_VERSION
 */
final class StrangeResult {

	public function somethingElse(): array {
		return [];
	}
}

// phpcs:enable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid
// phpcs:enable Squiz.Commenting.FunctionComment.Missing

/**
 * The mapper decides what reaches the media library, so each refusal is pinned.
 *
 * Every object it reads is taken duck-typed, so these doubles exercise the real
 * code path rather than a seam: nothing here is stubbed inside ResultMapper.
 *
 * @since NEXT_VERSION
 */
class ResultMapperTest extends TestCase {

	/** @var string Base64 of a real 1x1 PNG. */
	private string $png_b64 = '';

	/** @var string Base64 of a real 1x1 GIF, which is not an accepted type. */
	private string $gif_b64 = 'R0lGODdhAQABAIAAAAAAAP///ywAAAAAAQABAAACAkQBADs=';

	protected function setUp(): void {
		parent::setUp();
		Monkey\setUp();
		$this->png_b64 = TestImages::PNG_B64;
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * The error code of the ProviderException a callable raises.
	 *
	 * @param callable $fn Callable expected to throw.
	 * @return array{code: string, message: string}
	 */
	private function refusal( callable $fn ): array {
		try {
			$fn();
		} catch ( ProviderException $e ) {
			return [
				'code'    => $e->get_error_code(),
				'message' => $e->getMessage(),
			];
		}

		$this->fail( 'Expected a ProviderException' );
	}

	/**
	 * An inline PNG becomes a GeneratedImage whose type comes from its bytes.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_inline_png_is_mapped(): void {
		$image = ResultMapper::to_generated_image( new FileDouble( $this->png_b64 ) );

		$this->assertSame( 'image/png', $image->mime );
		$this->assertSame( 'png', $image->extension() );
	}

	/**
	 * The file's own MIME type is not trusted over the bytes.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_files_claimed_mime_type_is_ignored(): void {
		$image = ResultMapper::to_generated_image( new FileDouble( $this->png_b64, 'image/jpeg' ) );

		$this->assertSame( 'image/png', $image->mime );
	}

	/**
	 * first_image() takes the first file of a result.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_first_file_of_a_result_is_used(): void {
		$result = new ResultDouble(
			[
				new FileDouble( $this->png_b64 ),
				new FileDouble( $this->gif_b64 ),
			]
		);

		$this->assertSame( 'image/png', ResultMapper::first_image( $result )->mime );
	}

	/**
	 * A result with no files is refused with a sentence the owner can read.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_result_with_no_files_is_refused(): void {
		$refusal = $this->refusal( static fn() => ResultMapper::first_image( new ResultDouble( [] ) ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertStringContainsString( 'did not return an image', $refusal['message'] );
	}

	/**
	 * A result shape Plume does not recognise is refused rather than assumed.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unrecognised_result_is_refused(): void {
		$this->assertSame(
			'invalid_response',
			$this->refusal( static fn() => ResultMapper::first_image( new StrangeResult() ) )['code']
		);
	}

	/**
	 * A remote file is refused rather than fetched.
	 *
	 * Fetching would be an outbound request to a host the provider chose, needing its
	 * own size limit, timeout and host policy. Refusing says so instead.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_remote_file_is_refused(): void {
		$refusal = $this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( null ) ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertStringContainsString( 'Settings', $refusal['message'] );
	}

	/**
	 * An oversized payload is refused before anything decodes it.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_oversized_payload_is_refused(): void {
		$oversized = str_repeat( 'A', ResultMapper::MAX_ENCODED_BYTES + 1 );

		$refusal = $this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( $oversized ) ) );

		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertStringContainsString( 'too large', $refusal['message'] );
	}

	/**
	 * A payload that is not a PNG, JPEG or WebP is refused.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_payload_that_is_not_an_accepted_image_is_refused(): void {
		$this->assertSame(
			'invalid_response',
			$this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( 'not base64 at all' ) ) )['code']
		);
		$this->assertSame(
			'invalid_response',
			$this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( $this->gif_b64 ) ) )['code']
		);
	}

	/**
	 * A file shape Plume does not recognise is refused.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unrecognised_file_is_refused(): void {
		foreach ( [ new \stdClass(), 'not a file', null ] as $not_a_file ) {
			$this->assertSame(
				'invalid_response',
				$this->refusal( static fn() => ResultMapper::to_generated_image( $not_a_file ) )['code']
			);
		}
	}
}
