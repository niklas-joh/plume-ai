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
use Plume\Tests\Helpers\SdkMessageDouble;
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
 * Shaped like the model metadata a result carries, answering getId().
 */
final class ModelMetadataDouble {

	/**
	 * Constructor.
	 *
	 * @param mixed $id What getId() returns.
	 */
	public function __construct( private $id ) {}

	public function getId() {
		return $this->id;
	}
}

/**
 * Shaped like a result that knows which model produced it.
 */
final class ModelledResultDouble {

	/**
	 * Constructor.
	 *
	 * @param mixed $metadata What getModelMetadata() returns, or a Throwable to raise.
	 */
	public function __construct( private $metadata ) {}

	public function getModelMetadata() {
		if ( $this->metadata instanceof \Throwable ) {
			throw $this->metadata;
		}
		return $this->metadata;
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
	 * Returns whether it is retryable as well as the code, because that is the
	 * thing about these refusals most easily got wrong: none of them can resolve
	 * by calling the same thing again, so every one has to be non-retryable or the
	 * adapter's retry loop will burn seconds of back-off before giving up.
	 *
	 * @param callable $fn Callable expected to throw.
	 * @return array{code: string, message: string, status: int, provider: string, retryable: bool}
	 */
	private function refusal( callable $fn ): array {
		try {
			$fn();
		} catch ( ProviderException $e ) {
			return [
				'code'      => $e->get_error_code(),
				'message'   => $e->getMessage(),
				'status'    => $e->get_http_status(),
				'provider'  => $e->get_provider(),
				'retryable' => $e->is_retryable(),
			];
		}

		$this->fail( 'Expected a ProviderException' );
	}

	/**
	 * Assert what every refusal from this class has in common.
	 *
	 * Status 0 on all of them, whether raised here or delegated to
	 * `GeneratedImage::from_base64()`, which is what makes them non-retryable:
	 * `ProviderException::is_retryable()` counts 429, 500, 502, 503 and 504 as
	 * worth another go, and none of these failures is. `ImagesModule` turns a 0
	 * into a 422 for the REST caller.
	 *
	 * @param array{code: string, message: string, status: int, provider: string, retryable: bool} $refusal Refusal.
	 */
	private function assertRefusal( array $refusal ): void {
		$this->assertSame( 'invalid_response', $refusal['code'] );
		$this->assertSame( 0, $refusal['status'] );
		$this->assertFalse( $refusal['retryable'], 'a refusal that cannot resolve must not be retried' );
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
		// These two are raised by GeneratedImage, not by the mapper, and carry the
		// same status, so a caller cannot tell the layers apart. That is the point.
		$this->assertRefusal( $this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( '!!!!' ) ) ) );

		// Copied out because the closure is static and so has no $this.
		$gif = $this->gif_b64;

		$this->assertRefusal( $this->refusal( static fn() => ResultMapper::to_generated_image( new FileDouble( $gif ) ) ) );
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

