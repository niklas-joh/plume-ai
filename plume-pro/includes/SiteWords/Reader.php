<?php
/**
 * The old detail in one stored field.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteWords;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Reads one field as it is stored and says where the old detail stands in it, what the new words
 * would be, and which places the person has to change. It reads nothing from the site itself.
 *
 * @since NEXT_VERSION
 */
final class Reader {

	/**
	 * Core blocks whose words are also kept in the block's own comment => the attributes that hold them.
	 */
	private const COMMENT_WORDS = [
		'core/navigation-link'    => [ 'label', 'url' ],
		'core/navigation-submenu' => [ 'label', 'url' ],
		'core/social-link'        => [ 'url', 'label' ],
		'core/cover'              => [ 'alt' ],
		'core/media-text'         => [ 'mediaAlt' ],
		'core/image'              => [ 'alt' ],
	];

	/**
	 * Blocks whose content WordPress does not let anything rewrite safely.
	 */
	private const CLOSED_BLOCKS = [ 'core/html', 'core/shortcode', 'core/embed', 'core/freeform' ];

	/**
	 * How many fields could not be read.
	 *
	 * @var int
	 */
	public int $unread = 0;

	/**
	 * A reader for one change.
	 *
	 * @since NEXT_VERSION
	 * @param Matcher $matcher What to look for.
	 */
	public function __construct( private Matcher $matcher ) {}

	/**
	 * Places in words that are only listed, one for the first of them that holds the detail.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $texts Words.
	 * @return array<int, array<string, mixed>>
	 */
	public function plain_places( array $texts ): array {
		foreach ( $texts as $text ) {
			$plain = trim( \wp_strip_all_tags( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5 ) ) );
			$hits  = '' === $plain ? [] : $this->matcher->find( $plain );
			if ( [] === $hits ) {
				continue;
			}
			[ $from, $until ] = self::sentence( $plain, $hits );

			return [
				[
					'field'   => '',
					'verdict' => 'person',
					'reason'  => '',
					'parts'   => self::parts( $plain, $from, $until, $hits ),
					'edits'   => [],
					'judge'   => null,
				],
			];
		}

