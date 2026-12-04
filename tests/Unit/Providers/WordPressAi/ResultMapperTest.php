<?php
/**
 * Tests for mapping a WordPress AI Client result to a GeneratedImage.
 *
 * @package Plume\Tests\Unit\Providers\WordPressAi
 */

declare( strict_types=1 );

namespace Plume\Tests\Unit\Providers\WordPressAi;

use Brain\Monkey;
use Brain\Monkey\Functions;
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

		// Three of the five refusals build their sentence with __(). Without this,
		// Brain Monkey raises MissingFunctionExpectations and the test never reaches
		// the assertion it was written for, so the refusal goes unverified.
		Functions\when( '__' )->returnArg();

		$this->png_b64 = TestImages::PNG_B64;
	}

	protected function tearDown(): void {
		Monkey\tearDown();
		parent::tearDown();
	}

	/**
	 * What the ProviderException a callable raises actually carries.
	 *
	 * Returns the status and provider as well as the code, so a refusal that
	 * reaches the REST layer with the wrong status cannot pass unnoticed.
	 *
	 * @param callable $fn Callable expected to throw.
	 * @return array{code: string, message: string, status: int, provider: string}
	 */
	private function refusal( callable $fn ): array {
		try {
			$fn();
		} catch ( ProviderException $e ) {
			return [
				'code'     => $e->get_error_code(),
				'message'  => $e->getMessage(),
				'status'   => $e->get_http_status(),
				'provider' => $e->get_provider(),
			];
		}

		$this->fail( 'Expected a ProviderException' );
	}

	/**
	 * Assert a refusal's code, status and provider in one place.
	 *
	 * The status is passed in rather than assumed, because the two layers that
	 * raise `invalid_response` here disagree about it: this class raises 502, and
	 * `GeneratedImage::from_base64()` raises 0, which `ImagesModule` turns into a
	 * 422. Pinning it per case keeps that difference visible instead of letting a
	 * loose assertion hide it. Reconciling the two belongs to the slice that wires
	 * this in, not here, because `GeneratedImage` is shared with every other
	 * provider and changing its status would change their behaviour too.
	 *
	 * @param array{code: string, message: string, status: int, provider: string} $refusal Refusal.
	 * @param int                                                                 $status  Expected HTTP status.
	 */
	private function assertRefusal( array $refusal, int $status = 502 ): void {
		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertSame( $status, $refusal['status'] );
		// The literal, not ResultMapper::SLUG, which is private. This is also what a
		// REST caller sees, so a change to the value should fail here.
		$this->assertSame( 'wp_ai', $refusal['provider'] );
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

		$this->assertRefusal( $refusal );
		$this->assertStringContainsString( 'did not return an image', $refusal['message'] );
	}

	/**
	 * A result shape Plume does not recognise is refused rather than assumed.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unrecognised_result_is_refused(): void {
		$this->assertRefusal( $this->refusal( static fn() => ResultMapper::first_image( new StrangeResult() ) ) );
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

		$this->assertRefusal( $refusal );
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

		$this->assertRefusal( $refusal );
		$this->assertStringContainsString( 'too large', $refusal['message'] );
	}

	/**
	 * A payload that is not a PNG, JPEG or WebP is refused.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_payload_that_is_not_an_accepted_image_is_refused(): void {
		// '!!!!' is outside the base64 alphabet, so strict decoding refuses it before
		// anything looks at image bytes. A string with spaces would be stripped and
		// decoded instead, which pins a different branch than the name suggests.
		// Status 0: both of these are raised by GeneratedImage, not by the mapper.
		$this->assertRefusal( $this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( '!!!!' ) ) ), 0 );

		// Copied out because the closure is static and so has no $this.
		$gif = $this->gif_b64;

		$this->assertRefusal( $this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( $gif ) ) ), 0 );
	}

	/**
	 * A file shape Plume does not recognise is refused.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unrecognised_file_is_refused(): void {
		foreach ( [ new \stdClass(), 'not a file', null ] as $not_a_file ) {
			$this->assertRefusal( $this->refusal( static fn() => ResultMapper::to_generated_image( $not_a_file ) ) );
		}
	}
}
