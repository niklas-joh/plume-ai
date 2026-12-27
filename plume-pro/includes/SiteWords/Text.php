<?php
/**
 * The words in a piece of saved content, and where each of them is.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits saved content into runs of readable text, tag attributes and block comments, keeping the
 * position in the stored string of every character, so that a change can replace exactly what was
 * read and nothing else.
 *
 * A map is a list of `[plain at, plain length, raw at, raw length, atomic]`. An atomic chunk, such
 * as an entity, can only be replaced as a whole.
 *
 * @since NEXT_VERSION
 */
final class Text {

	/**
	 * Tags that end a run of text.
	 */
	private const BLOCK_TAGS = 'p|div|li|ul|ol|h[1-6]|table|tbody|thead|tfoot|tr|td|th|caption|blockquote|figure|figcaption|section|article|header|footer|nav|aside|main|pre|form|hr|dl|dt|dd|address|details|summary|iframe';

	/**
	 * Tags whose content is not words to change.
	 */
	private const CODE_TAGS = [ 'code', 'pre', 'script', 'style', 'textarea' ];

	/**
	 * Attributes that hold words or addresses a person sees or follows.
	 */
	private const ATTRIBUTES = [ 'href', 'alt', 'title', 'aria-label', 'src', 'content', 'value', 'placeholder' ];

	/**
	 * A block comment, as WordPress reads one.
	 */
	private const BLOCK_COMMENT = '/^<!--\s+(?P<closer>\/)?wp:(?P<namespace>[a-z][a-z0-9_-]*\/)?(?P<name>[a-z][a-z0-9_-]*)\s+(?P<attrs>{(?:(?:[^}]+|}+(?=})|(?!}\s+\/?-->).)*+)?}\s+)?(?P<void>\/)?-->$/s';

	/**
	 * Read saved content.
	 *
	 * @since NEXT_VERSION
	 * @param string $raw As stored.
	 * @return array{segments: array<int, array<string, mixed>>, attributes: array<int, array<string, mixed>>, comments: array<int, array<string, mixed>>}|null
	 *         Null when it cannot be read, which is never the same as holding nothing.
	 */
	public static function read( string $raw ): ?array {
		if ( 1 !== preg_match( '//u', $raw ) ) {
			return null;
		}
		$found = preg_match_all( '~<!--.*?-->|<[A-Za-z/!](?:[^<>"\']|"[^"]*"|\'[^\']*\')*+>~s', $raw, $tokens, PREG_OFFSET_CAPTURE );
		if ( false === $found ) {
			return null;
		}

		$state = [
			'segments'   => [],
			'attributes' => [],
			'comments'   => [],
			'blocks'     => [],
			'code'       => 0,
			'count'      => 0,
			'open'       => null,
			'next'       => 0,
		];
		$at    = 0;
		foreach ( $tokens[0] as [ $token, $offset ] ) {
			self::text( $state, substr( $raw, $at, $offset - $at ), $at );
			$at = $offset + strlen( $token );

			if ( str_starts_with( $token, '<!--' ) ) {
				self::comment( $state, $token, $offset );
				continue;
			}
			self::tag( $state, $token, $offset );
		}
		self::text( $state, substr( $raw, $at ), $at );
		self::close( $state );
		if ( PREG_NO_ERROR !== preg_last_error() ) {
			return null;
		}

		return [
			'segments'   => $state['segments'],
			'attributes' => $state['attributes'],
			'comments'   => $state['comments'],
		];
	}

