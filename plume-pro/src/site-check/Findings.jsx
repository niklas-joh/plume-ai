/* What the check found, what was put right, and the way back. */

import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import { Button, Notice } from '@wordpress/components';
import LinkRow from './LinkRow';
import PageRow from './PageRow';
import { LinkPreview, SearchPreview } from './Previews';
import {
	BATCH,
	choiceFor,
	costOf,
	textFor,
	toSave,
	unwritten,
	writeAllLabel,
} from './choices';

/**
 * The heading, which never says more than was done or found.
 *
 * @param {number} put  Changes made from this check.
 * @param {number} left Things still listed.
 * @return {string} The heading.
 */
export const headingOf = ( put, left ) => {
	if ( put && left ) {
		return sprintf(
			/* translators: 1: things put right, 2: things left. */
			__( '%1$d put right, %2$d left', 'plume-pro' ),
			put,
			left
		);
	}
	if ( put ) {
		return sprintf(
			/* translators: %d: things put right. */
			_n( '%d put right', '%d put right', put, 'plume-pro' ),
			put
		);
	}
	return left
		? sprintf(
				/* translators: %d: a number of things. */
				_n(
					'%d thing to put right',
					'%d things to put right',
					left,
					'plume-pro'
				),
				left
			)
		: __( 'Nothing new found', 'plume-pro' );
};

/**
 * One line for each page or place something was put right on.
 *
 * @param {Object[]} items The changes made.
 * @return {Object[]} `title` and `what`, in words.
 */
const putRight = ( items ) => {
	const places = new Map();
	items.forEach( ( item ) => {
		const key = `${ item.title }|${ item.url }`;
		const place = places.get( key ) ?? { key, title: item.title };
		place[ item.what ] = true;
		places.set( key, place );
	} );

	return [ ...places.values() ].map( ( place ) => {
		let what = __( 'New description', 'plume-pro' );
		if ( place.link ) {
			what = place.description
				? __( 'Link and description put right', 'plume-pro' )
				: __( 'Link put right', 'plume-pro' );
		}
		return { key: place.key, title: place.title, what };
	} );
};

const whyLeft = ( item ) => {
	if ( 'edited' === item.status ) {
		return __(
			'Left as it is, because it was changed since.',
			'plume-pro'
		);
	}
	if ( 'held' === item.status ) {
		return __( 'Could not be put back.', 'plume-pro' );
	}
	return 'changed' === item.reason
		? __( 'Not changed: it was edited since the check.', 'plume-pro' )
		: __( 'Could not be changed.', 'plume-pro' );
};

/**
 * Why a description was not saved.
 *
 * @param {string} [why] The reason given.
 * @return {string} In words, or ''.
 */
const whyNotSaved = ( why ) => {
	if ( 'changed' === why ) {
		return __( 'This page has a description now.', 'plume-pro' );
	}
	return 'long' === why
		? __( 'Too long. Shorten it and save again.', 'plume-pro' )
		: '';
};

/**
 * The findings to decide about, with the chosen one shown beside the list.
 *
 * @example
 * <Findings view={ view } busy="" send={ send } write={ write } check={ check } />
 *
 * @param {Object}   props
 * @param {Object}   props.view  The view, at the status `ready`.
 * @param {string}   props.busy  What is running.
 * @param {Function} props.send  From useCheck().
 * @param {Function} props.write From useCheck().
 * @param {Function} props.check From useCheck().
 * @return {ReactElement} The panel and the preview.
 */