	/**
	 * The model that ran is read off the result, not taken from what was asked for.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_the_model_that_ran_is_read_off_the_result(): void {
		$this->assertSame(
			'gemini-image-x',
			ResultMapper::model_id( new ModelledResultDouble( new ModelMetadataDouble( 'gemini-image-x' ) ) )
		);
	}

	/**
	 * A model id that cannot be read is '', and never raises.
	 *
	 * An image that was generated and paid for must not fail because its model id could
	 * not be read, so every unreadable shape answers an empty string.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_unreadable_model_id_is_empty_and_never_raises(): void {
		$unreadable = [
			'a result with no model metadata' => new \stdClass(),
			'metadata that is not an object'  => new ModelledResultDouble( 'gpt' ),
			'metadata with no getId()'        => new ModelledResultDouble( new \stdClass() ),
			'an id that is not a string'      => new ModelledResultDouble( new ModelMetadataDouble( 42 ) ),
			'an accessor that throws'         => new ModelledResultDouble( new \RuntimeException( 'boom' ) ),
		];

		foreach ( $unreadable as $label => $result ) {
			$this->assertSame( '', ResultMapper::model_id( $result ), $label );
		}
	}

	/**
	 * A candidate that stopped at the output limit marks the reply as unfinished.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_reply_stopped_at_the_output_limit_is_marked_cut_off(): void {
		$parts = [ [ self::text_part( 'Half a sen' ) ] ];

		$this->assertTrue( ResultMapper::conversation_response( $this->conversation_result( $parts, 'length' ) )->is_cut_off() );
		$this->assertFalse( ResultMapper::conversation_response( $this->conversation_result( $parts, 'stop' ) )->is_cut_off() );
		$this->assertFalse( ResultMapper::conversation_response( $this->conversation_result( $parts ) )->is_cut_off() );
	}

	/**
	 * A one-off request, as the post starter makes, is marked the same way.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_a_single_answer_stopped_at_the_output_limit_is_marked_cut_off(): void {
		$result = new class() {
			public function toText(): string {
				return 'Half a sen';
			}

			public function getCandidates(): array {
				return [
					new class() {
						public function getFinishReason(): object {
							return (object) [ 'value' => 'length' ];
						}
					},
				];
			}
		};

		$this->assertTrue( ResultMapper::text_response( $result )->is_cut_off() );
	}

	/**
	 * A provider plugin that fails may answer with its own error sentence as the reply. That is a
	 * failure, not text, and its words are not passed on.
	 *
	 * @since NEXT_VERSION
	 */
	public function test_an_answer_that_ended_in_an_error_is_never_taken_as_text(): void {
		$parts = [ [ self::text_part( 'Failed to generate authentication token.' ) ] ];

		// No text to read at all, as when the SDK's toText() would throw.
		$one_off = new class() {
			public function toText(): string {
				throw new \RuntimeException( 'No text content found in first candidate' );
			}

			public function getCandidates(): array {
				return [
					new class() {
						public function getFinishReason(): object {
							return (object) [ 'value' => 'error' ];
						}
					},
				];
			}
		};

		$image = new class() {
			public function toFiles(): array {
				return [];
			}

			public function getCandidates(): array {
				return [
					new class() {
						public function getFinishReason(): object {
							return (object) [ 'value' => 'error' ];
						}
					},
				];
			}
		};

		$reads = [
			'one-off'              => fn() => ResultMapper::text_response( $one_off ),
			'conversation'         => fn() => ResultMapper::conversation_response( $this->conversation_result( $parts, 'error' ) ),
			'conversation, empty'  => fn() => ResultMapper::conversation_response( $this->conversation_result( [ [] ], 'error' ) ),
			'conversation, mixed finish' => function () {
				$result = new class() {
					public function getCandidates(): array {
						return [
							new class() {
								public function getFinishReason(): object {
									return (object) [ 'value' => 'stop' ];
								}
							},
							new class() {
								public function getFinishReason(): object {
									return (object) [ 'value' => 'error' ];
								}
							},
						];
					}
				};
				return ResultMapper::conversation_response( $result );
			},
			'image with no files'  => fn() => ResultMapper::first_image( $image ),
		];

		foreach ( $reads as $label => $read ) {
			try {
				$read();
				$this->fail( "Expected a ProviderException: $label" );
			} catch ( ProviderException $e ) {
				$this->assertSame( 'provider_unavailable', $e->get_error_code(), $label );
				$this->assertSame( 0, $e->get_http_status(), $label );
				$this->assertStringContainsString( 'reported an error instead of answering', $e->getMessage(), $label );
				$this->assertStringNotContainsString( 'authentication token', $e->getMessage(), $label );
				$this->assertSame( 'wp_ai', $e->get_provider(), $label );
			}
		}
	}

