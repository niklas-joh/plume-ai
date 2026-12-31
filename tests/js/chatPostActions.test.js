/**
 * Unit tests for the Chat next-steps table.
 *
 * @see src/admin/components/Chat/chatPostActions.js
 */
import {
	CHAT_ACTIONS,
	DRAFTABLE_LENGTH,
	followUpsForReply,
	stepsForAction,
} from '../../src/admin/components/Chat/chatPostActions';

const FLOW_URLS = {
	seo: 'https://example.test/wp-admin/admin.php?page=plume-seo',
	images: 'https://example.test/wp-admin/admin.php?page=plume-images',
};
const EDIT_URL = 'https://example.test/wp-admin/post.php?post=7&action=edit';
// The editor link also asks for the chat to come along.
const OPEN_URL = `${ EDIT_URL }&plume_chat=1`;

/**
 * Steps reduced to [key, href] pairs.
 *
 * @param {Object} action Post action.
 * @return {Array} Pairs.
 */
const pairs = ( action ) =>
	stepsForAction( action ).steps.map( ( s ) => [ s.key, s.href ] );

const keys = ( action ) => stepsForAction( action ).steps.map( ( s ) => s.key );

describe( 'stepsForAction', () => {
	beforeEach( () => {
		window.plumeData = { flowUrls: FLOW_URLS };
	} );
	afterEach( () => {
		delete window.plumeData;
	} );

	it( 'offers SEO review, then the editor, after SEO fields are saved', () => {
		const result = stepsForAction( {
			action: CHAT_ACTIONS.SEO_APPLIED,
			post_id: 7,
			post_type: 'post',
			title: 'Launch post',
			edit_url: EDIT_URL,
		} );

		expect( result.message ).toBe( 'SEO fields saved for ‘Launch post’.' );
		expect( result.steps.map( ( s ) => s.label ) ).toEqual( [
			'Review SEO fields',
			'Open in editor',
		] );
		expect( result.steps.map( ( s ) => s.href ) ).toEqual( [
			`${ FLOW_URLS.seo }&post=7`,
			OPEN_URL,
		] );
		result.steps.forEach( ( s ) => expect( s.newTab ).toBe( true ) );
	} );

	it( 'falls back to a status line without the title', () => {
		expect(
			stepsForAction( { action: CHAT_ACTIONS.SEO_APPLIED, post_id: 7 } )
				.message
		).toBe( 'SEO fields saved.' );
	} );

	it.each( [
		[ CHAT_ACTIONS.POST_CREATED, 'Post created.' ],
		[ CHAT_ACTIONS.POST_UPDATED, 'Post updated.' ],
	] )( 'offers the editor, then SEO, after %s', ( action, message ) => {
		const result = stepsForAction( {
			action,
			post_id: 7,
			edit_url: EDIT_URL,
			needs: [ 'seo' ],
		} );

		expect( result.message ).toBe( message );
		expect( result.steps.map( ( s ) => [ s.key, s.label ] ) ).toEqual( [
			[ 'open_editor', 'Open in editor' ],
			[ 'seo', 'Write SEO fields' ],
		] );
	} );

	it( 'offers only what the post lacks, at most three steps', () => {
		const created = {
			action: CHAT_ACTIONS.POST_CREATED,
			post_id: 7,
			edit_url: EDIT_URL,
		};

		expect( keys( created ) ).toEqual( [ 'open_editor' ] );
		expect( keys( { ...created, needs: [ 'image' ] } ) ).toEqual( [
			'open_editor',
			'images',
		] );
		expect(
			keys( { ...created, needs: [ 'seo', 'image', 'links' ] } )
		).toEqual( [ 'open_editor', 'seo', 'images' ] );
	} );

	it( 'offers the approved change second after an update, and no more than three steps', () => {
		const changesUrl = `${ EDIT_URL }&revision=12`;
		const { steps } = stepsForAction( {
			action: CHAT_ACTIONS.POST_UPDATED,
			post_id: 7,
			edit_url: EDIT_URL,
			changes_url: changesUrl,
			needs: [ 'seo', 'image' ],
		} );

		expect( steps.map( ( s ) => [ s.key, s.label ] ) ).toEqual( [
			[ 'open_editor', 'Open in editor' ],
			[ 'changes', 'See what changed' ],
			[ 'seo', 'Write SEO fields' ],
		] );
		expect( steps[ 1 ] ).toMatchObject( {
			href: changesUrl,
			newTab: true,
			track: 'generic',
		} );
	} );

	it( 'falls back to gap steps when no changes link is available for an update', () => {
		expect(
			keys( {
				action: CHAT_ACTIONS.POST_UPDATED,
				post_id: 7,
				edit_url: EDIT_URL,
				needs: [ 'seo' ],
				// no changes_url
			} )
		).toEqual( [ 'open_editor', 'seo' ] );
	} );

	it( 'offers no changes link for a new post', () => {
		expect(
			keys( {
				action: CHAT_ACTIONS.POST_CREATED,
				post_id: 7,
				edit_url: EDIT_URL,
				changes_url: EDIT_URL,
			} )
		).toEqual( [ 'open_editor' ] );
	} );

	it( 'says a draft is a draft', () => {
		expect(
			stepsForAction( {
				action: CHAT_ACTIONS.POST_CREATED,
				post_id: 7,
				post_status: 'draft',
			} ).message
		).toBe( 'Draft created.' );
	} );

	it( 'does not offer SEO writing again once SEO fields are saved', () => {
		expect(
			keys( {
				action: CHAT_ACTIONS.SEO_APPLIED,
				post_id: 7,
				edit_url: EDIT_URL,
				needs: [ 'seo', 'image' ],
			} )
		).toEqual( [ 'seo', 'open_editor', 'images' ] );
	} );

	it( 'leaves out a link to a screen that does not list the post type', () => {
		expect(
			keys( {
				action: CHAT_ACTIONS.POST_CREATED,
				post_id: 7,
				post_type: 'product',
				edit_url: EDIT_URL,
				needs: [ 'seo' ],
			} )
		).toEqual( [ 'open_editor' ] );
	} );

	it( 'leaves out screen and editor links it cannot build', () => {
		window.plumeData = {};
		expect(
			keys( { action: CHAT_ACTIONS.SEO_APPLIED, post_id: 7 } )
		).toEqual( [] );
		expect(
			keys( {
				action: CHAT_ACTIONS.POST_UPDATED,
				post_id: 7,
				edit_url: '',
			} )
		).toEqual( [] );
	} );

	describe( 'after a post was only read', () => {
		const read = {
			action: CHAT_ACTIONS.POST_READ,
			post_id: 7,
			title: 'Spring plan',
			edit_url: EDIT_URL,
			rewritable: true,
		};

		it( 'offers what the post lacks, then the editor', () => {
			const result = stepsForAction( {
				...read,
				post_status: 'draft',
				needs: [ 'seo', 'image', 'links' ],
			} );

			expect( result.message ).toBe( '‘Spring plan’ is still a draft.' );
			expect( result.steps.map( ( s ) => s.key ) ).toEqual( [
				'seo',
				'images',
				'open_editor',
			] );
		} );

		it( 'offers an easier read when nothing is missing', () => {
			const result = stepsForAction( read );

			expect( result.message ).toBe( 'Next for ‘Spring plan’:' );
			expect( result.steps.map( ( s ) => s.key ) ).toEqual( [
				'readability',
				'open_editor',
			] );
			expect( result.steps[ 0 ].prompt ).toEqual( {
				text: 'Make this post easier to read.',
				post: {
					id: 7,
					title: 'Spring plan',
					type: 'post',
					edit_link: EDIT_URL,
				},
			} );
		} );

		it.each( [
			[ 'chat cannot rewrite', { rewritable: false } ],
			[ 'it is a page', { post_type: 'page' } ],
		] )( 'offers only the editor when %s', ( _label, extra ) => {
			expect( keys( { ...read, ...extra } ) ).toEqual( [
				'open_editor',
			] );
		} );
	} );

	it( 'never offers publishing', () => {
		Object.values( CHAT_ACTIONS ).forEach( ( action ) => {
			const { steps } = stepsForAction( {
				action,
				post_id: 7,
				title: 'Launch post',
				post_status: 'draft',
				needs: [ 'seo', 'image', 'links' ],
				rewritable: true,
				edit_url: EDIT_URL,
			} );
			steps.forEach( ( step ) =>
				expect(
					`${ step.label } ${ step.prompt?.text ?? '' }`
				).not.toMatch( /publish/i )
			);
		} );
	} );

	it.each( [
		[ 'an unknown action', { action: 'image_set', post_id: 7 } ],
		[
			'an invalid post id',
			{ action: CHAT_ACTIONS.SEO_APPLIED, post_id: '7x' },
		],
		[ 'no action', undefined ],
	] )( 'offers nothing for %s', ( _label, action ) => {
		expect( stepsForAction( action ) ).toEqual( {
			message: '',
			steps: [],
		} );
	} );
} );

