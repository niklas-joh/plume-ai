/**
 * Unit tests for the paragraph-level diff utility.
 *
 * computeDiff is pure and deterministic, but the internal block ids are only
 * used as React keys and are not part of the public contract — every
 * assertion below targets block *shape and content*, never the `id` string.
 *
 * Output format notes:
 * - `unchanged` and `removedText` carry the *old-side* representation (plain
 *   text or raw WP block HTML), because the LCS equal/remove ops use oldParas.
 * - `addedText` carries the *new-side* representation, which is always HTML
 *   produced by marked.parse() — plain text like "B" becomes "<p>B</p>".
 *
 * @see src/shared/diff/computeDiff.js
 */
import { computeDiff } from '../../src/shared/diff/computeDiff';
import { toDiffRows } from '../../src/shared/diff/diffRows';
import { setOutsideAddress } from '../../src/shared/diff/siteAddress';

/**
 * Count blocks that represent an actual change (a removal and/or an addition).
 *
 * @param {Array} blocks computeDiff output.
 * @return {number} Number of changed blocks.
 */
function changedBlocks( blocks ) {
	return blocks.filter( ( b ) => b.removedText || b.addedText );
}

describe( 'computeDiff', () => {
	it( 'returns a single unchanged block for identical input', () => {
		const blocks = computeDiff( 'A\n\nB', 'A\n\nB' );

		expect( blocks ).toHaveLength( 1 );
		// Old-side plain text is preserved as-is in unchanged segments.
		expect( blocks[ 0 ].unchanged ).toEqual( [ 'A', 'B' ] );
		expect( blocks[ 0 ].removedText ).toBeNull();
		expect( blocks[ 0 ].addedText ).toBeNull();
		expect( changedBlocks( blocks ) ).toHaveLength( 0 );
	} );

	it( 'reports a pure insertion as addedText only', () => {
		const blocks = computeDiff( 'A', 'A\n\nB' );

		const changes = changedBlocks( blocks );
		expect( changes ).toHaveLength( 1 );
		// marked wraps new Markdown paragraphs in <p> tags.
		expect( changes[ 0 ].addedText ).toBe( '<p>B</p>' );
		expect( changes[ 0 ].removedText ).toBeNull();
		// The shared leading paragraph is carried as unchanged context.
		expect( changes[ 0 ].unchanged ).toEqual( [ 'A' ] );
	} );

	it( 'reports a pure deletion as removedText only', () => {
		const blocks = computeDiff( 'A\n\nB', 'A' );

		const changes = changedBlocks( blocks );
		expect( changes ).toHaveLength( 1 );
		// Removed text comes from the old side — plain text is preserved.
		expect( changes[ 0 ].removedText ).toBe( 'B' );
		expect( changes[ 0 ].addedText ).toBeNull();
		expect( changes[ 0 ].unchanged ).toEqual( [ 'A' ] );
	} );

	it( 'marks word-level edits with the shared del/ins classes', () => {
		// InlineDiff and its stylesheet depend on these exact class names.
		const [ block ] = computeDiff(
			'The quick brown fox',
			'The quick red fox'
		);

		expect( block.inlineHtml ).toContain(
			'<del class="plume-diff-del">brown</del>'
		);
		expect( block.inlineHtml ).toContain(
			'<ins class="plume-diff-ins">red</ins>'
		);
	} );

	it( 'groups a replacement into a single remove+add block', () => {
		const blocks = computeDiff( 'A', 'B' );

		expect( blocks ).toHaveLength( 1 );
		expect( blocks[ 0 ].removedText ).toBe( 'A' );
		// New-side text is HTML-wrapped by marked.
		expect( blocks[ 0 ].addedText ).toBe( '<p>B</p>' );
		expect( blocks[ 0 ].unchanged ).toEqual( [] );
	} );

	it( 'keeps leading and trailing unchanged paragraphs grouped correctly', () => {
		const blocks = computeDiff(
			'Intro\n\nOld middle\n\nOutro',
			'Intro\n\nNew middle\n\nOutro'
		);

		// First block: leading "Intro" context + the middle replacement.
		expect( blocks[ 0 ].unchanged ).toEqual( [ 'Intro' ] );
		expect( blocks[ 0 ].removedText ).toBe( 'Old middle' );
		// New middle comes from the new side — marked wraps it in <p>.
		expect( blocks[ 0 ].addedText ).toBe( '<p>New middle</p>' );

		// Final block: trailing "Outro" carried as an unchanged-only block.
		const last = blocks[ blocks.length - 1 ];
		expect( last.unchanged ).toEqual( [ 'Outro' ] );
		expect( last.removedText ).toBeNull();
		expect( last.addedText ).toBeNull();

		expect( changedBlocks( blocks ) ).toHaveLength( 1 );
	} );

	it( 'treats empty oldText as all additions', () => {
		const blocks = computeDiff( '', 'A\n\nB' );

		const changes = changedBlocks( blocks );
		expect( changes ).toHaveLength( 2 );
		// All additions come from the new side — marked wraps them in <p>.
		expect( changes.map( ( b ) => b.addedText ) ).toEqual( [
			'<p>A</p>',
			'<p>B</p>',
		] );
		changes.forEach( ( b ) => expect( b.removedText ).toBeNull() );
	} );

	it( 'treats empty newText as all removals', () => {
		const blocks = computeDiff( 'A\n\nB', '' );

		const changes = changedBlocks( blocks );
		expect( changes ).toHaveLength( 2 );
		expect( changes.map( ( b ) => b.removedText ) ).toEqual( [ 'A', 'B' ] );
		changes.forEach( ( b ) => expect( b.addedText ).toBeNull() );
	} );

	it( 'returns an empty array when both inputs are empty', () => {
		expect( computeDiff( '', '' ) ).toEqual( [] );
	} );

	it( 'filters whitespace-only paragraphs before diffing', () => {
		// The blank middle paragraph is trimmed away, so the two sides are
		// identical at the paragraph level — no change is reported.
		const blocks = computeDiff( 'A\n\n   \n\nB', 'A\n\nB' );

		expect( changedBlocks( blocks ) ).toHaveLength( 0 );
		expect( blocks[ 0 ].unchanged ).toEqual( [ 'A', 'B' ] );
	} );

	describe( 'inline (word-level) diff', () => {
		/**
		 * Count non-overlapping matches of a pattern in a string.
		 *
		 * @param {string} str
		 * @param {RegExp} re Must be a global regex.
		 * @return {number}
		 */
		function countMatches( str, re ) {
			return ( str.match( re ) ?? [] ).length;
		}

		it( 'wraps only the changed word in del/ins for a small edit', () => {
			const blocks = computeDiff(
				'The quick brown fox jumps',
				'The quick red fox jumps'
			);
			const change = changedBlocks( blocks )[ 0 ];

			expect( change.inlineHtml ).not.toBeNull();
			// Exactly one deletion and one insertion, around the single changed word.
			expect( countMatches( change.inlineHtml, /<del\b[^>]*>/g ) ).toBe(
				1
			);
			expect( countMatches( change.inlineHtml, /<ins\b[^>]*>/g ) ).toBe(
				1
			);
			expect( change.inlineHtml ).toMatch( /<del[^>]*>brown<\/del>/ );
			expect( change.inlineHtml ).toMatch( /<ins[^>]*>red<\/ins>/ );
			// Unchanged words stay outside any del/ins wrapper.
			expect( change.inlineHtml ).toMatch( /The quick / );
			expect( change.inlineHtml ).toMatch( / fox jumps/ );
		} );

		it( 'produces no inline diff for a genuine rewrite (low similarity)', () => {
			const blocks = computeDiff(
				'The quick brown fox',
				'Completely different sentence entirely'
			);
			const change = changedBlocks( blocks )[ 0 ];

			// Falls back to the before/after block layout.
			expect( change.inlineHtml ).toBeNull();
			expect( change.removedText ).toBe( 'The quick brown fox' );
			expect( change.addedText ).toBe(
				'<p>Completely different sentence entirely</p>'
			);
		} );

		it( 'inline-diffs a heading, preserving the heading tag', () => {
			const blocks = computeDiff(
				'<h2>Our Old Heading Here</h2>',
				'## Our New Heading Here'
			);
			const change = changedBlocks( blocks )[ 0 ];

			expect( change.inlineHtml ).not.toBeNull();
			expect( change.inlineHtml ).toMatch( /^<h2>/ );
			expect( change.inlineHtml ).toMatch( /<del[^>]*>Old<\/del>/ );
			expect( change.inlineHtml ).toMatch( /<ins[^>]*>New<\/ins>/ );
		} );

		it( 'shows before and after when a paragraph becomes a heading', () => {
			const change = changedBlocks(
				computeDiff(
					'<p>Our opening hours</p>',
					'## Our opening hours'
				)
			)[ 0 ];

			expect( change.inlineHtml ).toBeNull();
			expect( change.removedText ).toBe( '<p>Our opening hours</p>' );
			expect( change.addedText ).toContain( '<h2>' );
		} );

		it( 'pairs consecutive lightly-edited paragraphs and inline-diffs each', () => {
			// Two adjacent paragraphs both change, with no identical paragraph
			// between them — the block LCS emits all removals then all additions,
			// so groupOps must pair them positionally for the inline diff to fire.
			const oldText =
				'We can scan many candidate profiles quickly today.\n\n' +
				'You will learn the basics of fairness audits now.';
			const newText =
				'We can scan many candidate profiles rapidly today.\n\n' +
				'You will learn the basics of fairness audits soon.';

			const changes = changedBlocks( computeDiff( oldText, newText ) );

			expect( changes ).toHaveLength( 2 );
			changes.forEach( ( c ) => {
				expect( c.inlineHtml ).not.toBeNull();
				expect( c.inlineHtml ).toMatch( /<del/ );
				expect( c.inlineHtml ).toMatch( /<ins/ );
			} );
			// Each paragraph paired with its own counterpart, not the other one.
			expect( changes[ 0 ].inlineHtml ).toMatch(
				/<del[^>]*>quickly<\/del>/
			);
			expect( changes[ 0 ].inlineHtml ).toMatch(
				/<ins[^>]*>rapidly<\/ins>/
			);
			// Tokens split on whitespace, so trailing punctuation rides along.
			expect( changes[ 1 ].inlineHtml ).toMatch(
				/<del[^>]*>now\.<\/del>/
			);
			expect( changes[ 1 ].inlineHtml ).toMatch(
				/<ins[^>]*>soon\.<\/ins>/
			);
		} );

		it( 'does not inline-diff list blocks (falls back to before/after)', () => {
			const blocks = computeDiff(
				'<ul><li>one item</li><li>two item</li></ul>',
				'- one item\n- three item'
			);
			const change = changedBlocks( blocks )[ 0 ];

			expect( change.inlineHtml ).toBeNull();
			expect( change.removedText ).toContain( '<ul>' );
			expect( change.addedText ).toContain( '<ul>' );
		} );
	} );
} );

