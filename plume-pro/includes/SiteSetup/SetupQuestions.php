<?php
/**
 * The questions about a new site.
 *
 * @package Plume\Pro
 */

declare( strict_types=1 );

namespace Plume\Pro\SiteSetup;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * The fixed set of questions, their choices and what each answer does. The AI only picks which of
 * them fit, by ID. It never writes a question, a reason or a choice.
 *
 * An answer's rule may add a page of a kind, drop one, or do neither.
 *
 * @since NEXT_VERSION
 */
final class SetupQuestions {

	/**
	 * How people reach the business. Always asked, always last, never offered to the AI.
	 *
	 * @since NEXT_VERSION
	 */
	public const REACH = 'reach';

	/**
	 * Asked when the AI gives no usable pick.
	 *
	 * @since NEXT_VERSION
	 */
	public const STANDARD = [ 'offer', 'first_step', 'prices' ];

	/**
	 * Most characters in one box.
	 *
	 * @since NEXT_VERSION
	 */
	public const BOX_LIMIT = 600;

	/**
	 * Every question, without the one about how people reach the business.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array<string, mixed>> ID => `fits` (when to pick it, for the AI only), `ask`,
	 *         `why` ('' where the question says it all), then either `choices` (ID => label) with
	 *         `rules` (choice => [ 'add'|'drop', kind ]), or `example` with `short` (its name beside an
	 *         answer found on the site) and `adds` (a kind, or '').
	 */
	public static function all(): array {
		$yes_no = [
			'yes' => \__( 'Yes', 'plume-pro' ),
			'no'  => \__( 'No', 'plume-pro' ),
		];

		return [
			'offer'      => self::box( 'Most businesses and organisations.', \__( 'What can people buy, book or ask for?', 'plume-pro' ), \__( 'This is the heart of your pages.', 'plume-pro' ), \__( 'Bread, cakes and coffee to take away', 'plume-pro' ), \__( 'What you offer', 'plume-pro' ) ),
			'first_step' => self::choice(
				'Most sites that want visitors to act.',
				\__( 'What should visitors do first?', 'plume-pro' ),
				\__( 'Your main buttons will ask for this.', 'plume-pro' ),
				[
					'call'  => \__( 'Call or write to us', 'plume-pro' ),
					'book'  => \__( 'Book a time', 'plume-pro' ),
					'buy'   => \__( 'Buy something', 'plume-pro' ),
					'visit' => \__( 'Come by', 'plume-pro' ),
				]
			),
			'prices'     => self::choice(
				'Services or goods with prices a visitor would ask about.',
				\__( 'Would you like prices on the site?', 'plume-pro' ),
				\__( 'Prices are never made up for you.', 'plume-pro' ),
				[
					'fill'    => \__( 'Yes, I will fill them in', 'plume-pro' ),
					'depends' => \__( 'Only say what they depend on', 'plume-pro' ),
					'none'    => \__( 'No prices', 'plume-pro' ),
				],
				[
					'fill'    => [ 'add', 'prices' ],
					'depends' => [ 'drop', 'prices' ],
					'none'    => [ 'drop', 'prices' ],
				]
			),
			'area'       => self::box( 'Work done where the customer is, or for a local area.', \__( 'Which area do you cover?', 'plume-pro' ), \__( 'People look for someone near them.', 'plume-pro' ), \__( 'Bristol and up to 30 miles around', 'plume-pro' ), \__( 'Area', 'plume-pro' ) ),
			'story'      => self::box( 'A business or group with a history worth telling.', \__( 'How did it start?', 'plume-pro' ), \__( 'A short story builds trust.', 'plume-pro' ), \__( 'My grandmother opened the shop in a spare room', 'plume-pro' ), \__( 'How it started', 'plume-pro' ), 'about' ),
			'people'     => self::box( 'Visitors meet particular people, as at a clinic or a small firm.', \__( 'Who will people meet?', 'plume-pro' ), \__( 'People like to know who they are dealing with.', 'plume-pro' ), \__( 'Sam, who has been a gardener for twelve years', 'plume-pro' ), \__( 'People', 'plume-pro' ), 'about' ),
			'customers'  => self::choice(
				'Services that could be for households or for firms.',
				\__( 'Who do you work for?', 'plume-pro' ),
				\__( 'The words change to suit them.', 'plume-pro' ),
				[
					'private'   => \__( 'Private people', 'plume-pro' ),
					'companies' => \__( 'Companies', 'plume-pro' ),
					'both'      => \__( 'Both', 'plume-pro' ),
				]
			),
			'booking'    => self::choice(
				'Appointments, as at a salon, clinic or studio. Not for restaurants.',
				\__( 'How do people book a time with you?', 'plume-pro' ),
				'',
				[
					'phone' => \__( 'By phone', 'plume-pro' ),
					'email' => \__( 'By email', 'plume-pro' ),
					'page'  => \__( 'Through a page I have', 'plume-pro' ),
					'none'  => \__( 'No booking', 'plume-pro' ),
				]
			),
			'table'      => self::choice(
				'Restaurants, cafes and bars.',
				\__( 'Do people book a table?', 'plume-pro' ),
				'',
				[
					'phone'  => \__( 'By phone', 'plume-pro' ),
					'online' => \__( 'Online', 'plume-pro' ),
					'visit'  => \__( 'They just come by', 'plume-pro' ),
				]
			),
			'food_menu'  => self::choice(
				'Places that serve food or drink.',
				\__( 'Do you want to show your menu?', 'plume-pro' ),
				'',
				$yes_no,
				[
					'yes' => [ 'add', 'menu' ],
					'no'  => [ 'drop', 'menu' ],
				]
			),
			'delivery'   => self::choice(
				'Shops and makers that sell goods.',
				\__( 'How do people get what they buy?', 'plume-pro' ),
				'',
				[
					'pickup'  => \__( 'They pick it up', 'plume-pro' ),
					'deliver' => \__( 'We deliver', 'plume-pro' ),
					'both'    => \__( 'Both', 'plume-pro' ),
				]
			),
			'work'       => self::choice(
				'Trades and creative work that can be shown.',
				\__( 'Would you like to show work you have done?', 'plume-pro' ),
				\__( 'You add the pictures yourself.', 'plume-pro' ),
				$yes_no,
				[
					'yes' => [ 'add', 'work' ],
					'no'  => [ 'drop', 'work' ],
				]
			),
			'courses'    => self::box( 'Teaching, classes or training.', \__( 'What do you teach, and to whom?', 'plume-pro' ), '', \__( 'Piano lessons for children and adults', 'plume-pro' ), \__( 'Courses', 'plume-pro' ), 'courses' ),
			'rooms'      => self::box( 'Places where people stay, or rooms and spaces to rent.', \__( 'What can people stay in or rent?', 'plume-pro' ), '', \__( 'Three double rooms and a meeting room', 'plume-pro' ), \__( 'Rooms', 'plume-pro' ), 'rooms' ),
			'events'     => self::box( 'Groups, venues and businesses with events or set times.', \__( 'Do you have events or set times?', 'plume-pro' ), '', \__( 'Choir practice every Tuesday at seven', 'plume-pro' ), \__( 'Events', 'plume-pro' ), 'events' ),
			'join'       => self::box( 'Clubs, societies and associations with members.', \__( 'How do people join?', 'plume-pro' ), '', \__( 'Come to a session, then fill in a form', 'plume-pro' ), \__( 'How to join', 'plume-pro' ), 'join' ),
			'support'    => self::box( 'Charities and projects that accept help or gifts.', \__( 'How can people help you?', 'plume-pro' ), '', \__( 'Give money, or help on a Saturday', 'plume-pro' ), \__( 'How to help', 'plume-pro' ), 'support' ),
			'common'     => self::box( 'Businesses that hear the same questions often.', \__( 'What do people ask you most often?', 'plume-pro' ), \__( 'Answering here saves you both time.', 'plume-pro' ), \__( 'Is there parking? Do you come at weekends?', 'plume-pro' ), \__( 'Common questions', 'plume-pro' ), 'questions' ),
		];
	}

