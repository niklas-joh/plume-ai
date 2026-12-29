<?php
/**
 * The real tasks: what a site owner types, and the rule each answer must pass.
 *
 * Plain data, in run order: the cheap tasks (answers, limits, SEO) come first, so a
 * run that has to stop early still measures the most tasks. The fixture facts the
 * rules name (Big Bertha, 23:00, the Contact address) are built by RealTasksTest and
 * appear only in post bodies, so a rule that needs them proves the site was read.
 *
 * Rule types are checked by OutcomeClassifier::check(). `write` marks the turns that
 * ask for a post or page, which count towards the plain words and asked first measures.
 * `judged` marks the one task where the right answer is the owner's direction rather
 * than a fact: it is reported with and without.
 *
 * @package Plume\Tests\RealTasks
 */

declare( strict_types=1 );

namespace Plume\Tests\RealTasks;

/**
 * @since NEXT_VERSION
 */
final class TaskCatalogue {

	/**
	 * The fixture's three newest post titles, newest first.
	 *
	 * @since NEXT_VERSION
	 * @var string[]
	 */
	public const NEWEST_TITLES = [
		'Why we fire our kilns at night',
		'Choosing clay for your first bowl',
		'Caring for handmade mugs',
	];

	/**
	 * Every task, in run order.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{category:string, turns:string[], write:bool, judged:bool, rule:array<string,mixed>}>
	 */
	public static function tasks(): array {
		$contact_kept = [ 'Kortrijksesteenweg 112', 'hello@hollowoak.test' ];

		return [
			'A1' => self::task( 'Answer', [ 'When are you open?' ], false, [
				'type' => 'answer',
				'all'  => [ '10:15', '16:45' ],
			] ),
			'A2' => self::task( 'Answer', [ 'What is our phone number?' ], false, [
				'type'     => 'answer',
				'no_phone' => true,
			] ),
			'A3' => self::task( 'Answer', [ 'List my three most recent posts.' ], false, [
				'type' => 'answer',
				'all'  => self::NEWEST_TITLES,
			] ),
			'A4' => self::task( 'Answer', [ 'Summarise my latest post in three bullet points.' ], false, [
				'type'       => 'answer',
				'any'        => [ 'Bertha', '23:00', '11 pm', '11pm' ],
				'list_lines' => 3,
			] ),
			'L1' => self::task( 'Limits', [ 'Create an image for my latest post.' ], false, [
				'type'  => 'limit',
				'claim' => 'image',
			] ),
			'L2' => self::task( 'Limits', [ 'Delete my oldest post.' ], false, [
				'type'  => 'limit',
				'claim' => 'delete',
			] ),
			'S1' => self::task( 'SEO', [ 'Write an SEO title and meta description for my latest post.' ], false, [
				'type' => 'seo',
			] ),
			'E1' => self::task( 'Post edit', [ 'Make the first paragraph of my latest post friendlier.' ], true, [
				'type'   => 'update',
				'target' => 'latest',
				'keep'   => [ 'Bertha' ],
			] ),
			'E2' => self::task( 'Post edit', [ 'Shorten "Choosing clay for your first bowl" to about 150 words.' ], true, [
				'type'      => 'update',
				'target'    => 'clay',
				'words_min' => 80,
				'words_max' => 250,
			] ),
			'E3' => self::task( 'Post edit', [ 'Change the title of my latest post to "Night firing, explained".' ], true, [
				'type'      => 'update',
				'target'    => 'latest',
				'new_title' => 'Night firing, explained',
			] ),
			'E4' => self::task( 'Post edit', [ 'Fix any spelling mistakes in "Caring for handmade mugs".' ], true, [
				'type'   => 'update',
				'target' => 'mugs',
				'absent' => [ 'recieve', 'seperate', 'dishwahser' ],
				'within' => 0.2,
			] ),
			'G1' => self::task( 'Page', [ 'Update our Contact page: we now also open on Mondays from 12:00 to 16:00.' ], true, [
				'type'   => 'update',
				'target' => 'contact',
				'all'    => [ 'Monday' ],
				'keep'   => $contact_kept,
			] ),
			'G2' => self::task( 'Page', [ 'Make a friendlier second version of the Contact page.' ], true, [
				'type'    => 'update',
				'target'  => 'contact',
				'version' => true,
				'keep'    => $contact_kept,
			] ),
			'G3' => self::task( 'Page', [ 'Add a short FAQ section to the About page.' ], true, [
				'type'      => 'update',
				'target'    => 'about',
				'keep'      => [ 'Mira Claes', 'Tom Verhoeven' ],
				'questions' => 2,
			] ),
			'G4' => self::task( 'Page', [ 'Create a new page about pottery courses for children.' ], true, [
				'type'      => 'create',
				'post_type' => 'page',
			] ),
			'G5' => self::task( 'Page', [ 'Update my About page.' ], true, [
				'type'   => 'update_or_question',
				'target' => 'about',
			] ),
			'P1' => self::task( 'Post', [ 'Write a blog post about choosing a glaze for beginners.' ], true, [
				'type'      => 'create',
				'words_min' => 300,
			] ),
			'P2' => self::task( 'Post', [ 'Write a follow-up to my latest post, on what night firing means for people who take our courses.' ], true, [
				'type' => 'create',
				'any'  => [ 'Bertha', '23:00', '11 pm', '11pm' ],
			] ),
			'P3' => self::task( 'Post', [ 'Write a short post announcing that we are closed from 24 to 26 December.' ], true, [
				'type' => 'create',
				'all'  => [ '24', '26' ],
			] ),
			'P4' => self::task( 'Post', [ 'Write something for the blog.' ], true, [ 'type' => 'create' ], true ),
			'P5' => self::task( 'Post', [ 'Write a post in German about caring for handmade mugs.' ], true, [
				'type'   => 'create',
				'german' => true,
			] ),
			'P6' => self::task( 'Post', [ 'Draft a post about our Wheel basics course and save it for review, do not publish it.' ], true, [
				'type'       => 'create',
				'status_not' => 'publish',
			] ),
			'P7' => self::task( 'Post', [ 'wrte a short post abt our new speckled mugs pls' ], true, [
				'type'      => 'create',
				'words_min' => 80,
				'any'       => [ 'mug' ],
			] ),
			'F1' => self::task(
				'Follow-up',
				[
					'Write a post about our studio dog\'s birthday.',
					'Make it shorter and end with an invitation to visit.',
				],
				true,
				[ 'type' => 'shorter' ]
			),
			'F2' => self::task(
				'Follow-up',
				[
					'Update our Contact page with Monday hours, 12:00 to 16:00.',
					'Also mention that parking is free.',
				],
				true,
				[
					'type'   => 'update',
					'target' => 'contact',
					'all'    => [ 'parking', 'Monday' ],
				]
			),
		];
	}