describe( 'followUpsForReply', () => {
	const long = { role: 'assistant', content: 'a'.repeat( DRAFTABLE_LENGTH ) };
	const next = { id: 9, title: 'Winter plan', type: 'post', edit_link: '' };
	const context = { canDraft: true, nextSeoPost: next };
	const keysFor = ( message, extra = {} ) =>
		followUpsForReply( message, { ...context, ...extra } ).map(
			( s ) => s.key
		);

	it( 'offers a draft and the next post after a long plain answer', () => {
		const steps = followUpsForReply( long, context );

		expect( steps.map( ( s ) => s.key ) ).toEqual( [
			'draft',
			'next_seo',
		] );
		expect( steps[ 1 ].label ).toBe(
			'Write SEO details for ‘Winter plan’'
		);
		expect( steps[ 1 ].prompt.post ).toBe( next );
	} );

	it.each( [
		[ 'the answer is short', { ...long, content: 'Yes.' }, {} ],
		[ 'the person cannot draft', long, { canDraft: false } ],
	] )( 'does not offer a draft when %s', ( _label, message, extra ) => {
		expect( keysFor( message, extra ) ).toEqual( [ 'next_seo' ] );
	} );

	it.each( [
		[ 'the reply used a tool', { ...long, steps: [ {} ] }, {} ],
		[ 'a post is attached', long, { isPostAttached: true } ],
		[ 'a plan is waiting', { ...long, pending_plan: {} }, {} ],
		[ 'a new page is waiting', { ...long, page_card: {} }, {} ],
		[ 'a page change is waiting', { ...long, edit_card: {} }, {} ],
		[ 'a card leads to another screen', { ...long, link_card: {} }, {} ],
		[ 'the reply is an error', { ...long, isError: true }, {} ],
		[ 'credits ran out', { ...long, outOfCredits: true }, {} ],
		[ 'the reply stopped short', { ...long, unfinished: true }, {} ],
		[ 'the person spoke last', { ...long, role: 'user' }, {} ],
	] )( 'offers nothing when %s', ( _label, message, extra ) => {
		expect( keysFor( message, extra ) ).toEqual( [] );
	} );

	it( 'offers the next post after SEO fields are saved, but not the same one', () => {
		const saved = ( id ) => ( {
			...long,
			post_actions: [ { action: CHAT_ACTIONS.SEO_APPLIED, post_id: id } ],
		} );

		expect( keysFor( saved( 7 ) ) ).toEqual( [ 'next_seo' ] );
		expect( keysFor( saved( 9 ) ) ).toEqual( [] );
	} );
} );
