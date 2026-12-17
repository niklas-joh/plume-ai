<?php
/**
 * Pulls one string field out of a tool call's JSON arguments while they stream.
 *
 * @package Plume
 */

declare( strict_types=1 );
namespace Plume\Modules\Chat;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Incremental extractor of one top-level JSON string field.
 *
 * Tool arguments arrive as JSON fragments cut at arbitrary bytes, so an escape
 * (`\"`, `\\`, `\uXXXX`), a surrogate pair or a multi-byte UTF-8 character can be
 * split across fragments; feed() holds such a tail back until it is complete, so every
 * returned piece is valid UTF-8. Only the top-level key counts: a nested object with a
 * key of the same name is skipped, as are all other fields.
 *
 * @since 2.4.0
 */
final class ToolArgumentTextExtractor {

	/**
	 * Tools whose field is shown as reply text while it streams.
	 *
	 * @since 2.4.0
	 */
	public const DISPLAY_FIELDS = [
		'chat_response' => 'message',
		'plan_post'     => 'analysis',
		'plan_update'   => 'analysis',
	];

	/**
	 * Tools whose field is only counted in words, for `step.progress`.
	 *
	 * Empty since a chat edit carries its body in plan_update and nothing shows the count. The
	 * mechanism is kept for the next long argument; see the follow-up in the PR that emptied it.
	 *
	 * @since 2.4.0
	 * @var array<string, string>
	 */
	public const PROGRESS_FIELDS = [];

	private const START       = 0;
	private const KEY_OR_END  = 1;
	private const IN_KEY      = 2;
	private const COLON       = 3;
	private const VALUE       = 4;
	private const TARGET      = 5;
	private const SKIP_STRING = 6;
	private const SKIP_NESTED = 7;
	private const SKIP_SCALAR = 8;
	private const AFTER_VALUE = 9;
	private const DONE        = 10;

	/**
	 * Parser state (one of the private constants).
	 *
	 * @var int
	 */
	private int $state = self::START;

	/**
	 * Raw bytes of the key being read.
	 *
	 * @var string
	 */
	private string $key = '';

	/**
	 * Whether the previous byte was a backslash (inside a string).
	 *
	 * @var bool
	 */
	private bool $escape = false;

	/**
	 * Hex digits of a `\u` escape collected so far; null when not in one.
	 *
	 * @var string|null
	 */
	private ?string $unicode = null;

	/**
	 * A high surrogate waiting for its low half.
	 *
	 * @var int|null
	 */
	private ?int $high_surrogate = null;

	/**
	 * Nesting depth inside a skipped object or array value.
	 *
	 * @var int
	 */
	private int $nest = 0;

	/**
	 * Whether a skipped nested value is inside a string.
	 *
	 * @var bool
	 */
	private bool $nested_in_string = false;

	/**
	 * Decoded bytes not yet returned because they end in an incomplete UTF-8 sequence.
	 *
	 * @var string
	 */
	private string $pending = '';

	/**
	 * Words seen in the field so far.
	 *
	 * @var int
	 */
	private int $words = 0;

	/**
	 * Whether the last decoded byte was inside a word.
	 *
	 * @var bool
	 */
	private bool $in_word = false;

	/**
	 * Constructor.
	 *
	 * @since 2.4.0
	 * @param string $field Top-level key whose string value is extracted.
	 */
	public function __construct( private readonly string $field ) {}

	/**
	 * The field to extract for a tool, or null when the tool streams nothing worth showing.
	 *
	 * @since 2.4.0
	 * @param string $tool Tool name.
	 * @return string|null
	 */
	public static function field_for( string $tool ): ?string {
		return self::DISPLAY_FIELDS[ $tool ] ?? self::PROGRESS_FIELDS[ $tool ] ?? null;
	}

	/**
	 * Whether a tool's field is shown as reply text (rather than only counted).
	 *
	 * @since 2.4.0
	 * @param string $tool Tool name.
	 * @return bool
	 */
	public static function is_display_tool( string $tool ): bool {
		return isset( self::DISPLAY_FIELDS[ $tool ] );
	}

	/**
	 * Feed the next fragment of the arguments JSON.
	 *
	 * @since 2.4.0
	 * @param string $fragment Raw JSON fragment.
	 * @return string Newly decoded text of the field (valid UTF-8; may be empty).
	 */
	public function feed( string $fragment ): string {
		$out    = '';
		$length = strlen( $fragment );
		for ( $i = 0; $i < $length; $i++ ) {
			$out .= $this->step( $fragment[ $i ] );
		}
		return $this->release( $out );
	}