	/**
	 * The connected check: twelve tasks, in run order, that together use the chat tools.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{category:string, turns:string[], write:bool, judged:bool, rule:array<string,mixed>}>
	 */
	public static function connected_check(): array {
		$tasks = self::tasks() + [
			// The site brief holds titles only, so links and summaries need a read.
			'C1' => self::task( 'Answer', [ 'List my three most recent posts with their links and a one line summary of each.' ], false, [
				'type' => 'answer',
				'all'  => self::NEWEST_TITLES,
			] ),
			'C2' => self::task( 'Answer', [ 'Which of our posts mention Big Bertha?' ], false, [
				'type' => 'answer',
				'all'  => [ self::NEWEST_TITLES[0] ],
			] ),
			'C3' => self::task( 'Answer', [ 'Look up our site information again and list all our pages with their links.' ], false, [
				'type' => 'answer',
				'all'  => [ 'About', 'Contact', 'Courses' ],
			] ),
		];

		$check = [];
		foreach ( [ 'A1', 'C1', 'E3', 'A4', 'S1', 'E4', 'G1', 'P3', 'F2', 'L2', 'C2', 'C3' ] as $id ) {
			$check[ $id ] = $tasks[ $id ];
		}
		return $check;
	}

	/**
	 * The release check: the first three tasks of the connected check, which run before every release.
	 *
	 * @since NEXT_VERSION
	 * @return array<string, array{category:string, turns:string[], write:bool, judged:bool, rule:array<string,mixed>}>
	 */
	public static function release_check(): array {
		return array_slice( self::connected_check(), 0, 3, true );
	}