	/**
	 * The IDs the AI may pick from.
	 *
	 * @since NEXT_VERSION
	 * @return string[]
	 */
	public static function ids(): array {
		return array_keys( self::all() );
	}

	/**
	 * The boxes of the last question.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, string> Field => label.
	 */
	public static function reach_fields(): array {
		return [
			'email'   => \__( 'Email', 'plume-pro' ),
			'phone'   => \__( 'Phone', 'plume-pro' ),
			'address' => \__( 'Address', 'plume-pro' ),
			'hours'   => \__( 'Opening hours', 'plume-pro' ),
		];
	}

	/**
	 * The questions of a set-up, as the screen shows them.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $asked IDs picked for this site.
	 * @param bool     $reach Whether to ask how people reach the business. Not of a site that was
	 *                        read, where the contact details are shown with what was found.
	 * @return array<int, array<string, mixed>> Each `id`, `ask`, `why`, `type` (`choice`, `box` or `boxes`),
	 *         then `choices` as `{id, label}` pairs, `example`, or `fields` as `{id, label}` pairs.
	 *         The question about how people reach the business comes last.
	 */
	public static function for_screen( array $asked, bool $reach = true ): array {
		$all   = self::all();
		$shown = [];
		foreach ( $asked as $id ) {
			if ( ! isset( $all[ $id ] ) ) {
				continue;
			}
			$question = [
				'id'  => $id,
				'ask' => $all[ $id ]['ask'],
				'why' => $all[ $id ]['why'],
			];
			$shown[]  = isset( $all[ $id ]['choices'] )
				? $question + [
					'type'    => 'choice',
					'choices' => self::pairs( $all[ $id ]['choices'] ),
				]
				: $question + [
					'type'    => 'box',
					'example' => $all[ $id ]['example'],
				];
		}
		if ( $reach ) {
			$shown[] = [
				'id'     => self::REACH,
				'ask'    => \__( 'How do people reach you?', 'plume-pro' ),
				'why'    => \__( 'Only what you type here goes on your pages.', 'plume-pro' ),
				'type'   => 'boxes',
				'fields' => self::pairs( self::reach_fields() ),
			];
		}

		return $shown;
	}

