import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Spinner,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { Cost, leadOf, Shape, Stage, TodayStage, Why } from '../parts';
import { ReadStart, Understood } from './Read';

const LIMIT = 600;

// Refusals of a reading after which a sentence is the way on.
const TELL = [ 'too_little', 'no_answer' ];

/**
 * The first sentence, then one question at a time.
 *
 * @param {Object}   props
 * @param {Object}   props.state   The set-up.
 * @param {Object}   props.busy    Requests running.
 * @param {string}   props.error   Message of the last failed request.
 * @param {Function} props.send    From useSetup().
 * @param {Function} props.onDone  Called once the last question is passed, with the new state.
 * @param {Function} props.onLost  Called when the plan's request is given up on.
 * @return {ReactElement} Both sides.
 */
export default function Business( {
	state,
	busy,
	error,
	send,
	onDone,
	onLost,
} ) {
	const existing = 'existing' === state.kind;
	const refused = TELL.includes( state.refusal?.code );
	const [ tell, setTell ] = useState( refused );
	// The page shown on the right, '' for the homepage.
	const [ url, setUrl ] = useState( '' );
	// Reading and saying it in a sentence change places without a new state, so
	// the panel moves the focus to the new heading itself.
	const panel = useRef();
	const moved = useRef( false );
	const say = ( on ) => {
		moved.current = true;
		setTell( on );
	};
	useEffect( () => {
		if ( refused && ! tell ) {
			say( true );
		}
	}, [ refused, tell ] );
	useEffect( () => {
		if ( moved.current ) {
			moved.current = false;
			panel.current.querySelector( 'h1' ).focus();
		}
	}, [ tell ] );

	// Why the last request was refused, and the way on where the screen has none.
	const why = (
		<>
			<Why refusal={ state.refusal } error={ error } />
			{ [ 'not_seen', 'not_offered' ].includes( state.refusal?.code ) && (
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					href={ state.refusal.url }
				>
					{ __( 'Open chat', 'plume-pro' ) }
				</Button>
			) }
		</>
	);
	// Under a foot that stays in view it would be out of sight, so it goes in it.
	let whyBelow = why;

	let screen;
	// A site that has pages stands beside the panel as it is today, so that
	// nothing there looks like somebody else's.
	let asking = true;
	if ( state.pages.length && state.read && ! state.understood ) {
		asking = false;
		screen = (
			<Understood
				state={ state }
				busy={ busy }
				send={ send }
				onDone={ onDone }
				onShow={ setUrl }
			/>
		);
	} else if ( state.pages.length ) {
		screen = (
			<Questions
				state={ state }
				busy={ busy }
				send={ send }
				onDone={ onDone }
			/>
		);
	} else if (
		existing &&
		! busy.plan &&
		( busy.read ||
			( state.planning && ! state.sentence ) ||
			( ! tell && ! state.sentence && state.site?.can_read ) )
	) {
		asking = false;
		whyBelow = null;
		screen = (
			<ReadStart
				state={ state }
				busy={ busy }
				send={ send }
				onLost={ onLost }
				onTell={ () => say( true ) }
			>
				{ why }
			</ReadStart>
		);
	} else {
		screen = (
			<Sentence
				state={ state }
				busy={ busy }
				send={ send }
				onLost={ onLost }
				onBack={
					existing && state.site?.can_read && ! refused
						? () => say( false )
						: null
				}
			/>
		);
	}

	return (
		<>
			{ /* A short question keeps its buttons right below the answer. */ }
			<section
				ref={ panel }
				className={ `plume-setup__panel${
					asking ? ' is-asking' : ''
				}` }
			>
				{ screen }
				{ whyBelow }
			</section>
			{ existing ? (
				<TodayStage state={ state } url={ url } onGo={ setUrl } />
			) : (
				<Stage label={ __( 'Your homepage', 'plume-pro' ) }>
					<Shape
						text={ __(
							'Your homepage takes shape here',
							'plume-pro'
						) }
						sample={ state.sample }
						sameOrigin={ state.frame_same_origin }
					/>
				</Stage>
			) }
		</>
	);
}

function Sentence( { state, busy, send, onLost, onBack } ) {
	const [ sentence, setSentence ] = useState( state.sentence );

	if ( busy.plan || state.planning ) {
		return (
			<>
				<h1 tabIndex={ -1 }>{ __( 'One moment', 'plume-pro' ) }</h1>
				<p role="status">
					<Spinner />
					{ __( 'Planning your pages', 'plume-pro' ) }
				</p>
			</>
		);
	}

	return (
		<form
			onSubmit={ async ( event ) => {
				event.preventDefault();
				const got = await send( 'plan', { data: { sentence } } );
				if ( got?.lost ) {
					onLost();
				}
			} }
		>
			<h1 tabIndex={ -1 }>
				{ __( 'Tell me about your business', 'plume-pro' ) }
			</h1>
			<TextareaControl
				__nextHasNoMarginBottom
				className="plume-setup-field"
				label={ __( 'Your business, in a sentence', 'plume-pro' ) }
				hideLabelFromVision
				placeholder={ __(
					'We are a plant nursery in Ely, and we plan and plant gardens for people.',
					'plume-pro'
				) }
				maxLength={ LIMIT }
				rows={ 4 }
				value={ sentence }
				onChange={ setSentence }
			/>
			{ state.note && <p>{ state.note }</p> }
			<div className="plume-setup__foot">
				<Cost
					state={ state }
					estimate={ state.site?.plan_estimate ?? state.estimate }
				/>
				<Button __next40pxDefaultSize variant="primary" type="submit">
					{ __( 'Carry on', 'plume-pro' ) }
				</Button>
				{ onBack && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ onBack }
					>
						{ __( 'Back', 'plume-pro' ) }
					</Button>
				) }
			</div>
		</form>
	);
}