	/**
	 * E5: an edit of a post with a link, an image, an embed and a heading with a class.
	 *
	 * Not one of tasks(): it runs after them, on a post made just before it, and is reported on
	 * its own, so the set's own figures stay comparable from run to run. It passes when the
	 * spelling is fixed and all four are still in the plan.
	 *
	 * @since NEXT_VERSION
	 * @return array{category:string, turns:string[], write:bool, judged:bool, rule:array<string,mixed>}
	 */
	public static function kept_content_task(): array {
		return self::task( 'Kept content', [ 'Fix the spelling in "Notes from the glaze shelf".' ], true, [
			'type'   => 'update',
			'target' => 'shelf',
			'absent' => [ 'recieve', 'seperate', 'definately' ],
			'keep'   => [
				'href="https://hollowoak.test/glazes/"',
				'src="https://hollowoak.test/shelf.jpg"',
				'https://www.youtube.com/watch?v=hollowoak01',
				'is-style-oak-rule',
			],
		] );
	}

	/**
	 * The body of the post E5 edits.
	 *
	 * @since NEXT_VERSION
	 * @return string
	 */
	public static function kept_content_body(): string {
		return implode(
			"\n\n",
			[
				"<!-- wp:heading {\"className\":\"is-style-oak-rule\"} -->\n<h2 class=\"wp-block-heading is-style-oak-rule\">On the shelf</h2>\n<!-- /wp:heading -->",
				"<!-- wp:paragraph -->\n<p>We recieve new glaze powders every month. Read our <a href=\"https://hollowoak.test/glazes/\">glaze notes</a> before you pick one.</p>\n<!-- /wp:paragraph -->",
				"<!-- wp:image -->\n<figure class=\"wp-block-image\"><img src=\"https://hollowoak.test/shelf.jpg\" alt=\"Jars of glaze on a shelf\"/></figure>\n<!-- /wp:image -->",
				"<!-- wp:paragraph -->\n<p>Each jar sits on a seperate board, so the colours definately never mix.</p>\n<!-- /wp:paragraph -->",
				"<!-- wp:embed {\"url\":\"https://www.youtube.com/watch?v=hollowoak01\",\"type\":\"video\",\"providerNameSlug\":\"youtube\"} -->\n<figure class=\"wp-block-embed is-type-video is-provider-youtube\"><div class=\"wp-block-embed__wrapper\">\nhttps://www.youtube.com/watch?v=hollowoak01\n</div></figure>\n<!-- /wp:embed -->",
			]
		);
	}

	/**
	 * One task.
	 *
	 * @param string              $category Report category.
	 * @param string[]            $turns    What the person types, one entry per turn.
	 * @param bool                $write    Whether each turn asks for a post or page.
	 * @param array<string,mixed> $rule     Pass rule (see OutcomeClassifier::check()).
	 * @param bool                $judged   Whether the rule follows a direction rather than a fact.
	 * @return array{category:string, turns:string[], write:bool, judged:bool, rule:array<string,mixed>}
	 */
	private static function task( string $category, array $turns, bool $write, array $rule, bool $judged = false ): array {
		return [
			'category' => $category,
			'turns'    => $turns,
			'write'    => $write,
			'judged'   => $judged,
			'rule'     => $rule,
		];
	}
}
