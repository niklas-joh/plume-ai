import draftChoices, {
	pickerStart,
} from '../../src/admin/components/Chat/draftChoices';

const ids = ( choices ) => choices.others.map( ( { id } ) => id );

describe( 'how a new post draft can be saved', () => {
	beforeEach( () => {
		jest.useFakeTimers().setSystemTime(
			new Date( '2027-01-10T12:00:00Z' )
		);
	} );

	afterEach( () => jest.useRealTimers() );

	it( 'saves as a draft unless something else was asked for', () => {
		const choices = draftChoices( { post_status: 'draft' }, true );

		expect( choices.main.id ).toBe( 'draft' );
		expect( ids( choices ) ).toEqual( [ 'publish', 'schedule', 'review' ] );
	} );

	it( 'leads with the status the draft was proposed with', () => {
		expect( draftChoices( { post_status: 'publish' }, true ).main ).toEqual(
			{ id: 'publish', label: 'Publish', date: '' }
		);
		expect( draftChoices( { post_status: 'pending' }, true ).main.id ).toBe(
			'review'
		);
	} );

	it( 'leads with scheduling for the day that was asked for, and keeps another day in the menu', () => {
		const choices = draftChoices(
			{ post_status: 'draft', suggested_date: '2027-01-15T09:30' },
			true
		);

		expect( choices.main ).toEqual( {
			id: 'schedule',
			label: 'Schedule for 15 January 2027 09:30',
			date: '2027-01-15T09:30',
		} );
		expect( ids( choices ) ).toEqual( [
			'draft',
			'publish',
			'schedule',
			'review',
		] );
	} );

	it( 'forgets a day that has passed', () => {
		const choices = draftChoices(
			{ post_status: 'draft', suggested_date: '2027-01-09T09:30' },
			true
		);

		expect( choices.main.id ).toBe( 'draft' );
		expect( pickerStart( '2027-01-09T09:30' ) ).toBe(
			'2027-01-11T09:00:00'
		);
	} );

	it( 'offers no publishing or scheduling to someone who may not publish', () => {
		const choices = draftChoices(
			{ post_status: 'publish', suggested_date: '2027-01-15T09:30' },
			false
		);

		expect( choices.main.id ).toBe( 'draft' );
		expect( ids( choices ) ).toEqual( [ 'review' ] );
	} );
} );