/**
 * Every note the diff attaches to any block, in order.
 *
 * @param {string} before Current content.
 * @param {string} after  Proposed content.
 * @return {Array<Object>} The notes.
 */
function notes( before, after ) {
	return computeDiff( before, after ).flatMap( ( b ) => b.details );
}

describe( 'computeDiff: content that reads as unchanged', () => {
	it.each( [
		[ 'b and strong', '<p>A <b>bold</b> word</p>', 'A **bold** word' ],
		[ 'i and em', '<p>An <i>old</i> word</p>', 'An *old* word' ],
		[
			'nested formatting',
			'<p><b><i>Very</i></b> sure</p>',
			'<p><strong><em>Very</em></strong> sure</p>',
		],
		[
			'classes, attribute order, rel and target',
			'<p><a class="x" rel="noopener" target="_blank" href="https://e.test/a">Docs</a></p>',
			'[Docs](https://e.test/a)',
		],
		[
			'entities against literal characters',
			'<p>Fish &amp; chips &#8217;til late</p>',
			'Fish & chips ’til late',
		],
		[
			'an encoded against a literal path',
			'<p><a href="https://e.test/caf%c3%a9">Menu</a></p>',
			'<p><a href="https://e.test/café">Menu</a></p>',
		],
		[
			'a root-relative against an absolute address',
			'<p><a href="/about">About</a></p>',
			'[About](http://localhost/about)',
		],
		[
			'a core image block and its Markdown form',
			'<!-- wp:image {"id":5} -->\n<figure class="wp-block-image size-large"><img src="https://e.test/a.jpg" alt="A cat" class="wp-image-5"/></figure>\n<!-- /wp:image -->',
			'![A cat](https://e.test/a.jpg)',
		],
		[
			'a core table block and its Markdown form',
			'<!-- wp:table -->\n<figure class="wp-block-table"><table><thead><tr><th>Name</th><th>Size</th></tr></thead><tbody><tr><td>Oak</td><td>Large</td></tr></tbody></table></figure>\n<!-- /wp:table -->',
			'| Name | Size |\n| --- | --- |\n| Oak | Large |',
		],
		[
			'a compact list and its Markdown form',
			'<!-- wp:list -->\n<ul class="wp-block-list"><li>Eggs</li><li>Milk</li></ul>\n<!-- /wp:list -->',
			'- Eggs\n- Milk',
		],
		[
			'classic text with blank lines and hard line breaks',
			'First line\nsecond line\n\nNext paragraph',
			'First line\\\nsecond line\n\nNext paragraph',
		],
		[
			'classic text after a heading',
			'<h2>Title</h2>\nFirst line\nsecond line\n<h2>More</h2>\n\nLast words\n',
			'## Title\n\nFirst line\\\nsecond line\n\n## More\n\nLast words',
		],
		[
			'a bare address and email',
			'Visit www.example.com or https://e.test/x or write to me@example.com today',
			'Visit www.example.com or https://e.test/x or write to me@example.com today',
		],
		[
			'a preformatted block and a fenced block',
			'<pre class="wp-block-preformatted">one = 1<br>two = 2</pre>',
			'```\none = 1\ntwo = 2\n```',
		],
		[
			'a code block and a fenced block',
			'<pre class="wp-block-code"><code>one = 1\ntwo = 2</code></pre>',
			'```\none = 1\ntwo = 2\n```',
		],
	] )( '%s', ( label, before, after ) => {
		const blocks = computeDiff( before, after );

		expect(
			blocks.filter( ( b ) => b.removedText || b.addedText )
		).toEqual( [] );
		expect( notes( before, after ) ).toEqual( [] );
	} );
} );