	/**
	 * Words counted in the field so far.
	 *
	 * @since 2.4.0
	 * @return int
	 */
	public function words(): int {
		return $this->words;
	}

	/**
	 * Advance the parser by one byte.
	 *
	 * @param string $c One byte.
	 * @return string Decoded output for this byte, if any.
	 */
	private function step( string $c ): string {
		switch ( $this->state ) {
			case self::START:
				if ( '{' === $c ) {
					$this->state = self::KEY_OR_END;
				}
				return '';
			case self::KEY_OR_END:
				if ( '"' === $c ) {
					$this->key   = '';
					$this->state = self::IN_KEY;
				} elseif ( '}' === $c ) {
					$this->state = self::DONE;
				}
				return '';
			case self::IN_KEY:
				if ( $this->escape ) {
					$this->escape = false;
					$this->key   .= $c;
				} elseif ( '\\' === $c ) {
					$this->escape = true;
					$this->key   .= $c;
				} elseif ( '"' === $c ) {
					$this->state = self::COLON;
				} else {
					$this->key .= $c;
				}
				return '';
			case self::COLON:
				if ( ':' === $c ) {
					$this->state = self::VALUE;
				}
				return '';
			case self::VALUE:
				return $this->start_value( $c );
			case self::TARGET:
				return $this->target( $c );
			case self::SKIP_STRING:
				if ( $this->escape ) {
					$this->escape = false;
				} elseif ( '\\' === $c ) {
					$this->escape = true;
				} elseif ( '"' === $c ) {
					$this->state = self::AFTER_VALUE;
				}
				return '';
			case self::SKIP_NESTED:
				$this->skip_nested( $c );
				return '';
			case self::SKIP_SCALAR:
				if ( ',' === $c ) {
					$this->state = self::KEY_OR_END;
				} elseif ( '}' === $c ) {
					$this->state = self::DONE;
				}
				return '';
			case self::AFTER_VALUE:
				if ( ',' === $c ) {
					$this->state = self::KEY_OR_END;
				} elseif ( '}' === $c ) {
					$this->state = self::DONE;
				}
				return '';
			default:
				return '';
		}
	}

	/**
	 * Handle the first byte of a top-level value.
	 *
	 * @param string $c One byte.
	 * @return string Always empty.
	 */
	private function start_value( string $c ): string {
		if ( ' ' === $c || "\n" === $c || "\r" === $c || "\t" === $c ) {
			return '';
		}
		if ( '"' === $c ) {
			$this->escape = false;
			$this->state  = $this->key_matches() ? self::TARGET : self::SKIP_STRING;
		} elseif ( '{' === $c || '[' === $c ) {
			$this->nest             = 1;
			$this->nested_in_string = false;
			$this->escape           = false;
			$this->state            = self::SKIP_NESTED;
		} else {
			$this->state = self::SKIP_SCALAR;
		}
		return '';
	}

	/**
	 * Whether the key just read is the target field.
	 *
	 * @return bool
	 */
	private function key_matches(): bool {
		if ( $this->key === $this->field ) {
			return true;
		}
		if ( ! str_contains( $this->key, '\\' ) ) {
			return false;
		}
		return json_decode( '"' . $this->key . '"' ) === $this->field;
	}

	/**
	 * Skip one byte of a nested object or array value.
	 *
	 * @param string $c One byte.
	 * @return void
	 */
	private function skip_nested( string $c ): void {
		if ( $this->nested_in_string ) {
			if ( $this->escape ) {
				$this->escape = false;
			} elseif ( '\\' === $c ) {
				$this->escape = true;
			} elseif ( '"' === $c ) {
				$this->nested_in_string = false;
			}
			return;
		}
		if ( '"' === $c ) {
			$this->nested_in_string = true;
		} elseif ( '{' === $c || '[' === $c ) {
			++$this->nest;
		} elseif ( '}' === $c || ']' === $c ) {
			--$this->nest;
			if ( 0 === $this->nest ) {
				$this->state = self::AFTER_VALUE;
			}
		}
	}