		return [];
	}

	/**
	 * Places in one stored field.
	 *
	 * @since NEXT_VERSION
	 * @param string $field Name of the field.
	 * @param string $raw   As stored.
	 * @param string $form  `html` for block content, `line` for a title or excerpt, `option` for a setting
	 *                      and `plain` for text kept without entities.
	 * @return array<int, array<string, mixed>>
	 */
	public function places( string $field, string $raw, string $form ): array {
		if ( '' === $raw ) {
			return [];
		}
		$read = Text::read( $raw );
		if ( null === $read ) {
			++$this->unread;
			return [];
		}
		$places = [];
		$maps   = false;
		foreach ( $read['segments'] as $id => $segment ) {
			$hits = $this->matcher->find( $segment['plain'] );
			if ( [] !== $hits ) {
				$places[ $id ] = self::text_place( $field, $raw, $form, $segment, $hits );
			}
		}
		$framed = false;
		foreach ( $read['attributes'] as $attribute ) {
			if ( 'src' === $attribute['name'] || 'href' === $attribute['name'] ) {
				$url = Text::decode( $attribute['value'] )['plain'];
				// Its address shows the old one.
				$maps   = $maps || $this->matcher->on_map( $url );
				$framed = $framed || ( 'iframe' === $attribute['tag'] && ( $this->matcher->on_map( $url ) || str_contains( $url, 'map' ) ) );
			}
		}
		foreach ( $read['attributes'] as $attribute ) {
			$id = $attribute['segment'];
			// A framed map's own name moves with the map, so it is not a second thing to do.
			if ( $framed && 'iframe' === $attribute['tag'] && 'title' === $attribute['name'] && Fact::ADDRESS === $this->matcher->kind() ) {
				$maps = $maps || [] !== $this->matcher->find( Text::decode( $attribute['value'] )['plain'] );
				continue;
			}
			if ( 'src' === $attribute['name'] || 'href' === $attribute['name'] ) {
				$url = Text::decode( $attribute['value'] )['plain'];
				if ( 'src' === $attribute['name'] || $this->matcher->on_map( $url ) ) {
					continue;
				}
			}
			$edits = $this->attribute_edits( $attribute, $form );
			if ( [] === $edits['edits'] ) {
				continue;
			}
			$places[ $id ] ??= [
				'field'    => $field,
				'verdict'  => 'change',
				'reason'   => '',
				'parts'    => $edits['parts'],
				'edits'    => [],
				'judge'    => null,
				'block_id' => $attribute['block_id'],
			];
			// A link or a picture's words: fine to change on their own, but never to write again.
			if ( null !== $places[ $id ]['judge'] ) {
				$places[ $id ]['judge']['rewrite'] = false;
			}
			$places[ $id ]['edits'] = array_merge( $places[ $id ]['edits'], $edits['edits'] );
			if ( '' !== $edits['reason'] ) {
				$places[ $id ]['verdict'] = 'person';
				$places[ $id ]['reason']  = $edits['reason'];
			}
		}
		foreach ( $read['comments'] as $comment ) {
			$places = $this->comment_places( $places, $comment, $field );
		}
		// A map or directions for the old address is the person's to move. A frame that shows no sign
		// of whose map it is counts only beside the old address in words.
		if ( ( $maps || ( $framed && [] !== $places ) ) && Fact::ADDRESS === $this->matcher->kind() ) {
			$places['map'] = [
				'field'   => $field,
				'verdict' => 'person',
				'reason'  => 'map',
				'parts'   => [],
				'edits'   => [],
				'judge'   => null,
			];
		}
		foreach ( $places as &$place ) {
			if ( 'person' === $place['verdict'] ) {
				$place['edits'] = [];
				$place['judge'] = null;
			}
			// An old address may be history or another place: the sentence is judged before it is ticked.
			if ( Fact::ADDRESS !== $this->matcher->kind() ) {
				$place['judge'] = null;
			} elseif ( null !== $place['judge'] ) {
				$place['verdict'] = 'unjudged';
			}
			unset( $place['block_id'] );
		}

		return array_values( $places );
	}

	/**
	 * The place for one run of text.
	 *
	 * @param string                           $field   Field.
	 * @param string                           $raw     The field as stored.
	 * @param string                           $form      As for places().
	 * @param array<string, mixed>             $segment Run.
	 * @param array<int, array<string, mixed>> $hits    Hits in it.
	 * @return array<string, mixed>
	 */
	private static function text_place( string $field, string $raw, string $form, array $segment, array $hits ): array {
		$plain            = $segment['plain'];
		[ $from, $until ] = self::sentence( $plain, $hits );
		$reason           = self::closed( $segment );
		$edits            = [];
		foreach ( $hits as $hit ) {
			$range = Text::raw_range( $segment['map'], $hit['at'], $hit['length'] );
			$old   = null === $range ? '' : substr( $raw, $range[0], $range[1] );
			// Part of it in bold or in a link: the tags would be lost.
			if ( null === $range || str_contains( $old, '<' ) ) {
				$reason = '' === $reason ? 'formatting' : $reason;
				continue;
			}
			if ( self::in_shortcode( $plain, $hit['at'] ) ) {
				$reason = 'shortcode';
			}
			$edits[] = [ $range[0], $old, self::written( $hit['new'], $old, $form ) ];
		}

		$judge = null;
		$range = Text::raw_range( $segment['map'], $from, $until - $from );
		if ( '' === $reason && null !== $range ) {
			$sentence = substr( $raw, $range[0], $range[1] );
			$before   = substr( $plain, 0, $from );
			$after    = substr( $plain, $until );
			$judge    = [
				'at'       => $range[0],
				'sentence' => $sentence,
				'before'   => trim(
					'' === trim( $before ) ? '' : substr(
						$before,
						self::sentence(
							$before,
							[
								[
									'at'     => strlen( rtrim( $before ) ) - 1,
									'length' => 1,
								],
							]
						)[0]
					)
				),
				'after'    => trim(
					'' === trim( $after ) ? '' : substr(
						$after,
						0,
						self::sentence(
							$after,
							[
								[
									'at'     => strlen( $after ) - strlen( ltrim( $after ) ),
									'length' => 1,
								],
							]
						)[1]
					)
				),
				// Only a whole sentence, short enough, whose tags open and close inside it.
				'rewrite'  => 'content' === $field && strlen( $sentence ) <= Finder::MAX_SENTENCE && self::balanced( $sentence ),
			];
		}

		return [
			'field'    => $field,
			'verdict'  => '' === $reason ? 'change' : 'person',
			'reason'   => $reason,
			'parts'    => self::parts( $plain, $from, $until, $hits ),
			'edits'    => $edits,
			'judge'    => $judge,
			'block_id' => $segment['block_id'],
		];
	}

	/**
	 * Why a run of text cannot be changed for the person.
	 *
	 * @param array<string, mixed> $run A segment or an attribute.
	 * @return string '' when it can.
	 */
	private static function closed( array $run ): string {
		if ( $run['code'] ) {
			return 'code';
		}
		$block         = $run['block'];
		$inside_closed = [] !== array_intersect( $run['stack'], [ 'core/html', 'core/shortcode', 'core/embed' ] );

		return $inside_closed || in_array( $block, self::CLOSED_BLOCKS, true ) || ( '' !== $block && ! str_starts_with( $block, 'core/' ) ) ? 'block' : '';
	}

	/**
	 * What to change inside one tag attribute.
	 *
	 * @param array<string, mixed> $attribute As Text::read() gives it.
	 * @param string               $form        As for places().
	 * @return array{edits: array<int, array{int, string, string}>, parts: array<int, array<string, string>>, reason: string}
	 */
	private function attribute_edits( array $attribute, string $form ): array {
		$decoded = Text::decode( $attribute['value'], $attribute['at'] );
		$hits    = $this->matcher->find( $decoded['plain'] );
		$edits   = [];
		$reason  = [] === $hits ? '' : self::closed( $attribute );
		// Only a link that calls or writes is changed. A page address with the detail in it is not.
		if ( [] !== $hits && 'href' === $attribute['name'] && 1 !== preg_match( '/^\s*(?:tel|mailto|sms):/i', $decoded['plain'] ) ) {
			$reason = 'link';
		}
		foreach ( $hits as $hit ) {
			$range = Text::raw_range( $decoded['map'], $hit['at'], $hit['length'] );
			if ( null === $range ) {
				$reason = 'formatting';
				continue;
			}
			$old     = substr( $attribute['value'], $range[0] - $attribute['at'], $range[1] );
			$new     = 'href' === $attribute['name'] && 'email' !== $hit['what'] ? (string) preg_replace( '/[\s\x{00A0}]+/u', '', $hit['new'] ) : $hit['new'];
			$edits[] = [ $range[0], $old, 'plain' === $form ? $new : htmlspecialchars( $new, ENT_QUOTES, 'UTF-8', false ) ];
		}

		return [
			'edits'  => $edits,
			'parts'  => [] === $hits ? [] : self::parts( $decoded['plain'], 0, strlen( $decoded['plain'] ), $hits ),
			'reason' => $reason,
		];
	}

	/**
	 * Add what a block keeps in its own comment to the places.
	 *
	 * @param array<int|string, array<string, mixed>> $places  Places so far, by run.
	 * @param array<string, mixed>                    $comment As Text::read() gives it.
	 * @param string                                  $field   Field.
	 * @return array<int|string, array<string, mixed>>
	 */
	private function comment_places( array $places, array $comment, string $field ): array {
		$attributes = json_decode( $comment['json'] );
		if ( ! is_object( $attributes ) ) {
			return $places;
		}
		// Written back exactly as read, or a change would rewrite more than the words.
		$faithful = \serialize_block_attributes( (array) $attributes ) === $comment['json'];
		$names    = self::COMMENT_WORDS[ $comment['block'] ] ?? [];
		$closed   = [] !== array_intersect( $comment['stack'], [ 'core/html', 'core/shortcode' ] ) || ! str_starts_with( $comment['block'], 'core/' );
		$changed  = false;
		$person   = '';
		$shown    = [];
		foreach ( get_object_vars( $attributes ) as $name => $value ) {
			$words = implode( "\n", self::strings( json_decode( (string) \wp_json_encode( $value ), true ) ) );
			$hits  = $this->matcher->find( \wp_strip_all_tags( $words ) );
			if ( [] === $hits ) {
				continue;
			}
			$shown = self::parts( \wp_strip_all_tags( $words ), 0, strlen( \wp_strip_all_tags( $words ) ), $hits );
			if ( $closed || ! $faithful || ! is_string( $value ) || ! in_array( $name, $names, true ) || \wp_strip_all_tags( $value ) !== $value ) {
				$person = 'block';
				continue;
			}
			$link = 'url' === $name;
			if ( $link && 1 !== preg_match( '/^(?:tel|mailto|sms):/i', $value ) ) {
				$person = 'link';
				continue;
			}
			for ( $index = count( $hits ) - 1; $index >= 0; $index-- ) {
				$new   = $link && 'email' !== $hits[ $index ]['what'] ? (string) preg_replace( '/[\s\x{00A0}]+/u', '', $hits[ $index ]['new'] ) : $hits[ $index ]['new'];
				$value = substr_replace( $value, $new, $hits[ $index ]['at'], $hits[ $index ]['length'] );
			}
			$attributes->$name = $value;
			$changed           = true;
		}
		if ( ! $changed && '' === $person ) {
			return $places;
		}

		$run = null;
		foreach ( $places as $id => $place ) {
			if ( ( $place['block_id'] ?? null ) === $comment['block_id'] ) {
				$run = $id;
				break;
			}
		}
		if ( null === $run ) {
			$run            = 'c' . $comment['block_id'];
			$places[ $run ] = [
				'field'    => $field,
				'verdict'  => 'change',
				'reason'   => '',
				'parts'    => $shown,
				'edits'    => [],
				'judge'    => null,
				'block_id' => $comment['block_id'],
			];
		}
		if ( null !== $places[ $run ]['judge'] ) {
			$places[ $run ]['judge']['rewrite'] = false;
		}
		if ( '' !== $person ) {
			$places[ $run ]['verdict'] = 'person';
			$places[ $run ]['reason']  = $person;
		} elseif ( $changed ) {
			$places[ $run ]['edits'][] = [ $comment['at'], $comment['json'], \serialize_block_attributes( (array) $attributes ) ];
		}

		return $places;
	}

	/**
	 * The new words as they are stored in place of the old ones.
	 *
	 * @param string $words Plain words.
	 * @param string $old What they replace, as stored.
	 * @param string $form  As for places().
	 * @return string
	 */
	private static function written( string $words, string $old, string $form ): string {
		if ( 'plain' === $form ) {
			return $words;
		}
		if ( 'option' === $form ) {
			$words = \esc_html( $words );
		} elseif ( 'html' === $form || str_contains( $old, '&amp;' ) ) {
			$words = htmlspecialchars( $words, ENT_NOQUOTES, 'UTF-8' );
		}

		return str_contains( $old, '&nbsp;' ) ? str_replace( "\u{00A0}", '&nbsp;', $words ) : $words;
	}

	/**
	 * The sentence, or sentences, the hits stand in.
	 *
	 * @param string                           $plain Run of text.
	 * @param array<int, array<string, mixed>> $hits  Hits, in order.
	 * @return array{int, int} Where it starts and ends, without the space around it.
	 */
	private static function sentence( string $plain, array $hits ): array {
		$first = $hits[0]['at'];
		$last  = $hits[ count( $hits ) - 1 ]['at'] + $hits[ count( $hits ) - 1 ]['length'];
		$from  = 0;
		$until = strlen( $plain );
		// A full stop before a capital, or a new line. "Mill Ln. Then" is read as two, which only shortens what is shown.
		preg_match_all( '/(?<=[.!?])[\s\x{00A0}]+(?=[\p{Lu}0-9“"‘\'])|\n+/u', $plain, $breaks, PREG_OFFSET_CAPTURE );
		foreach ( $breaks[0] as [ $break, $at ] ) {
			if ( $at + strlen( $break ) <= $first ) {
				$from = $at + strlen( $break );
			} elseif ( $at >= $last ) {
				$until = $at;
				break;
			}
		}
		$piece = substr( $plain, $from, $until - $from );
		$from += strlen( $piece ) - strlen( ltrim( $piece ) );
		$until = $from + strlen( rtrim( ltrim( $piece ) ) );

		return [ $from, max( $from, $until ) ];
	}

	/**
	 * A sentence to show, with each old word and its new one.
	 *
	 * @param string                           $plain Run of text.
	 * @param int                              $from  Sentence start.
	 * @param int                              $until Sentence end.
	 * @param array<int, array<string, mixed>> $hits  Hits, in order.
	 * @return array<int, array<string, string>>
	 */
	private static function parts( string $plain, int $from, int $until, array $hits ): array {
		$parts = [];
		$at    = $from;
		foreach ( $hits as $hit ) {
			if ( $hit['at'] < $at || $hit['at'] >= $until ) {
				continue;
			}
			$parts[] = [ 't' => substr( $plain, $at, $hit['at'] - $at ) ];
			$parts[] = [
				'o' => substr( $plain, $hit['at'], $hit['length'] ),
				'n' => $hit['new'],
			];
			$at      = $hit['at'] + $hit['length'];
		}
		$parts[] = [ 't' => substr( $plain, $at, max( 0, $until - $at ) ) ];

		// Long runs keep what is around the change.
		$ends = [ 0, count( $parts ) - 1 ];
		foreach ( $ends as $end ) {
			$text = $parts[ $end ]['t'];
			if ( mb_strlen( $text ) > 90 ) {
				$parts[ $end ]['t'] = 0 === $end ? '…' . mb_substr( $text, -80 ) : mb_substr( $text, 0, 80 ) . '…';
			}
		}

		return array_values( array_filter( $parts, static fn( array $part ): bool => '' !== ( $part['t'] ?? 'x' ) ) );
	}

	/**
	 * Whether a position is inside a shortcode's brackets.
	 *
	 * @param string $plain Run of text.
	 * @param int    $at    Position.
	 * @return bool
	 */
	private static function in_shortcode( string $plain, int $at ): bool {
		$before = substr( $plain, 0, $at );
		$open   = strrpos( $before, '[' );

		return false !== $open && false === strpos( $before, ']', $open ) && 1 === preg_match( '/^\[[A-Za-z_]/', substr( $before, $open ) );
	}

	/**
	 * Whether every tag in a piece of HTML opens and closes inside it.
	 *
	 * @param string $html Piece.
	 * @return bool
	 */
	private static function balanced( string $html ): bool {
		preg_match_all( '~<(/?)([A-Za-z][A-Za-z0-9]*)[^>]*?(/?)>~', $html, $tags, PREG_SET_ORDER );
		$open = [];
		foreach ( $tags as $tag ) {
			$name = strtolower( $tag[2] );
			if ( '/' === $tag[3] || in_array( $name, [ 'br', 'img', 'hr', 'wbr' ], true ) ) {
				continue;
			}
			if ( '' === $tag[1] ) {
				$open[] = $name;
			} elseif ( array_pop( $open ) !== $name ) {
				return false;
			}
		}

		return [] === $open && ! str_contains( $html, '<!--' );
	}

	/**
	 * Every string anywhere inside a value.
	 *
	 * @since NEXT_VERSION
	 * @param mixed $value Value.
	 * @return string[]
	 */
	public static function strings( mixed $value ): array {
		if ( is_string( $value ) ) {
			return [ $value ];
		}
		$out = [];
		foreach ( is_array( $value ) ? $value : ( is_object( $value ) ? get_object_vars( $value ) : [] ) as $inner ) {
			$out = array_merge( $out, self::strings( $inner ) );
		}

		return $out;
	}
}