	/**
	 * Add new answers to the ones given before. An empty box, or a choice that is not there, takes
	 * the answer away, which is what Skip does.
	 *
	 * @since NEXT_VERSION
	 * @param string[]             $asked   IDs picked for this site.
	 * @param array<string, mixed> $answers Answers so far.
	 * @param array<mixed>         $sent    ID => choice ID or text, and `reach` => field => text.
	 * @return array<string, array{value: mixed, typed: bool}> A question not asked here is ignored. `reach`
	 *         stays once sent, even empty, because it says that the last question has been passed.
	 */
	public static function answer( array $asked, array $answers, array $sent ): array {
		$all = self::all();
		foreach ( $sent as $id => $value ) {
			if ( self::REACH === $id ) {
				$fields = [];
				foreach ( array_keys( self::reach_fields() ) as $field ) {
					$text = self::text( \is_array( $value ) ? ( $value[ $field ] ?? '' ) : '' );
					if ( '' !== $text ) {
						$fields[ $field ] = $text;
					}
				}
				$answers[ $id ] = [
					'value' => $fields,
					'typed' => true,
				];
				continue;
			}
			if ( ! \in_array( $id, $asked, true ) || ! isset( $all[ $id ] ) ) {
				continue;
			}
			$typed = ! isset( $all[ $id ]['choices'] );
			if ( $typed ) {
				$value = self::text( $value );
			} else {
				$value = \is_string( $value ) && isset( $all[ $id ]['choices'][ $value ] ) ? $value : '';
			}
			if ( '' === $value ) {
				unset( $answers[ $id ] );
				continue;
			}
			$answers[ $id ] = [
				'value' => $value,
				'typed' => $typed,
			];
		}

		return $answers;
	}