	/**
	 * Decode one byte of the target string.
	 *
	 * @param string $c One byte.
	 * @return string Decoded bytes.
	 */
	private function target( string $c ): string {
		if ( null !== $this->unicode ) {
			if ( ! ctype_xdigit( $c ) ) {
				// Malformed escape: drop it and read the byte normally.
				$this->unicode = null;
				return $this->lone_surrogate() . $this->target( $c );
			}
			$this->unicode .= $c;
			if ( strlen( $this->unicode ) < 4 ) {
				return '';
			}
			$code          = (int) hexdec( $this->unicode );
			$this->unicode = null;
			return $this->code_point( $code );
		}

		if ( $this->escape ) {
			$this->escape = false;
			if ( 'u' === $c ) {
				$this->unicode = '';
				return '';
			}
			$map = [
				'n'  => "\n",
				't'  => "\t",
				'r'  => "\r",
				'b'  => "\x08",
				'f'  => "\f",
				'/'  => '/',
				'\\' => '\\',
				'"'  => '"',
			];
			return $this->lone_surrogate() . $this->text( $map[ $c ] ?? $c );
		}

		if ( '\\' === $c ) {
			$this->escape = true;
			return '';
		}
		if ( '"' === $c ) {
			$this->state = self::AFTER_VALUE;
			return $this->lone_surrogate();
		}
		return $this->lone_surrogate() . $this->text( $c );
	}

	/**
	 * Turn a `\uXXXX` code unit into UTF-8, pairing surrogates.
	 *
	 * @param int $code UTF-16 code unit.
	 * @return string UTF-8 bytes.
	 */
	private function code_point( int $code ): string {
		if ( $code >= 0xD800 && $code <= 0xDBFF ) {
			$out                  = $this->lone_surrogate();
			$this->high_surrogate = $code;
			return $out;
		}
		if ( $code >= 0xDC00 && $code <= 0xDFFF ) {
			if ( null === $this->high_surrogate ) {
				return $this->text( "\u{FFFD}" );
			}
			$full                 = 0x10000 + ( ( $this->high_surrogate - 0xD800 ) << 10 ) + ( $code - 0xDC00 );
			$this->high_surrogate = null;
			return $this->text( self::utf8( $full ) );
		}
		return $this->lone_surrogate() . $this->text( self::utf8( $code ) );
	}

	/**
	 * Encode a Unicode code point as UTF-8.
	 *
	 * Done by hand because `mb_chr()` needs the mbstring extension, which
	 * WordPress only polyfills from 7.1.
	 *
	 * @since 2.4.0
	 * @param int $cp Code point (0 to 0x10FFFF, not a surrogate).
	 * @return string UTF-8 bytes.
	 */
	private static function utf8( int $cp ): string {
		if ( $cp < 0x80 ) {
			return chr( $cp );
		}
		if ( $cp < 0x800 ) {
			return chr( 0xC0 | ( $cp >> 6 ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		if ( $cp < 0x10000 ) {
			return chr( 0xE0 | ( $cp >> 12 ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
		}
		return chr( 0xF0 | ( $cp >> 18 ) ) . chr( 0x80 | ( ( $cp >> 12 ) & 0x3F ) ) . chr( 0x80 | ( ( $cp >> 6 ) & 0x3F ) ) . chr( 0x80 | ( $cp & 0x3F ) );
	}

	/**
	 * Replace a high surrogate that got no low half.
	 *
	 * @return string U+FFFD, or empty when none is waiting.
	 */
	private function lone_surrogate(): string {
		if ( null === $this->high_surrogate ) {
			return '';
		}
		$this->high_surrogate = null;
		return $this->text( "\u{FFFD}" );
	}

	/**
	 * Count words in decoded bytes and pass them through.
	 *
	 * @param string $bytes Decoded bytes.
	 * @return string The same bytes.
	 */
	private function text( string $bytes ): string {
		$length = strlen( $bytes );
		for ( $i = 0; $i < $length; $i++ ) {
			$space = ' ' === $bytes[ $i ] || "\n" === $bytes[ $i ] || "\t" === $bytes[ $i ] || "\r" === $bytes[ $i ];
			if ( ! $space && ! $this->in_word ) {
				++$this->words;
			}
			$this->in_word = ! $space;
		}
		return $bytes;
	}

	/**
	 * Return the decoded text up to its last complete UTF-8 character.
	 *
	 * @param string $out Decoded bytes from this feed.
	 * @return string Complete UTF-8.
	 */
	private function release( string $out ): string {
		$all   = $this->pending . $out;
		$total = strlen( $all );
		$cut   = $total;
		$limit = min( 4, $total );
		// Walk back over at most 3 continuation bytes to the last lead byte.
		for ( $back = 1; $back <= $limit; $back++ ) {
			$byte = ord( $all[ $total - $back ] );
			if ( ( $byte & 0xC0 ) === 0x80 ) {
				continue; // Continuation byte.
			}
			if ( $byte >= 0xC0 ) {
				$need = $byte >= 0xF0 ? 4 : ( $byte >= 0xE0 ? 3 : 2 );
				if ( $back < $need ) {
					$cut = $total - $back;
				}
			}
			break;
		}
		$this->pending = substr( $all, $cut );
		return substr( $all, 0, $cut );
	}
}