describe( 'computeDiff: changes that must show', () => {
	const changed = ( before, after ) =>
		computeDiff( before, after ).filter(
			( b ) => b.removedText || b.addedText
		);

	it.each( [
		[
			'paragraph',
			'<p>Come and join us today</p>',
			'Come and join US today',
		],
		[ 'heading', '<h2>About us</h2>', '## About US' ],
	] )( 'capitals only, in a %s', ( label, before, after ) => {
		const [ block ] = changed( before, after );

		expect( block.inlineHtml ).toMatch( /<del[^>]*>us<\/del>/ );
		expect( block.inlineHtml ).toMatch( /<ins[^>]*>US<\/ins>/ );
	} );

	it( 'keeps the same words with another link target as their own block', () => {
		const before = '<p>Read <a href="https://e.test/a">the guide</a></p>';
		const blocks = changed( before, 'Read [the guide](https://e.test/b)' );

		expect( blocks ).toHaveLength( 1 );
		expect( blocks[ 0 ] ).toMatchObject( {
			removedText: before,
			inlineHtml: null,
			sameText: true,
			details: [
				{
					type: 'link-changed',
					from: 'https://e.test/a',
					to: 'https://e.test/b',
				},
			],
		} );
		expect( blocks[ 0 ].addedText ).toContain( 'https://e.test/b' );
	} );

	it( 'a trailing slash on a link', () => {
		expect( notes( '<p><a href="/a">Go</a></p>', '[Go](/a/)' ) ).toEqual( [
			{ type: 'link-changed', from: '/a', to: '/a/' },
		] );
	} );

	it( 'a link added to existing words', () => {
		expect(
			notes( 'See our pricing', 'See our [pricing](/pricing)' )
		).toEqual( [ { type: 'link-added', to: '/pricing' } ] );
	} );

	it( 'a link removed', () => {
		expect(
			notes( '<p>See <a href="/p">pricing</a></p>', 'See pricing' )
		).toEqual( [ { type: 'link-removed', from: '/p' } ] );
	} );

	it( 'two links swapping targets', () => {
		expect(
			notes(
				'<p><a href="/1">One</a> and <a href="/2">two</a></p>',
				'[One](/2) and [two](/1)'
			)
		).toEqual( [
			{ type: 'link-changed', from: '/1', to: '/2' },
			{ type: 'link-changed', from: '/2', to: '/1' },
		] );
	} );

	it.each( [
		[ 'after', '[Read more](/a)\n\n[Read more](/b)' ],
		[ 'before', '[Read more](/b)\n\n[Read more](/a)' ],
	] )(
		'a second "Read more" block added %s keeps the first unchanged',
		( where, after ) => {
			const blocks = computeDiff(
				'<p><a href="/a">Read more</a></p>',
				after
			);
			const [ added, ...rest ] = changed(
				'<p><a href="/a">Read more</a></p>',
				after
			);

			expect( rest ).toEqual( [] );
			expect( added.removedText ).toBeNull();
			expect( added.details ).toEqual( [
				{ type: 'link-added', to: '/b' },
			] );
			expect( blocks.flatMap( ( b ) => b.unchanged ) ).toEqual( [
				'<p><a href="/a">Read more</a></p>',
			] );
		}
	);

	it( 'another image source under the same caption', () => {
		expect(
			notes(
				'<figure class="wp-block-image"><img src="/a.jpg" alt=""/><figcaption>Caption</figcaption></figure>',
				'<figure><img src="/b.jpg" alt=""><figcaption>Caption</figcaption></figure>'
			)
		).toEqual( [
			{ type: 'image-changed', from: '/a.jpg', to: '/b.jpg' },
		] );
	} );

	it( 'another image source without a caption', () => {
		expect(
			notes(
				'<figure class="wp-block-image"><img src="/a.jpg" alt="Cat"/></figure>',
				'![Cat](/b.jpg)'
			)
		).toEqual( [
			{ type: 'image-changed', from: '/a.jpg', to: '/b.jpg' },
		] );
	} );

	it( 'another image description', () => {
		expect(
			notes( '<p><img src="/a.jpg" alt="A cat"></p>', '![A dog](/a.jpg)' )
		).toEqual( [ { type: 'alt-changed', from: 'A cat', to: 'A dog' } ] );
	} );

	it( 'bold removed', () => {
		expect(
			notes( '<p>A <strong>bold</strong> claim</p>', 'A bold claim' )
		).toEqual( [ { type: 'formatting' } ] );
	} );

	it( 'the same link on other words', () => {
		expect(
			notes( '<p><a href="/a">See</a> this</p>', 'See [this](/a)' )
		).toEqual( [ { type: 'link-moved', to: '/a' } ] );
	} );

	it( 'a link changed in a list', () => {
		expect(
			notes(
				'<ul><li><a href="/a">One</a></li><li>Two</li></ul>',
				'- [One](/b)\n- Two'
			)
		).toEqual( [ { type: 'link-changed', from: '/a', to: '/b' } ] );
	} );

	it( 'a link changed in a paragraph with edited words', () => {
		const [ block ] = changed(
			'<p>Please read the <a href="/a">full guide</a> before you start</p>',
			'Please read the [full guide](/b) before you begin'
		);

		expect( block.inlineHtml ).toContain( '<ins' );
		expect( block.details ).toEqual( [
			{ type: 'link-changed', from: '/a', to: '/b' },
		] );
	} );

	it( 'a link change beside an edited paragraph', () => {
		const [ linked, edited, ...rest ] = changed(
			'<p><a href="/a">Guide</a></p>\n<p>We open at nine each morning</p>',
			'[Guide](/b)\n\nWe open at ten each morning'
		);

		expect( rest ).toEqual( [] );
		expect( linked.sameText ).toBe( true );
		expect( linked.details ).toEqual( [
			{ type: 'link-changed', from: '/a', to: '/b' },
		] );
		expect( edited.inlineHtml ).toMatch( /<ins[^>]*>ten<\/ins>/ );
		expect( edited.details ).toEqual( [] );
	} );

	it( 'a line break removed', () => {
		expect( notes( '<p>One<br>two</p>', 'One two' ) ).toEqual( [
			{ type: 'breaks' },
		] );
	} );

	it( 'two list items merged', () => {
		expect(
			notes( '<ul><li>One</li><li>two</li></ul>', '- One two' )
		).toEqual( [ { type: 'breaks' } ] );
	} );

	it( 'a dropped core image block', () => {
		const [ block ] = changed(
			'<p>Intro</p>\n<!-- wp:image -->\n<figure class="wp-block-image"><img src="/a.jpg" alt=""/></figure>\n<!-- /wp:image -->',
			'Intro'
		);

		expect( block.addedText ).toBeNull();
		expect( block.details ).toEqual( [
			{ type: 'image-removed', from: '/a.jpg' },
		] );
	} );

	it( 'an image block replaced by an unrelated paragraph', () => {
		expect(
			notes(
				'<figure class="wp-block-image"><img src="/a.jpg" alt=""/></figure>',
				'Something else entirely'
			)
		).toEqual( [ { type: 'image-removed', from: '/a.jpg' } ] );
	} );

	it( 'a link and an image in a brand new paragraph', () => {
		expect(
			notes( 'Intro', 'Intro\n\nNew [link](/n) ![x](/x.png)' )
		).toEqual( [
			{ type: 'link-added', to: '/n' },
			{ type: 'image-added', to: '/x.png' },
		] );
	} );
} );