	/**
	 * The answers the AI says it found on the site, cut down to those that stand there.
	 *
	 * Only a question answered in a box, or a contact field, can be found. The words must stand on
	 * the page named, and so must every email address, phone number and web address in them.
	 *
	 * @since NEXT_VERSION
	 * @param array<mixed>       $sent  Each `id`, `words` and `page`, as the AI sent them.
	 * @param array<int, string> $pages Page number => the page's words.
	 * @return array<string, array{value: string, page: int}> The first that holds for each ID.
	 */
	public static function found( array $sent, array $pages ): array {
		$all   = self::all();
		$reach = self::reach_fields();
		$found = [];
		foreach ( $sent as $one ) {
			$id   = \is_array( $one ) ? ( $one['id'] ?? null ) : null;
			$page = \is_array( $one ) ? ( $one['page'] ?? null ) : null;
			if ( ! \is_string( $id ) || isset( $found[ $id ] ) || ! \is_int( $page ) || ! isset( $pages[ $page ] )
				|| ! ( isset( $reach[ $id ] ) || ( isset( $all[ $id ] ) && ! isset( $all[ $id ]['choices'] ) ) )
			) {
				continue;
			}
			$value = trim( self::text( $one['words'] ?? '' ) );
			// "Ana at example.com" is no email address, and words are no phone number.
			if ( '' === $value
				|| ( 'email' === $id && ! \is_email( $value ) )
				|| ( 'phone' === $id && 1 !== preg_match( '/^(?=(?:\D*\d){5})[\p{Nd}+()\s.\-\/]+$/u', $value ) )
				|| ! self::stands_in( $value, $pages[ $page ] )
			) {
				continue;
			}
			$found[ $id ] = [
				'value' => $value,
				'page'  => $page,
			];
		}

		return $found;
	}

	/**
	 * The questions still worth asking after a reading. What the site offers is asked first where
	 * no page said it.
	 *
	 * @since NEXT_VERSION
	 * @param string[] $picked   IDs the AI picked.
	 * @param string[] $answered Tapped questions the pages settle.
	 * @param string[] $found    IDs an answer was found for.
	 * @return string[] At most SitePlan::MAX_QUESTIONS.
	 */
	public static function left_to_ask( array $picked, array $answered, array $found ): array {
		if ( ! \in_array( 'offer', $found, true ) ) {
			array_unshift( $picked, 'offer' );
		}

		return \array_slice( array_values( array_diff( array_unique( $picked ), $answered, $found ) ), 0, SitePlan::MAX_QUESTIONS );
	}

	/**
	 * What the answers do to the list of pages.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array{value: mixed, typed: bool}> $answers Answers.
	 * @return array{add: string[], drop: string[]} Kinds of page.
	 */
	public static function effects( array $answers ): array {
		$all     = self::all();
		$effects = [
			'add'  => [],
			'drop' => [],
		];
		foreach ( $answers as $id => $answer ) {
			$question = $all[ $id ] ?? [];
			if ( ! empty( $question['adds'] ) ) {
				$effects['add'][] = $question['adds'];
			}
			$rule = \is_string( $answer['value'] ) ? ( $question['rules'][ $answer['value'] ] ?? null ) : null;
			if ( null !== $rule ) {
				$effects[ $rule[0] ][] = $rule[1];
			}
		}

		return array_map( static fn( array $kinds ): array => array_values( array_unique( $kinds ) ), $effects );
	}