export default function Findings( { view, busy, send, write, check } ) {
	const [ choices, setChoices ] = useState( {} );
	const [ texts, setTexts ] = useState( {} );
	const [ chosen, setChosen ] = useState( '' );
	const [ writing, setWriting ] = useState( 0 );
	const [ errors, setErrors ] = useState( {} );
	const [ refused, setRefused ] = useState( {} );
	const [ stopped, setStopped ] = useState( '' );
	const panel = useRef( null );
	const shown = useRef( true );
	const typed = useRef( texts );
	typed.current = texts;

	// Writing the rest stops with the screen: nobody would see what was being paid for.
	useEffect( () => {
		shown.current = true;
		return () => {
			shown.current = false;
		};
	}, [] );

	const links = view.links;
	const pages = view.hidden ? [] : view.pages;
	const current = view.changed.items.filter( ( item ) => item.current );
	const done = current.filter( ( item ) => 'done' === item.status );
	const trouble = current.filter( ( item ) =>
		[ 'edited', 'held', 'skipped' ].includes( item.status )
	);
	const put = done.reduce( ( sum, item ) => sum + item.count, 0 );
	const save = toSave( links, pages, choices, texts );
	const blank = unwritten( pages, texts );
	const stuck = !! view.blocked || !! view.readOnly;
	const writes = view.write && view.connected && ! stuck;
	const writeRest = writes && blank.length > 0 && blank.length < pages.length;
	const disabled = !! busy || !! writing || stuck;

	const link =
		links.find( ( row ) => row.key === chosen ) ??
		( pages.some( ( page ) => `d_${ page.id }` === chosen )
			? null
			: links[ 0 ] );
	const page = link
		? null
		: ( pages.find( ( one ) => `d_${ one.id }` === chosen ) ?? pages[ 0 ] );

	const writeOne = async ( id, again ) => {
		setWriting( id );
		setErrors( ( now ) => ( { ...now, [ id ]: '' } ) );
		const answer = await write( id, again );
		setWriting( 0 );
		if ( answer.error ) {
			setErrors( ( now ) => ( { ...now, [ id ]: answer.error } ) );
			return answer.code ?? '';
		}
		setTexts( ( now ) => ( {
			...now,
			[ id ]: { text: answer.text, ticked: true },
		} ) );
		return true;
	};

	const writeAll = async () => {
		setStopped( '' );
		let written = 0;
		for ( const one of blank.slice( 0, BATCH ) ) {
			if ( ! shown.current ) {
				return;
			}
			// Somebody may have typed one while the others were being written.
			if ( textFor( one, typed.current[ one.id ] ).text.trim() ) {
				continue;
			}
			setChosen( `d_${ one.id }` );
			const result = await writeOne( one.id, false );
			// Somebody else gave it a description meanwhile: it says so on the row, and the rest go on.
			if ( 'changed' === result ) {
				continue;
			}
			if ( true !== result ) {
				setStopped(
					sprintf(
						/* translators: %d: pages written before an error. */
						_n(
							'Stopped after writing %d page. It is kept.',
							'Stopped after writing %d pages. They are kept.',
							written,
							'plume-pro'
						),
						written
					)
				);
				return;
			}
			written++;
		}
	};

	const saveAll = async () => {
		setStopped( '' );
		const answer = await send( 'save', {
			choices: save.choices,
			descriptions: save.descriptions,
		} );
		if ( ! answer ) {
			return;
		}
		// What was done is said at the top, so the list goes back there.
		if ( panel.current ) {
			panel.current.scrollTop = 0;
			if ( panel.current.getBoundingClientRect().top < 0 ) {
				panel.current.scrollIntoView();
			}
		}
		const left = answer.refused ?? {};
		setRefused( left );
		const forget = ( now, keys ) =>
			Object.fromEntries(
				Object.entries( now ).filter(
					( [ key ] ) => ! keys.includes( key )
				)
			);
		setChoices( ( now ) =>
			forget(
				now,
				Object.keys( save.choices ).filter( ( key ) => ! left[ key ] )
			)
		);
		setTexts( ( now ) =>
			forget(
				now,
				Object.keys( save.descriptions ).filter(
					( id ) => ! left[ `d_${ id }` ]
				)
			)
		);
	};

	const open = ( key ) => () => setChosen( key );

	// Opening a page without pressing "Write it" starts with what somebody already wrote for it,
	// unticked: nothing is saved that nobody chose.
	const openPage = ( one ) => () => {
		setChosen( `d_${ one.id }` );
		if ( ! textFor( one, texts[ one.id ] ).text && one.excerpt ) {
			setTexts( ( now ) => ( {
				...now,
				[ one.id ]: {
					text: one.excerpt.slice( 0, 500 ),
					ticked: false,
				},
			} ) );
		}
	};

	const linkList = ( some ) => (
		<ul className="plume-words-rows">
			{ some.map( ( row ) => (
				<LinkRow
					key={ row.key }
					row={ row }
					chosen={ choiceFor( row, choices[ row.key ] ) }
					open={ row.key === link?.key }
					refused={ refused[ row.key ] }
					disabled={ disabled }
					check={ check }
					onOpen={ open( row.key ) }
					onChoose={ ( choice ) =>
						setChoices( ( now ) => ( {
							...now,
							[ row.key ]: choice,
						} ) )
					}
					onLeave={ () => send( 'leave', { key: row.key } ) }
				/>
			) ) }
		</ul>
	);

	const recent = links.filter( ( row ) => ! row.old );
	const old = links.filter( ( row ) => row.old );
	const alone = ! link?.url && ! page;

	return (
		<>
			<div
				className={ `plume-words__panel${ alone ? ' is-alone' : '' }` }
				ref={ panel }
			>
				<h1>{ headingOf( put, links.length + pages.length ) }</h1>
				{ !! done.length && (
					<ul className="plume-words-rows">
						{ putRight( done ).map( ( one ) => (
							<li key={ one.key } className="plume-words-row">
								<span
									className="plume-words-row__tick"
									aria-hidden="true"
								>
									✓
								</span>
								<div className="plume-words-row__text">
									<p className="plume-words-row__title">
										<strong>{ one.title }</strong>
									</p>
									<p>{ one.what }</p>
								</div>
							</li>
						) ) }
					</ul>
				) }
				{ !! trouble.length && (
					<Notice status="warning" isDismissible={ false }>
						<ul>
							{ trouble.map( ( item, index ) => (
								<li key={ index }>
									<a href={ item.url }>{ item.title }</a>:{ ' ' }
									{ whyLeft( item ) }
								</li>
							) ) }
						</ul>
					</Notice>
				) }
				{ view.changed.more && (
					<Notice status="warning" isDismissible={ false }>
						{ __(
							'Some changes did not finish. Put everything back, then try again.',
							'plume-pro'
						) }
					</Notice>
				) }
				{ !! links.length && (
					<>
						<h2>
							{ sprintf(
								/* translators: %d: a number of links. */
								_n(
									'%d dead link',
									'%d dead links',
									links.length,
									'plume-pro'
								),
								links.length
							) }
						</h2>
						{ linkList( recent ) }
						{ !! old.length && (
							<details className="plume-check-fold">
								<summary>
									{ sprintf(
										/* translators: %d: a number of links. */
										_n(
											'%d in a post older than two years',
											'%d in posts older than two years',
											old.length,
											'plume-pro'
										),
										old.length
									) }
								</summary>
								{ linkList( old ) }
							</details>
						) }
					</>
				) }
				{ ( view.footer || view.changed.footer ) && (
					<p className="plume-words-note">
						{ __(
							'The footer needs an administrator.',
							'plume-pro'
						) }
					</p>
				) }
				{ view.hidden ? (
					<p className="plume-words-note">
						<a href={ view.hidden }>
							{ __(
								'Your site is hidden from search engines',
								'plume-pro'
							) }
						</a>
					</p>
				) : (
					!! pages.length && (
						<>
							<h2>
								{ sprintf(
									/* translators: %d: a number of pages. */
									_n(
										'%d page without a search description',
										'%d pages without a search description',
										pages.length,
										'plume-pro'
									),
									pages.length
								) }
							</h2>
							{ view.write && ! view.connected && (
								<p className="plume-words-note">
									{ view.settingsUrl ? (
										<a href={ view.settingsUrl }>
											{ __(
												'Connect an AI to have these written',
												'plume-pro'
											) }
										</a>
									) : (
										__(
											'No AI is connected to write these.',
											'plume-pro'
										)
									) }
								</p>
							) }
							<ul className="plume-words-rows">
								{ pages.map( ( one ) => (
									<PageRow
										key={ one.id }
										page={ one }
										value={ textFor(
											one,
											texts[ one.id ]
										) }
										open={ one.id === page?.id }
										writable={ writes && one.readable }
										credits={ view.credits }
										writing={ writing === one.id }
										error={
											errors[ one.id ] ||
											whyNotSaved(
												refused[ `d_${ one.id }` ]
											)
										}
										disabled={ disabled }
										onOpen={ openPage( one ) }
										onShow={ open( `d_${ one.id }` ) }
										onType={ ( value ) =>
											setTexts( ( now ) => ( {
												...now,
												[ one.id ]: value,
											} ) )
										}
										onWrite={ ( again ) => {
											setStopped( '' );
											setChosen( `d_${ one.id }` );
											writeOne( one.id, again );
										} }
										onLeave={ () =>
											send( 'leave', {
												key: `d_${ one.id }`,
											} )
										}
									/>
								) ) }
							</ul>
						</>
					)
				) }
				{ view.unprinted && (
					<p className="plume-words-note">
						<a href={ view.unprinted }>
							{ __(
								'Turn on search descriptions to check them too',
								'plume-pro'
							) }
						</a>
					</p>
				) }
				{ ! view.outside && (
					<p className="plume-words-note">
						{ __(
							'Links to other sites could not be checked here.',
							'plume-pro'
						) }
					</p>
				) }
				{ view.capped && (
					<p className="plume-words-note">
						{ __(
							'The check stopped at its limit, so part of the site was not looked at.',
							'plume-pro'
						) }
					</p>
				) }
				{ view.pagesCapped && (
					<p className="plume-words-note">
						{ __(
							'The check stopped at its limit, so some pages without a search description may not be listed.',
							'plume-pro'
						) }
					</p>
				) }
				<Looked view={ view } />
				{ stopped && (
					<p className="plume-check-warning" role="alert">
						{ stopped }
					</p>
				) }
				{ view.changed.back && (
					<div className="plume-check-back">
						<Button
							variant="secondary"
							isBusy={ 'put-back' === busy }
							disabled={ !! busy || !! writing }
							onClick={ () => send( 'put-back' ) }
						>
							{ __( 'Put everything back', 'plume-pro' ) }
						</Button>
					</div>
				) }
				{ ( !! save.count || writeRest ) && (
					<div className="plume-words__foot">
						<Button
							variant="primary"
							isBusy={ 'save' === busy }
							disabled={ ! save.count || disabled }
							onClick={ saveAll }
						>
							{ save.count
								? sprintf(
										/* translators: %d: a number of changes. */
										_n(
											'Save %d change',
											'Save %d changes',
											save.count,
											'plume-pro'
										),
										save.count
									)
								: __( 'Save changes', 'plume-pro' ) }
						</Button>
						{ writeRest && (
							<>
								<Button
									variant="secondary"
									disabled={ disabled }
									onClick={ writeAll }
								>
									{ writeAllLabel( blank.length ) }
								</Button>
								<span className="plume-words__cost">
									{ costOf(
										view.credits *
											Math.min( blank.length, BATCH )
									) }
								</span>
							</>
						) }
					</div>
				) }
			</div>
			{ link?.url && <LinkPreview key={ link.key } row={ link } /> }
			{ page && (
				<SearchPreview
					page={ page }
					text={ textFor( page, texts[ page.id ] ).text }
					site={ view.site }
				/>
			) }
		</>
	);
}