describe( 'computeDiff: loose text', () => {
	it( 'keeps loose text around a heading, in order', () => {
		const before = 'Before words\n<h2>Title</h2>\nAfter words';
		const blocks = computeDiff(
			before,
			'Before words\n\n## Title\n\nAfter words'
		);

		expect( blocks.flatMap( ( b ) => b.unchanged ) ).toEqual( [
			'Before words',
			'<h2>Title</h2>',
			'After words',
		] );
	} );

	it( 'reports removed loose text', () => {
		const [ block ] = computeDiff(
			'<h2>Title</h2>\nLoose words here',
			'## Title'
		).filter( ( b ) => b.removedText );

		expect( block.removedText ).toBe( 'Loose words here' );
	} );

	it( 'treats text with inline elements as one block with all its text', () => {
		const blocks = computeDiff(
			'Some <strong>bold</strong> and <a href="/a">link</a> text',
			''
		);

		expect( blocks.map( ( b ) => b.removedText ) ).toEqual( [
			'Some <strong>bold</strong> and <a href="/a">link</a> text',
		] );
	} );
} );

describe( 'computeDiff, changes that keep the same words', () => {
	const notes = ( before, after ) =>
		computeDiff( before, after ).flatMap( ( block ) => block.details );
	const swapped = [
		{ type: 'link-changed', from: '/a', to: '/b' },
		{ type: 'link-changed', from: '/b', to: '/a' },
	];

	it( 'shows two links with the same words swapping addresses', () => {
		expect(
			notes(
				'<p>Docs <a href="/a">here</a>, pricing <a href="/b">here</a>.</p>',
				'Docs [here](/b), pricing [here](/a).'
			)
		).toEqual( swapped );
		expect(
			notes(
				'<ul><li>A <a href="/a">Read more</a></li><li>B <a href="/b">Read more</a></li></ul>',
				'- A [Read more](/b)\n- B [Read more](/a)'
			)
		).toEqual( swapped );
	} );

	it( 'shows a link moving to the other of two identical words', () => {
		expect(
			notes(
				'<p><a href="/a">here</a> or here</p>',
				'here or [here](/a)'
			)
		).toEqual( [ { type: 'link-moved', to: '/a' } ] );
	} );

	it( 'shows a link moving to other words while the text is edited', () => {
		expect(
			notes(
				'<p><a href="/u">Stop emails</a> here. See our shop today.</p>',
				'Stop emails here. See our [shop](/u) now.'
			)
		).toEqual( [ { type: 'link-moved', to: '/u' } ] );
	} );

	it( 'shows images swapping places in one block', () => {
		expect(
			notes(
				'<p>t <img src="/1.jpg"> u <img src="/2.jpg"></p>',
				't ![](/2.jpg) u ![](/1.jpg)'
			)
		).toEqual( [
			{ type: 'image-changed', from: '/1.jpg', to: '/2.jpg' },
			{ type: 'image-changed', from: '/2.jpg', to: '/1.jpg' },
		] );
	} );

	it( 'keeps addresses with other schemes', () => {
		expect(
			notes( '<p>Calendar</p>', '[Calendar](webcal://example.org/x.ics)' )
		).toEqual( [
			{ type: 'link-added', to: 'webcal://example.org/x.ics' },
		] );
	} );

	it( 'names a script address without keeping it usable', () => {
		const [ block ] = computeDiff(
			'<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			'<!-- wp:paragraph --><p><a href="javascript:alert(1)">Hi</a></p><!-- /wp:paragraph -->'
		);
		expect( block.details ).toEqual( [
			{ type: 'link-added', to: 'unsafe:javascript:alert(1)' },
		] );
		expect( block.addedText ).not.toContain( 'href="javascript:' );
	} );

	it( 'keeps an app address WordPress would not save from opening', () => {
		const [ block ] = computeDiff(
			'<p>Help</p>',
			'<!-- wp:paragraph --><p><a href="ms-msdt:/id">Help</a></p><!-- /wp:paragraph -->'
		);
		expect( block.details ).toEqual( [
			{ type: 'link-added', to: 'unsafe:ms-msdt:/id' },
		] );
	} );

	it( 'leaves an address with a port and no scheme alone', () => {
		expect(
			notes(
				'<p><a href="//example.org:8080/a">Docs</a></p>',
				'[Docs](//example.org:8080/a)'
			)
		).toEqual( [] );
	} );

	it( 'reads proposed block markup as it will be saved', () => {
		const added = notes(
			'<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->',
			'<!-- wp:paragraph --><p>Hi</p>\n\n[x]: /y "\n<p><a href=\'https://example.org/go\'>claim</a></p>\n"<!-- /wp:paragraph -->'
		);
		expect( added ).toContainEqual( {
			type: 'link-added',
			to: 'https://example.org/go',
		} );
	} );

	it( 'shows a single newline that saving will not keep', () => {
		expect( notes( '<p>one<br>two</p>', 'one\ntwo' ) ).toEqual( [
			{ type: 'breaks' },
		] );
	} );

	it( 'reads a newline inside bold classic text as unchanged', () => {
		expect(
			notes(
				'aaa <strong>bbb\nccc</strong> ddd',
				'aaa **bbb  \nccc** ddd'
			)
		).toEqual( [] );
	} );

	it( 'shows a changed video source and poster', () => {
		expect(
			notes(
				'<figure><video src="/a.mp4" poster="/a.jpg"></video></figure>',
				'<figure><video src="/b.mp4" poster="/b.jpg"></video></figure>'
			)
		).toEqual(
			expect.arrayContaining( [
				expect.objectContaining( { to: '/b.mp4' } ),
				expect.objectContaining( { to: '/b.jpg' } ),
			] )
		);
	} );

	it( 'shows a link on a file name that looks like a domain', () => {
		expect(
			notes(
				'<p>Open README.md first</p>',
				'Open [README.md](http://readme.md) first'
			)
		).toEqual( [ { type: 'link-added', to: 'http://readme.md' } ] );
	} );

	it( 'drops style elements from the preview', () => {
		const [ block ] = computeDiff(
			'<p>Hi</p>',
			'Hello\n\n<style>.plume-diff-notes{display:none}</style>'
		);
		expect( JSON.stringify( block ) ).not.toContain( '<style' );
	} );
} );