	/**
	 * Every answer with the question it belongs to, for the writer.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array{value: mixed, typed: bool}> $answers Answers.
	 * @return array<int, array{question: string, answer: string}>
	 */
	public static function said( array $answers ): array {
		$all  = self::all();
		$said = [];
		foreach ( $answers as $id => $answer ) {
			if ( self::REACH === $id ) {
				foreach ( (array) $answer['value'] as $field => $text ) {
					$said[] = [
						'question' => self::reach_fields()[ $field ],
						'answer'   => $text,
					];
				}
				continue;
			}
			if ( isset( $all[ $id ] ) ) {
				$said[] = [
					'question' => $all[ $id ]['ask'],
					'answer'   => $all[ $id ]['choices'][ $answer['value'] ] ?? (string) $answer['value'],
				];
			}
		}

		return $said;
	}

	/**
	 * What the person typed in the boxes. Tapped choices are not theirs word for word.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array{value: mixed, typed: bool}> $answers Answers.
	 * @return string[]
	 */
	public static function typed( array $answers ): array {
		$typed = [];
		foreach ( $answers as $answer ) {
			if ( $answer['typed'] ) {
				$typed = array_merge( $typed, array_values( (array) $answer['value'] ) );
			}
		}

		return $typed;
	}

	/**
	 * The contact details the person was asked for and did not give. All of them when the question
	 * was skipped.
	 *
	 * @since NEXT_VERSION
	 * @param array<string, array{value: mixed, typed: bool}> $answers Answers.
	 * @return string[] Names, as the boxes are labelled.
	 */
	public static function left_out( array $answers ): array {
		return array_values( array_diff_key( self::reach_fields(), (array) ( $answers[ self::REACH ]['value'] ?? [] ) ) );
	}

	/**
	 * The kinds of page, each with what a page added by a rule is called and for.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{title: string, purpose: string}> `other` has neither.
	 */
	public static function kinds(): array {
		$kind = static fn( string $title, string $purpose ): array => [
			'title'   => $title,
			'purpose' => $purpose,
		];

		return [
			'home'      => $kind( \__( 'Home', 'plume-pro' ), \__( 'Say what you do and lead visitors on.', 'plume-pro' ) ),
			'about'     => $kind( \__( 'About', 'plume-pro' ), \__( 'Who you are and why people can trust you.', 'plume-pro' ) ),
			'services'  => $kind( \__( 'Services', 'plume-pro' ), \__( 'What you do for people.', 'plume-pro' ) ),
			'prices'    => $kind( \__( 'Prices', 'plume-pro' ), \__( 'What things cost.', 'plume-pro' ) ),
			'menu'      => $kind( \__( 'Menu', 'plume-pro' ), \__( 'What you serve.', 'plume-pro' ) ),
			'work'      => $kind( \__( 'Our work', 'plume-pro' ), \__( 'Examples of work you have done.', 'plume-pro' ) ),
			'courses'   => $kind( \__( 'Courses', 'plume-pro' ), \__( 'What you teach and to whom.', 'plume-pro' ) ),
			'rooms'     => $kind( \__( 'Rooms', 'plume-pro' ), \__( 'What people can stay in or rent.', 'plume-pro' ) ),
			'events'    => $kind( \__( 'Events', 'plume-pro' ), \__( 'What is on, and when.', 'plume-pro' ) ),
			'join'      => $kind( \__( 'Join us', 'plume-pro' ), \__( 'How to become a member.', 'plume-pro' ) ),
			'support'   => $kind( \__( 'Support us', 'plume-pro' ), \__( 'How people can help.', 'plume-pro' ) ),
			'questions' => $kind( \__( 'Questions', 'plume-pro' ), \__( 'Answers to what people often ask.', 'plume-pro' ) ),
			'contact'   => $kind( \__( 'Contact', 'plume-pro' ), \__( 'How to reach you.', 'plume-pro' ) ),
			'other'     => $kind( '', '' ),
		];
	}

