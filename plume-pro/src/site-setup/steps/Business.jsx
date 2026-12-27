import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Spinner,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { Cost, Shape, Stage, Why } from '../parts';

const LIMIT = 600;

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
	return (
		<>
			{ /* A short question keeps its buttons right below the answer. */ }
			<section className="plume-setup__panel is-asking">
				{ state.pages.length ? (
					<Questions
						state={ state }
						busy={ busy }
						send={ send }
						onDone={ onDone }
					/>
				) : (
					<Sentence
						state={ state }
						busy={ busy }
						send={ send }
						onLost={ onLost }
					/>
				) }
				<Why refusal={ state.refusal } error={ error } />
			</section>
			<Stage label={ __( 'Your homepage', 'plume-pro' ) }>
				<Shape
					text={ __( 'Your homepage takes shape here', 'plume-pro' ) }
					sample={ state.sample }
					sameOrigin={ state.frame_same_origin }
				/>
			</Stage>
		</>
	);
}

function Sentence( { state, busy, send, onLost } ) {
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
				<Cost state={ state } estimate={ state.estimate } />
				<Button __next40pxDefaultSize variant="primary" type="submit">
					{ __( 'Carry on', 'plume-pro' ) }
				</Button>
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
					{ skip }
					{ children }
				</div>
			</>
		);
	}

	const boxes = 'boxes' === question.type;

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
				{ boxes && state.can.write && (
					<Cost state={ state } estimate={ state.page_estimate } />
				) }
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