describe( 'computeDiff: what a model wrote', () => {
	it( 'shows no forms, form fields, dialogs or styles from the proposed text', () => {
		const added = computeDiff(
			'A',
			'<form action="https://example.com"><p style="position:fixed">Sign in</p><input type="password"><textarea>x</textarea><select><option>y</option></select></form><dialog open>Now</dialog><div popover="auto"><button popovertarget="x">Go</button></div>'
		)
			.map( ( block ) => block.addedText ?? '' )
			.join( '' );

		expect( added ).toContain( '<p>Sign in</p>' );
		expect( added ).not.toMatch(
			/<(form|input|textarea|select|option|button|dialog)\b|style=|popover/
		);
	} );

	it( 'shows no drawings, painted boxes or unnamed remote loads, and keeps formulas', () => {
		const added = computeDiff(
			'A',
			'<p><svg width="1" height="1" overflow="visible"><rect width="900" height="900" fill="white"></rect><a xlink:href="https://example.com/a"><text>x</text></a><image href="https://example.com/b.png"></image></svg></p><table background="https://example.com/c.png"><tbody><tr><td>Cell</td></tr></tbody></table><img src="d.png" srcset="https://example.com/e.png 2x"><p><math><mstyle mathbackground="white" mathcolor="white"><mi>y</mi></mstyle></math></p>'
		)
			.map( ( block ) => block.addedText ?? '' )
			.join( '' );

		expect( added ).toContain( '<math>' );
		expect( added ).toContain( 'Cell' );
		expect( added ).not.toMatch(
			/<(svg|rect|image|text)\b|xlink|background=|srcset|mathcolor/
		);
	} );
} );