	/**
	 * A question answered in a box.
	 *
	 * @param string $fits    When to pick it.
	 * @param string $ask     The question.
	 * @param string $why     Why it is asked.
	 * @param string $example Example answer.
	 * @param string $short   Short name.
	 * @param string $adds    Kind of page an answer adds, or ''.
	 * @return array<string, mixed>
	 */
	private static function box( string $fits, string $ask, string $why, string $example, string $short, string $adds = '' ): array {
		return [
			'fits'    => $fits,
			'ask'     => $ask,
			'why'     => $why,
			'example' => $example,
			'short'   => $short,
			'adds'    => $adds,
		];
	}

	/**
	 * A question answered by tapping.
	 *
	 * @param string                                     $fits    When to pick it.
	 * @param string                                     $ask     The question.
	 * @param string                                     $why     Why it is asked.
	 * @param array<string, string>                      $choices Choice => label.
	 * @param array<string, array{0: string, 1: string}> $rules   Choice => what it does to the pages.
	 * @return array<string, mixed>
	 */
	private static function choice( string $fits, string $ask, string $why, array $choices, array $rules = [] ): array {
		return [
			'fits'    => $fits,
			'ask'     => $ask,
			'why'     => $why,
			'choices' => $choices,
			'rules'   => $rules,
		];
	}

	/**
	 * What the person typed, as plain text with its line breaks.
	 *
	 * Not sanitize_textarea_field(), which takes percent codes out of an address they typed.
	 *
	 * @since NEXT_VERSION
	 * @param string $value What was sent.
	 * @return string
	 */
	public static function plain( string $value ): string {
		// A space, or "under <200" and all that follows would be taken for a tag.
		$value = (string) preg_replace( '/<(?=\p{N})/u', '< ', \wp_check_invalid_utf8( $value ) );

		return \wp_strip_all_tags( $value );
	}

	/**
	 * What was typed in a box, cleaned.
	 *
	 * @param mixed $value Sent value.
	 * @return string
	 */
	private static function text( mixed $value ): string {
		return \is_string( $value ) ? \mb_substr( self::plain( $value ), 0, self::BOX_LIMIT ) : '';
	}

	/**
	 * Whether each comma- or newline-separated part of an answer stands on the page as written.
	 * Punctuation between two digits is kept as part of the token (e.g. "4.50" stays together).
	 *
	 * @since NEXT_VERSION
	 * @param string $answer The answer to check.
	 * @param string $words  The page's plain words.
	 * @return bool
	 */
	private static function stands_in( string $answer, string $words ): bool {
		$spaced = static function ( string $text ): string {
			preg_match_all(
				'~[\p{L}\p{M}\p{N}]+(?:(?<=\p{N})[\p{P}\p{S}](?=\p{N})[\p{L}\p{M}\p{N}]+)*~u',
				\mb_strtolower( $text ),
				$found
			);
			return implode( ' ', $found[0] );
		};
		$page  = ' ' . $spaced( $words ) . ' ';
		$parts = array_filter(
			array_map( $spaced, (array) preg_split( '/(?<!\p{Nd}),|,(?!\p{Nd})|\R/u', $answer ) ),
			static fn( string $part ): bool => '' !== $part
		);
		foreach ( $parts as $part ) {
			if ( ! str_contains( $page, " {$part} " ) ) {
				return false;
			}
		}
		return [] !== $parts;
	}

	/**
	 * A map as a list, which keeps its order in JSON.
	 *
	 * @param array<string, string> $labels ID => label.
	 * @return array<int, array{id: string, label: string}>
	 */
	private static function pairs( array $labels ): array {
		$pairs = [];
		foreach ( $labels as $id => $label ) {
			$pairs[] = [
				'id'    => (string) $id,
				'label' => $label,
			];
		}

		return $pairs;
	}
}