	/**
	 * Decode a piece of stored text.
	 *
	 * @since NEXT_VERSION
	 * @param string $raw  Text or an attribute's value, as stored.
	 * @param int    $base Where it starts in the whole string.
	 * @return array{plain: string, map: array<int, array{int, int, int, int, bool}>}
	 */
	public static function decode( string $raw, int $base = 0 ): array {
		$plain = '';
		$map   = [];
		$parts = preg_split( '/(&(?:#\d+|#[xX][0-9a-fA-F]+|[A-Za-z][A-Za-z0-9]*);)/', $raw, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_OFFSET_CAPTURE );
		foreach ( (array) $parts as $index => $part ) {
			[ $piece, $offset ] = $part;
			if ( '' === $piece ) {
				continue;
			}
			$atomic = false;
			$words  = $piece;
			if ( 1 === $index % 2 ) {
				$words  = html_entity_decode( $piece, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
				$atomic = $words !== $piece;
			}
			$map[]  = [ strlen( $plain ), strlen( $words ), $base + $offset, strlen( $piece ), $atomic ];
			$plain .= $words;
		}

		return [
			'plain' => $plain,
			'map'   => $map,
		];
	}

	/**
	 * Where a piece of the plain text is stored.
	 *
	 * @since NEXT_VERSION
	 * @param array<int, array{int, int, int, int, bool}> $map    From decode() or a segment.
	 * @param int                                         $at     Start in the plain text.
	 * @param int                                         $length Length in the plain text.
	 * @return array{int, int}|null Start and length in the stored string. Null when it cuts an entity.
	 */
	public static function raw_range( array $map, int $at, int $length ): ?array {
		$end   = $at + $length;
		$from  = null;
		$until = null;
		foreach ( $map as [ $plain_at, $plain_length, $raw_at, $raw_length, $atomic ] ) {
			if ( null === $from && $at >= $plain_at && $at < $plain_at + $plain_length ) {
				if ( $atomic && $at !== $plain_at ) {
					return null;
				}
				$from = $atomic ? $raw_at : $raw_at + ( $at - $plain_at );
			}
			if ( $end > $plain_at && $end <= $plain_at + $plain_length ) {
				if ( $atomic && $end !== $plain_at + $plain_length ) {
					return null;
				}
				$until = $atomic ? $raw_at + $raw_length : $raw_at + ( $end - $plain_at );
				break;
			}
		}

		return null === $from || null === $until || $until < $from ? null : [ $from, $until - $from ];
	}

	/**
	 * Take in the text between two tokens.
	 *
	 * @param array<string, mixed> $state Reading state.
	 * @param string               $raw   Text.
	 * @param int                  $base  Where it starts.
	 * @return void
	 */
	private static function text( array &$state, string $raw, int $base ): void {
		if ( '' === $raw || ( null === $state['open'] && '' === trim( $raw ) ) ) {
			return;
		}
		self::open( $state );
		$decoded = self::decode( $raw, $base );
		$shift   = strlen( $state['open']['plain'] );
		foreach ( $decoded['map'] as [ $plain_at, $plain_length, $raw_at, $raw_length, $atomic ] ) {
			$state['open']['map'][] = [ $plain_at + $shift, $plain_length, $raw_at, $raw_length, $atomic ];
		}
		$state['open']['plain'] .= $decoded['plain'];
	}

	/**
	 * Start a segment if none is open.
	 *
	 * @param array<string, mixed> $state Reading state.
	 * @return void
	 */
	private static function open( array &$state ): void {
		if ( null !== $state['open'] ) {
			return;
		}
		$block         = end( $state['blocks'] );
		$state['open'] = [
			'id'       => $state['next'],
			'block'    => false === $block ? '' : $block['name'],
			'block_id' => false === $block ? -1 : $block['id'],
			'stack'    => array_column( $state['blocks'], 'name' ),
			'code'     => $state['code'] > 0,
			'plain'    => '',
			'map'      => [],
		];
	}

	/**
	 * End the open segment, keeping it if it has words.
	 *
	 * @param array<string, mixed> $state Reading state.
	 * @return void
	 */
	private static function close( array &$state ): void {
		if ( null === $state['open'] ) {
			return;
		}
		if ( '' !== trim( $state['open']['plain'] ) ) {
			$state['segments'][ $state['open']['id'] ] = $state['open'];
		}
		$state['open'] = null;
		++$state['next'];
	}

	/**
	 * Take in a comment.
	 *
	 * @param array<string, mixed> $state  Reading state.
	 * @param string               $token  Comment.
	 * @param int                  $offset Where it starts.
	 * @return void
	 */
	private static function comment( array &$state, string $token, int $offset ): void {
		if ( 1 !== preg_match( self::BLOCK_COMMENT, $token, $match, PREG_OFFSET_CAPTURE ) ) {
			return;
		}
		self::close( $state );
		$namespace = (string) $match['namespace'][0];
		$name      = ( '' === $namespace ? 'core/' : $namespace ) . $match['name'][0];
		if ( '/' === $match['closer'][0] ) {
			array_pop( $state['blocks'] );
			return;
		}

		$block = [
			'name' => $name,
			'id'   => $state['count']++,
		];
		$json  = rtrim( (string) ( $match['attrs'][0] ?? '' ) );
		if ( '' !== $json ) {
			$state['comments'][] = [
				'block'    => $name,
				'block_id' => $block['id'],
				'stack'    => array_merge( array_column( $state['blocks'], 'name' ), [ $name ] ),
				'json'     => $json,
				'at'       => $offset + $match['attrs'][1],
			];
		}
		if ( '/' !== ( $match['void'][0] ?? '' ) ) {
			$state['blocks'][] = $block;
		}
	}

	/**
	 * Take in a tag.
	 *
	 * @param array<string, mixed> $state  Reading state.
	 * @param string               $token  Tag.
	 * @param int                  $offset Where it starts.
	 * @return void
	 */
	private static function tag( array &$state, string $token, int $offset ): void {
		if ( 1 !== preg_match( '~^<(/?)([A-Za-z][A-Za-z0-9:-]*)~', $token, $match ) ) {
			return;
		}
		$closing = '/' === $match[1];
		$name    = strtolower( $match[2] );
		if ( 'br' === $name ) {
			if ( null !== $state['open'] ) {
				$state['open']['map'][]  = [ strlen( $state['open']['plain'] ), 1, $offset, strlen( $token ), true ];
				$state['open']['plain'] .= "\n";
			}
			return;
		}
		$ends = 1 === preg_match( '~^(?:' . self::BLOCK_TAGS . ')$~', $name );
		if ( $ends ) {
			self::close( $state );
		}
		if ( in_array( $name, self::CODE_TAGS, true ) ) {
			// What is inside is its own run, marked as code.
			self::close( $state );
			$state['code'] = max( 0, $state['code'] + ( $closing ? -1 : 1 ) );
		}
		if ( $closing ) {
			return;
		}

		$rest = strlen( $match[0] );
		preg_match_all( '~([^\s"\'<>/=]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>]+)))?~', $token, $attributes, PREG_OFFSET_CAPTURE | PREG_SET_ORDER, $rest );
		$block = end( $state['blocks'] );
		foreach ( $attributes as $attribute ) {
			$key = strtolower( $attribute[1][0] );
			if ( ! in_array( $key, self::ATTRIBUTES, true ) ) {
				continue;
			}
			foreach ( [ 2, 3, 4 ] as $group ) {
				if ( isset( $attribute[ $group ] ) && $attribute[ $group ][1] >= 0 && '' !== $attribute[ $group ][0] ) {
					$state['attributes'][] = [
						'name'     => $key,
						'tag'      => $name,
						'value'    => $attribute[ $group ][0],
						'at'       => $offset + $attribute[ $group ][1],
						// The run of text this tag stands in, or the next one.
						'segment'  => $state['open']['id'] ?? $state['next'],
						'block'    => false === $block ? '' : $block['name'],
						'block_id' => false === $block ? -1 : $block['id'],
						'stack'    => array_column( $state['blocks'], 'name' ),
						'code'     => $state['code'] > 0,
					];
					break;
				}
			}
		}
	}
}
