import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import DesignButton from '../../admin/components/Design/DesignButton';
import DesignerModal from '../../admin/components/Design/DesignerModal';
import './page-design.css';

/**
 * Sections a change of design left alone, by name.
 *
 * @param {Object}   props
 * @param {string[]} props.names Their names.
 * @return {ReactElement|null}
 */
function Left( { names } ) {
	if ( ! names.length ) {
		return null;
	}
	return (
		<>
			<p>{ __( 'Left as they were:', 'plume' ) }</p>
			<ul className="plume-page-design__left">
				{ names.map( ( name, i ) => (
					// Two sections can have the same name, so it cannot be the key.
					<li key={ i }>{ name }</li>
				) ) }
			</ul>
		</>
	);
}

/**
 * What the panel says once the page's design has been changed.
 *
 * @param {boolean} isDirty Whether the page has unsaved changes.
 * @return {string} With a place for the design's name.
 */
const status = ( isDirty ) =>
	isDirty
		? /* translators: %s: name of a page design, such as Mosaic. */
			__( 'Changed to %s. Not saved yet.', 'plume' )
		: /* translators: %s: name of a page design, such as Mosaic. */
			__( 'Changed to %s and saved.', 'plume' );

/**
 * The button naming the page's design, and the window to choose another.
 *
 * @example
 * <DesignControl data={ window.plumeData.pageDesign } change={ change } />
 *
 * @param {Object} props
 * @param {Object} props.data   What the server read when the editor opened.
 * @param {string} [props.data.design] The page's design then, '' for one that has gone.
 * @param {string} [props.data.name]   Its name.
 * @param {string} [props.data.swatch] Its colour.
 * @param {Object} props.change From useChangeDesign().
 * @return {ReactElement}
 */
export function DesignControl( { data, change } ) {
	const [ isOpen, setIsOpen ] = useState( false );
	const shown = change.current ?? data;

	return (
		<>
			<DesignButton
				name={ shown.name }
				swatch={ shown.swatch }
				onClick={ () => setIsOpen( true ) }
			/>
			{ isOpen && (
				<DesignerModal
					selected={ shown.design || undefined }
					page={ { apply: change.apply } }
					onClose={ () => setIsOpen( false ) }
				/>
			) }
		</>
	);
}

/**
 * What the last choice of design did, with Undo while it can still be taken back.
 *
 * @example
 * <DesignStatus change={ change } />
 *
 * @param {Object} props
 * @param {Object} props.change From useChangeDesign().
 * @return {ReactElement}
 */
export function DesignStatus( { change } ) {
	const { current, unchanged, isDirty, canUndo } = change;

	return (
		<>
			<div role="status">
				{ unchanged && (
					<>
						<p>{ unchanged.message }</p>
						<Left names={ unchanged.left } />
					</>
				) }
				{ ! unchanged && current && (
					<>
						<p>
							<strong>
								{ sprintf( status( isDirty ), current.name ) }
							</strong>
						</p>
						<Left names={ current.left } />
					</>
				) }
			</div>
			{ current && isDirty && canUndo && (
				<Button
					__next40pxDefaultSize
					variant="secondary"
					onClick={ change.undo }
				>
					{ __( 'Undo', 'plume' ) }
				</Button>
			) }
		</>
	);
}

/**
 * The design of the open page, in its settings, and the way to another.
 *
 * @example
 * <DesignPanel data={ window.plumeData.pageDesign } change={ change } />
 *
 * @param {Object}  props
 * @param {Object}  props.data      What the server read when the editor opened.
 * @param {boolean} props.data.kept Whether Plume kept what the page was built from.
 * @param {Object}  props.change    From useChangeDesign().
 * @return {ReactElement}
 */
export default function DesignPanel( { data, change } ) {
	if ( ! data.kept ) {
		return (
			<p className="plume-page-design__note">
				{ __(
					'This page’s design cannot be changed here, because Plume did not keep what it was built from.',
					'plume'
				) }
			</p>
		);
	}

	return (
		<div className="plume-page-design">
			<DesignControl data={ data } change={ change } />
			<DesignStatus change={ change } />
		</div>
	);
}