/**
 * How much was looked at, and what could not be.
 *
 * @param {Object} props
 * @param {Object} props.view The view.
 * @return {ReactElement} A folded line.
 */
function Looked( { view } ) {
	const { pages, posts, links } = view.counts;
	const summary = sprintf(
		/* translators: 1: "5 pages", 2: "2 posts", 3: "14 links". */
		__( 'Looked at %1$s, %2$s and %3$s', 'plume-pro' ),
		sprintf(
			/* translators: %d: a number of pages. */
			_n( '%d page', '%d pages', pages, 'plume-pro' ),
			pages
		),
		sprintf(
			/* translators: %d: a number of posts. */
			_n( '%d post', '%d posts', posts, 'plume-pro' ),
			posts
		),
		sprintf(
			/* translators: %d: a number of links. */
			_n( '%d link', '%d links', links, 'plume-pro' ),
			links
		)
	);

	if ( ! view.unchecked.length ) {
		return <p className="plume-words-note">{ summary }</p>;
	}

	return (
		<details className="plume-check-fold">
			<summary>{ summary }</summary>
			<p>{ __( 'These could not be checked:', 'plume-pro' ) }</p>
			<ul>
				{ view.unchecked.map( ( one ) => (
					<li key={ one.url }>
						<a
							href={ one.url }
							target="_blank"
							rel="noreferrer noopener"
						>
							{ one.url }
						</a>
						{ one.title && ` (${ one.title })` }
					</li>
				) ) }
			</ul>
			{ view.unlisted && (
				<p>
					{ __(
						'There are more than are listed here.',
						'plume-pro'
					) }
				</p>
			) }
		</details>
	);
}