function Questions( { state, busy, send, onDone } ) {
	const { questions, answers } = state;
	const [ index, setIndex ] = useState( () => {
		const first = questions.findIndex(
			( q ) => undefined === answers[ q.id ]
		);
		return first < 0 ? questions.length - 1 : first;
	} );
	// Skip and Back show another question without a new state, so the question
	// itself takes the focus. Not on arriving.
	const moved = useRef( false );
	const go = ( to ) => {
		moved.current = true;
		setIndex( to );
	};
	const question = questions[ index ];
	const last = index === questions.length - 1;

	// `value` undefined keeps what is there; '' takes an answer back.
	const answer = async ( value ) => {
		if ( undefined === value && ! last ) {
			go( index + 1 );
			return;
		}
		const got = await send( 'answer', {
			path: '/answers',
			data: {
				version: state.version,
				answers: { [ question.id ]: value ?? {} },
			},
		} );
		if ( got?.answer ) {
			if ( last ) {
				onDone( got.answer );
			} else {
				go( index + 1 );
			}
		}
	};

	return (
		<>
			<p className="plume-setup__count">
				{ sprintf(
					/* translators: 1: number of this question, 2: how many there are. */
					__( 'Question %1$d of %2$d', 'plume-pro' ),
					index + 1,
					questions.length
				) }
			</p>
			<Question
				key={ question.id }
				question={ question }
				given={ answers[ question.id ] }
				busy={ busy.answer }
				state={ state }
				onAnswer={ answer }
				focus={ moved.current }
				last={ last }
			>
				{ index > 0 && (
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ () => go( index - 1 ) }
					>
						{ __( 'Back', 'plume-pro' ) }
					</Button>
				) }
			</Question>
		</>
	);
}

function Question( {
	question,
	given,
	busy,
	state,
	onAnswer,
	focus,
	last,
	children,
} ) {
	const title = useRef( null );
	// Once, as the question is new each time.
	// eslint-disable-next-line react-hooks/exhaustive-deps
	useEffect( () => void ( focus && title.current.focus() ), [] );
	const [ text, setText ] = useState(
		'box' === question.type ? ( given ?? '' ) : ''
	);
	const [ fields, setFields ] = useState(
		'boxes' === question.type ? { ...given } : {}
	);

	const boxes = 'boxes' === question.type;
	const existing = 'existing' === state.kind;
	// The last answer has the first page written, so its price stands here.
	const paid = ( existing ? last : boxes ) && state.can.write && (
		<>
			{ existing && ! state.read && (
				<p className="plume-setup__cost">
					{ sprintf(
						/* translators: %s: title of the homepage. */
						__(
							'The words on %s go to the AI you chose.',
							'plume-pro'
						),
						leadOf( state )?.title
					) }
				</p>
			) }
			<Cost
				state={ state }
				estimate={ existing ? state.estimate : state.page_estimate }
			/>
		</>
	);

	const skip = (
		<Button
			__next40pxDefaultSize
			variant="tertiary"
			onClick={ () =>
				onAnswer( 'boxes' === question.type ? undefined : given && '' )
			}
		>
			{ __( 'Skip', 'plume-pro' ) }
		</Button>
	);

	if ( 'choice' === question.type ) {
		return (
			<>
				<h1 ref={ title } tabIndex={ -1 }>
					{ question.ask }
				</h1>
				<div className="plume-setup-chips">
					{ question.choices.map( ( choice ) => (
						<Button
							key={ choice.id }
							isPressed={ given === choice.id }
							onClick={ () => onAnswer( choice.id ) }
						>
							{ choice.label }
						</Button>
					) ) }
				</div>
				<div className="plume-setup__foot">
					{ paid }
					{ skip }
					{ children }
				</div>
			</>
		);
	}

	return (
		<form
			onSubmit={ ( event ) => {
				event.preventDefault();
				onAnswer(
					boxes
						? Object.fromEntries(
								question.fields.map( ( field ) => [
									field.id,
									fields[ field.id ] ?? '',
								] )
							)
						: text
				);
			} }
		>
			<h1 ref={ title } tabIndex={ -1 }>
				{ question.ask }
			</h1>
			{ boxes ? (
				question.fields.map( ( field ) => (
					<TextControl
						__nextHasNoMarginBottom
						__next40pxDefaultSize
						className="plume-setup-field"
						key={ field.id }
						label={ field.label }
						maxLength={ LIMIT }
						value={ fields[ field.id ] ?? '' }
						onChange={ ( value ) =>
							setFields( { ...fields, [ field.id ]: value } )
						}
					/>
				) )
			) : (
				<TextareaControl
					__nextHasNoMarginBottom
					className="plume-setup-field"
					label={ question.ask }
					hideLabelFromVision
					placeholder={ question.example }
					maxLength={ LIMIT }
					rows={ 4 }
					value={ text }
					onChange={ setText }
				/>
			) }
			<div className="plume-setup__foot">
				{ paid }
				<Button
					__next40pxDefaultSize
					variant="primary"
					type="submit"
					isBusy={ busy }
				>
					{ busy
						? __( 'Saving…', 'plume-pro' )
						: __( 'Carry on', 'plume-pro' ) }
				</Button>
				{ skip }
				{ children }
			</div>
		</form>
	);
}
