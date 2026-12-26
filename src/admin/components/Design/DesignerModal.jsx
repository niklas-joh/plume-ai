import { useCallback, useEffect, useId, useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { Button, Modal, Spinner } from '@wordpress/components';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../../shared/errors';
import { PHONE_LAYOUT_QUERY, useMediaQuery } from '../../utils/useMediaQuery';
import { designName, designs } from './designs';
import SampleFrame, { SampleThumbnail } from './SampleFrame';
import './designer.css';

const PATH = '/plume/v1/design-choice';
const noop = () => {};

/**
 * Where a design is chosen for the pages Plume makes: each one by name and
 * picture, and a large preview of the one picked. Nothing is kept until "Use
 * this design" is pressed. No AI is called.
 *
 * @example
 * <DesignerModal onUsed={ remember } onClose={ close } />
 *
 * @param {Object}   props
 * @param {string}   [props.selected]     Design picked on opening; the person's own when not given.
 * @param {string}   [props.pageId]       Kept page the designer was opened from.
 * @param {boolean}  [props.changesDraft] Whether choosing redraws a saved draft.
 * @param {Function} props.onUsed         Called with the design and its swatch once kept.
 * @param {Function} props.onClose        Called when the dialog is closed.
 * @return {ReactElement}
 */
export default function DesignerModal( {
	selected: initial,
	pageId,
	changesDraft = false,
	onUsed,
	onClose,
} ) {
	const isPhone = useMediaQuery( PHONE_LAYOUT_QUERY );
	const group = useId();
	const [ choice, setChoice ] = useState( null );
	const [ selected, setSelected ] = useState( initial );
	const [ loadError, setLoadError ] = useState( '' );
	const [ saveError, setSaveError ] = useState( '' );
	const [ isSaving, setIsSaving ] = useState( false );
	// Designs whose sample could not be shown, small or large.
	const [ noThumbnail, setNoThumbnail ] = useState( [] );
	const [ noPreview, setNoPreview ] = useState( [] );
	// Stable, so that a load timeout is not restarted by a render.
	const hideThumbnail = useCallback(
		( look ) => setNoThumbnail( ( before ) => [ ...before, look ] ),
		[]
	);
	const hidePreview = useCallback(
		( look ) => setNoPreview( ( before ) => [ ...before, look ] ),
		[]
	);

	const load = useCallback( () => {
		setLoadError( '' );
		apiFetch( { path: PATH } )
			.then( ( answer ) => {
				setChoice( answer );
				setSelected( ( before ) => before ?? answer.design );
			} )
			.catch( ( e ) =>
				setLoadError(
					getErrorMessage(
						e,
						__( 'The designs could not be loaded.', 'plume' )
					)
				)
			);
	}, [] );
	useEffect( () => {
		load();
	}, [ load ] );

	async function use() {
		setIsSaving( true );
		setSaveError( '' );
		try {
			await apiFetch( {
				path: PATH,
				method: 'POST',
				data: { design: selected, ...( pageId && { page: pageId } ) },
			} );
			onUsed( selected, choice.swatch );
			onClose();
		} catch ( e ) {
			setSaveError(
				getErrorMessage(
					e,
					__(
						'Your choice could not be saved. Please try again.',
						'plume'
					)
				)
			);
			setIsSaving( false );
		}
	}

	const previews = choice?.previews ?? {};
	const hasPreviews = Object.keys( previews ).length > 0;

	return (
		<Modal
			title={ __( 'Choose a design', 'plume' ) }
			className="plume-designer"
			size={
				loadError || ( choice && ! hasPreviews ) ? 'medium' : 'fill'
			}
			isFullScreen={ isPhone }
			// Closing half way through a save would leave the choice in doubt.
			onRequestClose={ () => ! isSaving && onClose() }
		>
			<p className="plume-designer__intro">
				{ __( 'Used when Plume makes a page.', 'plume' ) }
				{ hasPreviews &&
					' ' +
						__(
							'Shown in your theme, with example words.',
							'plume'
						) }
			</p>
			{ loadError && (
				<div className="plume-designer__problem" role="alert">
					<p>{ loadError }</p>
					<Button variant="secondary" onClick={ load }>
						{ __( 'Try again', 'plume' ) }
					</Button>
				</div>
			) }
			{ ! choice && ! loadError && (
				<div className="plume-designer__loading">
					<Spinner />
				</div>
			) }
			{ choice && (
				<div
					className={ `plume-designer__body${
						hasPreviews ? '' : ' plume-designer__body--names'
					}` }
				>
					<fieldset className="plume-designer__list">
						<legend className="screen-reader-text">
							{ __( 'Designs', 'plume' ) }
						</legend>
						{ designs().map( ( { value, label } ) => (
							// The radio is the control; this only widens its target.
							// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
							<div
								key={ value }
								className={ `plume-designer__item${
									selected === value ? ' is-selected' : ''
								}` }
								onClick={ () => setSelected( value ) }
							>
								{ previews[ value ] &&
									! noThumbnail.includes( value ) && (
										<SampleThumbnail
											look={ value }
											url={ previews[ value ] }
											onFail={ hideThumbnail }
										/>
									) }
								<label
									htmlFor={ `${ group }${ value }` }
									className="plume-designer__name"
								>
									<input
										id={ `${ group }${ value }` }
										type="radio"
										name={ group }
										value={ value }
										checked={ selected === value }
										onChange={ () => setSelected( value ) }
									/>
									{ label }
								</label>
							</div>
						) ) }
					</fieldset>
					{ hasPreviews ? (
						<div className="plume-designer__preview">
							{ previews[ selected ] &&
							! noPreview.includes( selected ) ? (
								<SampleFrame
									key={ selected }
									look={ selected }
									url={ previews[ selected ] }
									name={ designName( selected ) }
									showName={ false }
									isPhone={ isPhone }
									onLoaded={ noop }
									onFail={ hidePreview }
								/>
							) : (
								<p role="status">
									{ __(
										'This design could not be previewed.',
										'plume'
									) }
									{ ! changesDraft &&
										' ' +
											__(
												'You will see it on your page before you save it.',
												'plume'
											) }
								</p>
							) }
						</div>
					) : (
						<p className="plume-designer__none">
							{ __(
								'Previews are not available on this site.',
								'plume'
							) }
							{ ! changesDraft &&
								' ' +
									__(
										'You will see the design on your page before you save it.',
										'plume'
									) }
						</p>
					) }
				</div>
			) }
			{ saveError && (
				<p className="plume-designer__error" role="alert">
					{ saveError }
				</p>
			) }
			<div className="plume-designer__footer">
				<p className="plume-designer__note">
					{ __( 'Choosing a design uses no credits.', 'plume' ) }
					{ changesDraft &&
						' ' +
							__(
								'Choosing a design changes the saved draft.',
								'plume'
							) }
				</p>
				<Button
					__next40pxDefaultSize
					variant="tertiary"
					onClick={ onClose }
					disabled={ isSaving }
				>
					{ __( 'Cancel', 'plume' ) }
				</Button>
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ use }
					isBusy={ isSaving }
					disabled={ ! choice || isSaving }
					accessibleWhenDisabled
				>
					{ __( 'Use this design', 'plume' ) }
				</Button>
			</div>
		</Modal>
	);
}
