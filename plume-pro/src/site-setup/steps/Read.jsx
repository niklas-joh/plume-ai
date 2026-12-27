import { createInterpolateElement, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Spinner,
	TextareaControl,
	TextControl,
} from '@wordpress/components';
import { Cost, Row } from '../parts';

// The fixed questions' contact details, which are sent together as one answer.
const CONTACTS = [ 'email', 'phone', 'address', 'hours' ];

// Page titles listed before "and more" is pressed.
const SHOWN = 5;

const LIMIT = 600;

/**
 * "Shall I read your site first?", and the wait while it is read.
 *
 * @example
 * <ReadStart state={ state } busy={ busy } send={ send } onLost={ recover } onTell={ tell } />
 *
 * @param {Object}   props
 * @param {Object}   props.state  The set-up, with `site`.
 * @param {Object}   props.busy   Requests running.
 * @param {Function} props.send   From useSetup().
 * @param {Function} props.onLost Called when the request is given up on.
 * @param {Function} props.onTell On to saying it in a sentence.
 * @param {Object}   props.children Why the last reading was refused.
 * @return {ReactElement} The panel's content.
 */
export function ReadStart( { state, busy, send, onLost, onTell, children } ) {
	const [ all, setAll ] = useState( false );
	const pages = state.site?.pages ?? [];
	const more = all ? 0 : Math.max( 0, pages.length - SHOWN );

	if ( busy.read || state.planning ) {
		return (
			<>
				<h1 tabIndex={ -1 }>
					{ __( 'Reading your site', 'plume-pro' ) }
				</h1>
				<p role="status">
					<Spinner />
				</p>
			</>
		);
	}

	return (
		<>
			<h1 tabIndex={ -1 }>
				{ __( 'Shall I read your site first?', 'plume-pro' ) }
			</h1>
			<ul className="plume-setup-rows">
				{ ( more ? pages.slice( 0, SHOWN ) : pages ).map( ( page ) => (
					<Row key={ page.url } title={ page.title } />
				) ) }
			</ul>
			{ more > 0 && (
				<Button
					className="plume-setup-add"
					variant="link"
					onClick={ () => setAll( true ) }
				>
					{ sprintf(
						/* translators: %d: number of further pages. */
						__( 'and %d more', 'plume-pro' ),
						more
					) }
				</Button>
			) }
			{ state.site?.home_note && <p>{ state.site.home_note }</p> }
			{ state.note && <p>{ state.note }</p> }
			<div className="plume-setup__foot">
				{ children }
				<p className="plume-setup__cost">
					{ __( 'Nothing changes until you publish.', 'plume-pro' ) }
				</p>
				<p className="plume-setup__cost">
					{ __(
						'The words on these pages go to the AI you chose.',
						'plume-pro'
					) }
				</p>
				<Cost state={ state } estimate={ state.site?.estimate } />
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ async () => {
						const got = await send( 'read', { path: '/read' } );
						if ( got?.lost ) {
							onLost();
						}
					} }
				>
					{ __( 'Read my site', 'plume-pro' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onTell }
				>
					{ __( 'I’d rather tell you', 'plume-pro' ) }
				</Button>
			</div>
		</>
	);
}

/**
 * "Here is what I understood": the sentence, what was found with its page, and
 * the contact details, all open to change.
 *
 * @example
 * <Understood state={ state } busy={ busy } send={ send } onDone={ write } onShow={ setUrl } />
 *
 * @param {Object}   props
 * @param {Object}   props.state  The set-up, with `found`.
 * @param {Object}   props.busy   Requests running.
 * @param {Function} props.send   From useSetup().
 * @param {Function} props.onDone Called with the new state when no question is left.
 * @param {Function} props.onShow Called with the address of a page to show beside.
 * @return {ReactElement} The panel's content.
 */
export function Understood( { state, busy, send, onDone, onShow } ) {
	const [ sentence, setSentence ] = useState( state.sentence );
	const [ values, setValues ] = useState( () =>
		Object.fromEntries(
			state.found.map( ( one ) => [ one.id, one.value ] )
		)
	);

	const confirm = async ( event ) => {
		event.preventDefault();
		const answers = { reach: {} };
		Object.entries( values ).forEach( ( [ id, value ] ) => {
			if ( CONTACTS.includes( id ) ) {
				answers.reach[ id ] = value;
			} else {
				answers[ id ] = value;
			}
		} );
		const got = await send( 'answer', {
			path: '/answers',
			data: { version: state.version, sentence, answers },
		} );
		if ( got?.answer && 'design' === got.answer.step ) {
			onDone( got.answer );
		}
	};

	return (
		<form onSubmit={ confirm }>
			<h1 tabIndex={ -1 }>
				{ __( 'Here is what I understood', 'plume-pro' ) }
			</h1>
			<TextareaControl
				__nextHasNoMarginBottom
				className="plume-setup-field"
				label={ __( 'Your business, in a sentence', 'plume-pro' ) }
				hideLabelFromVision
				dir="auto"
				maxLength={ LIMIT }
				rows={ 3 }
				value={ sentence }
				onChange={ setSentence }
			/>
			{ state.found.map( ( one ) => {
				const Field = CONTACTS.includes( one.id )
					? TextControl
					: TextareaControl;
				return (
					<div key={ one.id } className="plume-setup-found">
						<Field
							__nextHasNoMarginBottom
							__next40pxDefaultSize
							className="plume-setup-field"
							label={ one.label }
							aria-label={
								one.from
									? sprintf(
											/* translators: 1: what the box holds, such as Phone. 2: page title. */
											__(
												'%1$s, from %2$s',
												'plume-pro'
											),
											one.label,
											one.from.title
										)
									: undefined
							}
							// Right to left would turn a number's groups round.
							dir={ 'phone' === one.id ? 'ltr' : 'auto' }
							rows={ 2 }
							maxLength={ LIMIT }
							value={ values[ one.id ] ?? '' }
							onChange={ ( value ) =>
								setValues( { ...values, [ one.id ]: value } )
							}
						/>
						{ one.from && (
							<p className="plume-setup-found__from">
								{ createInterpolateElement(
									sprintf(
										/* translators: %s: page title, a link. */
										__(
											'from <page>%s</page>',
											'plume-pro'
										),
										one.from.title
									),
									{
										page: (
											<Button
												variant="link"
												onClick={ () =>
													onShow( one.from.url )
												}
											/>
										),
									}
								) }
							</p>
						) }
					</div>
				);
			} ) }
			<div className="plume-setup__foot has-more">
				{ ! state.questions.length && state.can.write && (
					<Cost state={ state } estimate={ state.estimate } />
				) }
				<Button
					__next40pxDefaultSize
					variant="primary"
					type="submit"
					isBusy={ busy.answer }
				>
					{ __( 'That’s right', 'plume-pro' ) }
				</Button>
			</div>
		</form>
	);
}
