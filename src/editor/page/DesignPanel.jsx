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
			<p>
				{ __(
					'Left as they were, because Plume could not redraw them without losing something:',
					'plume'
				) }
			</p>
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
		? /* translators: %s: name of a page design, such as Bold. */
			__( 'Changed to %s. Not saved yet.', 'plume' )
		: /* translators: %s: name of a page design, such as Bold. */
			__( 'Changed to %s and saved.', 'plume' );

/**
 * The design of the open page, in the Plume sidebar, and the way to another.
 *
 * @example
 * <DesignPanel data={ window.plumeData.pageDesign } change={ change } />
 *
 * @param {Object}  props
 * @param {Object}  props.data        What the server read when the editor opened.
 * @param {boolean} props.data.kept   Whether Plume kept what the page was built from.
 * @param {string}  [props.data.design] The page's design then, '' for one that has gone.
 * @param {string}  [props.data.name] Its name.
 * @param {string}  [props.data.swatch] Its colour.
 * @param {Object}  props.change      From useChangeDesign().
 * @return {ReactElement}
 */
export default function DesignPanel( { data, change } ) {
	const [ isOpen, setIsOpen ] = useState( false );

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

	const { current, unchanged, isDirty, canUndo } = change;
	const shown = current ?? data;

	return (
		<div className="plume-page-design">
			<DesignButton
				name={ shown.name }
				swatch={ shown.swatch }
				onClick={ () => setIsOpen( true ) }
			/>
			<p className="plume-page-design__note">
				{ __(
					'Changes this page only. Nothing is saved until you save the page.',
					'plume'
				) }
			</p>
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
			{ isOpen && (
				<DesignerModal
					selected={ shown.design || undefined }
					page={ { apply: change.apply } }
					onClose={ () => setIsOpen( false ) }
				/>
			) }
		</div>
	);
}