	/**
	 * A result with one candidate per list of parts.
	 *
	 * @param array<int, array<int, array<string, mixed>>> $messages Parts of each model message.
	 * @param string                                       $finish   Each candidate's finish reason, or '' for a candidate that reports none.
	 * @return object
	 */
	private function conversation_result( array $messages, string $finish = '' ): object {
		Functions\when( 'wp_json_encode' )->alias( static fn( $value ) => json_encode( $value ) );

		return new class( $messages, $finish ) {
			public function __construct( private array $messages, private string $finish ) {}

			public function getCandidates(): array {
				$finish = $this->finish;
				return array_map(
					static fn( array $parts ) => new class( $parts, $finish ) {
						public function __construct( private array $parts, private string $finish ) {}

						// As Candidate::getFinishReason(): an enum read through its value.
						public function getFinishReason(): object {
							return (object) [ 'value' => '' === $this->finish ? 'stop' : $this->finish ];
						}

						public function getMessage(): object {
							return new SdkMessageDouble(
								[
									'role'  => 'model',
									'parts' => $this->parts,
								]
							);
						}
					},
					$this->messages
				);
			}

			public function getProviderMetadata(): object {
				return new ModelMetadataDouble( 'openai' );
			}

			public function getModelMetadata(): object {
				return new ModelMetadataDouble( 'gpt-x' );
			}
		};
	}

	private static function text_part( string $text, string $channel = 'content' ): array {
		return [ 'channel' => $channel, 'type' => 'text', 'text' => $text ];
	}

	private static function call_part( array $call ): array {
		return [ 'channel' => 'content', 'type' => 'functionCall', 'functionCall' => $call ];
	}

	public function test_a_conversation_answer_carries_text_calls_messages_and_the_model(): void {
		$thought  = self::text_part( 'secret reasoning', 'thought' ) + [ 'thoughtSignature' => 'sig' ];
		$response = ResultMapper::conversation_response(
			$this->conversation_result(
				[
					[ $thought, self::text_part( 'Looking.' ) ],
					[ self::call_part( [ 'name' => 'one' ] ) ],
					[ self::call_part( [ 'id' => 'b', 'name' => 'two', 'args' => [ 'n' => 1 ] ] ) ],
					[],
				]
			)
		);

		$calls = [
			[ 'id' => 'wp_ai_call_0', 'name' => 'one', 'arguments' => [] ],
			[ 'id' => 'b', 'name' => 'two', 'arguments' => [ 'n' => 1 ] ],
		];
		$this->assertSame( 'Looking.', $response->content );
		$this->assertSame( 'gpt-x', $response->model );
		$this->assertSame( $calls, $response->raw['tool_calls'] );
		$this->assertSame( $calls[0], $response->tool_call );
		$this->assertSame( [ 'openai', 'gpt-x' ], $response->raw['wp_ai_model'] );
		$this->assertCount( 3, $response->raw['wp_ai_messages'], 'a message with no parts is not replayed' );
		$this->assertSame( $thought, $response->raw['wp_ai_messages'][0]['parts'][0] );
		$this->assertArrayNotHasKey( 'id', $response->raw['wp_ai_messages'][1]['parts'][0]['functionCall'] );
	}

	/** @dataProvider unusable_conversations */
	public function test_an_unusable_conversation_answer_is_final( array $messages ): void {
		try {
			ResultMapper::conversation_response( $this->conversation_result( $messages ) );
			$this->fail( 'Expected a ProviderException' );
		} catch ( ProviderException $e ) {
			$this->assertSame( 'invalid_response', $e->get_error_code() );
			$this->assertSame( 0, $e->get_http_status() );
		}
	}

	public static function unusable_conversations(): array {
		return [
			'only thinking' => [ [ [ [ 'channel' => 'thought', 'type' => 'text', 'text' => 'hm' ] ] ] ],
			'no parts'      => [ [ [] ] ],
			'too large'     => [ [ [ [ 'channel' => 'thought', 'type' => 'text', 'text' => str_repeat( 'a', ResultMapper::MAX_TEXT_BYTES ) ], [ 'channel' => 'content', 'type' => 'text', 'text' => 'x' ] ] ] ],
		];
	}
}
