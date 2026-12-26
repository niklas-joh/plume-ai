import { useEffect, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import {
	Button,
	Notice,
	Spinner,
	TextareaControl,
} from '@wordpress/components';
import { useDispatch, useSelect } from '@wordpress/data';
import apiFetch from '@wordpress/api-fetch';
import LowCreditsHint from '../../shared/LowCreditsHint';
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { getCreditStatus } from '../../shared/credits';
import { toPlainText } from '../../shared/toPlainText';
import { pageRoot } from './applyChange';
import ChangeResult from './ChangeResult';
import { STORE_NAME } from './store';
import './page-change.css';

/**
 * The first heading in a block, to name its section by.
 *
 * @param {Object} block Block.
 * @return {string} Its words, or ''.
 */
function heading( block ) {
	if ( 'core/heading' === block.name ) {
		return toPlainText( String( block.attributes.content ?? '' ) );
	}
	for ( const inner of block.innerBlocks ) {
		const found = heading( inner );
		if ( found ) {
			return found;
		}
	}
	return '';
}

/**
 * The section that holds the selected block.
 *
 * @return {{id: string, index: number, name: string}|null} Null with nothing selected.
 */
function useSelectedSection() {
	return useSelect( ( select ) => {
		const blockEditor = select( 'core/block-editor' );
		const start = blockEditor.getBlockSelectionStart();
		if ( ! start ) {
			return null;
		}
		const chain = [ start, ...blockEditor.getBlockParents( start ) ];
		const blocks = blockEditor.getBlocks( pageRoot( blockEditor ) );
		const index = blocks.findIndex( ( { clientId } ) =>
			chain.includes( clientId )
		);
		if ( index < 0 ) {
			return null;
		}
		const block = blocks[ index ];
		return {
			id: block.clientId,
			index,
			name:
				// The heading first: it is what the person sees on the page.
				heading( block ) ||
				block.attributes.metadata?.name ||
				select( 'core/blocks' ).getBlockType( block.name )?.title ||
				'',
		};
	}, [] );
}

/**
 * Offers the saved page as it was before the last request, once it differs.
 *
 * @param {Object} props
 * @param {number} props.postId Page open in the editor.
 * @return {ReactElement|null}
 */
function Earlier( { postId } ) {
	const [ earlier, setEarlier ] = useState( null );
	const isSaving = useSelect( ( select ) => {
		const editor = select( 'core/editor' );
		return editor.isSavingPost() && ! editor.isAutosavingPost();
	}, [] );
	const { putBack } = useDispatch( STORE_NAME );

	// Asked when the box opens and again after each save.
	useEffect( () => {
		if ( isSaving ) {
			return;
		}
		let gone = false;
		Promise.resolve(
			apiFetch( { path: `/plume/v1/page-changes/${ postId }/earlier` } )
		)
			.then( ( res ) => ! gone && setEarlier( res?.content ?? null ) )
			.catch( () => ! gone && setEarlier( null ) );
		return () => {
			gone = true;
		};
	}, [ postId, isSaving ] );

	if ( null === earlier ) {
		return null;
	}

	return (
		<Button
			__next40pxDefaultSize
			variant="tertiary"
			className="plume-page-change__earlier"
			onClick={ () => {
				putBack( earlier );
				setEarlier( null );
			} }
		>
			{ __(
				'Put back the page as it was before you last asked Plume',
				'plume'
			) }
		</Button>
	);
}

/**
 * The box that asks for a change to the open page, and what came of it.
 *
 * With a block selected, the request is about its section only.
 *
 * @example
 * <ChangeBox postId={ window.plumeData.pageEdit.postId } />
 *
 * @param {Object} props
 * @param {number} props.postId Page open in the editor.
 * @return {ReactElement}
 */
export default function ChangeBox( { postId } ) {
	const state = useSelect(
		( select ) => select( STORE_NAME ).getState(),
		[]
	);
	const { setRequest, ask, cancel } = useDispatch( STORE_NAME );
	const selected = useSelectedSection();
	// The section whose "whole page" button was pressed.
	const [ wholeFor, setWholeFor ] = useState( null );
	const section = selected && selected.id !== wholeFor ? selected : null;
	const waiting = null !== state.controller;
	const { websiteUrl = DEFAULT_WEBSITE_URL, settingsUrl = '' } =
		window.plumeData ?? {};
	const creditStatus =
		undefined === state.creditStatus
			? getCreditStatus()
			: state.creditStatus;

	const send = () => ask( postId, section ? section.index : null );

	return (
		<div className="plume-page-change">
			{ state.outOfCredits ? (
				<OutOfCreditsNotice
					websiteUrl={ websiteUrl }
					screen="editor"
					settingsUrl={ settingsUrl }
				/>
			) : (
				<LowCreditsHint status={ creditStatus } screen="editor" />
			) }
			<TextareaControl
				__nextHasNoMarginBottom
				label={
					section
						? sprintf(
								/* translators: %s: name of a section of the page. */
								__( 'Change this section: %s', 'plume' ),
								section.name
							)
						: __( 'Ask Plume to change this page', 'plume' )
				}
				help={ __(
					'For example new opening hours, a different button or a new order.',
					'plume'
				) }
				value={ state.request }
				onChange={ setRequest }
				maxLength={ 2000 }
				rows={ 3 }
				readOnly={ waiting }
			/>
			{ section && (
				<Button
					variant="link"
					onClick={ () => setWholeFor( section.id ) }
				>
					{ __( 'Change the whole page', 'plume' ) }
				</Button>
			) }
			{ waiting ? (
				<div className="plume-page-change__waiting">
					<Spinner />
					<span role="status">
						{ __( 'Plume is working on it.', 'plume' ) }
					</span>
					<Button
						__next40pxDefaultSize
						variant="tertiary"
						onClick={ () => cancel() }
					>
						{ __( 'Cancel', 'plume' ) }
					</Button>
				</div>
			) : (
				<Button
					__next40pxDefaultSize
					variant="primary"
					onClick={ send }
					disabled={ ! state.request.trim() }
					accessibleWhenDisabled
				>
					{ __( 'Make the change', 'plume' ) }
				</Button>
			) }
			{ state.cancelled && (
				<p role="status">
					{ __( 'Cancelled. Credits may still be used.', 'plume' ) }
				</p>
			) }
			{ state.error && ! state.outOfCredits && (
				<Notice status="warning" isDismissible={ false }>
					{ state.error }
				</Notice>
			) }
			{ state.spent > 0 && (
				<p className="plume-page-change__credits">
					{ sprintf(
						/* translators: %d: number of credits. */
						__( 'Credits used: %d', 'plume' ),
						state.spent
					) }
				</p>
			) }
			{ state.result && <ChangeResult result={ state.result } /> }
			<Earlier postId={ postId } />
		</div>
	);
}