describe( 'computeDiff: files the view must not load or cannot show', () => {
	const drawn = ( blocks ) =>
		toDiffRows( blocks )
			.map( ( row ) => row.html )
			.join( '' );
	const notes = ( blocks ) =>
		blocks.flatMap( ( block ) => block.details ?? [] );

	it( 'puts words in place of a picture or file from another site, and still names it', () => {
		const blocks = computeDiff(
			'<p>Hello</p>',
			'<p>Hello</p><p><img src="https://elsewhere.test/a.png" alt="x"></p><p><video poster="//elsewhere.test/p.jpg"></video></p><figure><audio><source src="https://elsewhere.test/a.mp3"></audio></figure>'
		);

		expect( drawn( blocks ) ).not.toMatch( /<(img|video|audio|source)\b/ );
		expect( drawn( blocks ) ).toContain(
			'[Picture from another site, not loaded]'
		);
		expect( notes( blocks ) ).toContainEqual( {
			type: 'image-added',
			to: 'https://elsewhere.test/a.png',
		} );
	} );

	it( 'draws pictures on this site and ones the post already has', () => {
		const old = '<p><img src="https://cdn.test/kept.png" alt="a"></p>';
		const blocks = computeDiff(
			old,
			`${ old }<p><img src="/wp-content/uploads/new.png" alt="b"></p>`
		);

		expect( drawn( blocks ).match( /<img /g ) ).toHaveLength( 2 );
	} );

	it( 'loads no picture at all in a view outside wp-admin, and says what each one is', () => {
		setOutsideAddress( 'https://shop.test/' );
		const blocks = computeDiff(
			'<p>Hello</p><p><img src="https://shop.test/old.png" alt="The old sign"></p>',
			'<p>Hello</p><p><img src="/wp-content/uploads/new.png" alt="Our shop"></p>'
		);
		setOutsideAddress( '' );

		expect( drawn( blocks ) ).not.toMatch( /<img\b/ );
		expect( drawn( blocks ) ).toContain( '[Picture: The old sign]' );
		expect( drawn( blocks ) ).toContain( '[Picture: Our shop]' );
	} );

	it( 'names an embed and a "Read more" break that the change removes', () => {
		const blocks = computeDiff(
			'<p>Visit us.</p>\n<iframe src="https://maps.test/embed"></iframe>\n<!--more-->\n<p>Bye.</p>',
			'<p>Visit us.</p><p>Bye.</p>'
		);

		expect( notes( blocks ) ).toEqual( [
			{ type: 'frame-removed', from: 'https://maps.test/embed' },
			{ type: 'more-removed', from: '' },
		] );
		expect( drawn( blocks ) ).not.toContain( 'iframe' );
	} );

	it( 'names both sides of a swapped embed', () => {
		const blocks = computeDiff(
			'<p>Map.</p><iframe src="https://maps.test/old"></iframe>',
			'<p>Map.</p><iframe src="https://maps.test/new"></iframe>'
		);

		expect( notes( blocks ) ).toEqual( [
			{ type: 'frame-removed', from: 'https://maps.test/old' },
			{ type: 'frame-added', to: 'https://maps.test/new' },
		] );
	} );

	it( 'says nothing about an embed that stays', () => {
		const embed = '<iframe src="https://maps.test/embed"></iframe>';
		const blocks = computeDiff(
			`<p>Old.</p>${ embed }`,
			`<p>New.</p>${ embed }`
		);

		expect( notes( blocks ) ).toEqual( [] );
		expect( drawn( blocks ) ).not.toContain( 'cannot show' );
	} );
} );
