import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import {
	Button,
	Notice,
	RadioControl,
	TextControl,
} from '@wordpress/components';

const LABELS = {
	address: () => [
		__( 'Old address', 'plume-pro' ),
		__( 'New address', 'plume-pro' ),
	],
	phone: () => [
		__( 'Old phone number', 'plume-pro' ),
		__( 'New phone number', 'plume-pro' ),
	],
	email: () => [
		__( 'Old email address', 'plume-pro' ),
		__( 'New email address', 'plume-pro' ),
	],
};

/**
 * Asks what is changing, or for what the chat did not give.
 *
 * @example
 * <Ask view={ view } busy={ false } onFind={ ( data ) => send( 'find', data ) } />
 *
 * @param {Object}   props
 * @param {Object}   props.view   The view. At the step `ask` it says what is missing.
 * @param {boolean}  props.busy   Whether a search is running.
 * @param {Function} props.onFind Called with `{ kind, old, new, final }`.
 * @return {ReactElement} The form.
 */
export default function Ask( { view, busy, onFind } ) {
	const asked = 'ask' === view.step ? view.ask : null;
	const [ kind, setKind ] = useState( view.kind ?? 'address' );
	const [ from, setFrom ] = useState( asked ? view.from : '' );
	const [ to, setTo ] = useState( asked ? view.to : '' );
	const [ oldLabel, newLabel ] = LABELS[ kind ]();
	const same = view.kind === kind;

	return (
		<form
			className="plume-words-ask"
			onSubmit={ ( event ) => {
				event.preventDefault();
				onFind( {
					kind,
					old: from,
					new: to,
					// The question about the new one has been seen, so it is not asked twice.
					final: 'to' === asked?.field && same,
				} );
			} }
		>
			<RadioControl
				label={ __( 'What is changing?', 'plume-pro' ) }
				selected={ kind }
				options={ [
					{ value: 'address', label: __( 'Address', 'plume-pro' ) },
					{
						value: 'phone',
						label: __( 'Phone number', 'plume-pro' ),
					},
					{
						value: 'email',
						label: __( 'Email address', 'plume-pro' ),
					},
				] }
				onChange={ setKind }
			/>
			{ asked?.problem && same && (
				<Notice status="warning" isDismissible={ false }>
					{ asked.problem }
				</Notice>
			) }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				className="plume-words-field"
				label={ oldLabel }
				value={ from }
				onChange={ setFrom }
			/>
			{ same && !! asked?.candidates.length && (
				<div className="plume-words-ask__found">
					<span>{ __( 'On your site:', 'plume-pro' ) }</span>
					{ asked.candidates.map( ( candidate ) => (
						<Button
							key={ candidate }
							variant="secondary"
							onClick={ () => setFrom( candidate ) }
						>
							{ candidate }
						</Button>
					) ) }
				</div>
			) }
			<TextControl
				__nextHasNoMarginBottom
				__next40pxDefaultSize
				className="plume-words-field"
				label={ newLabel }
				value={ to }
				onChange={ setTo }
			/>
			<Button
				variant="primary"
				type="submit"
				isBusy={ busy }
				disabled={ busy }
			>
				{ __( 'Find it', 'plume-pro' ) }
			</Button>
		</form>
	);
}
