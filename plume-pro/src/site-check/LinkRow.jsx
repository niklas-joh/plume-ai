/* One dead link: where it is, the sentence, and what to do about it. */

import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, CheckboxControl, VisuallyHidden } from '@wordpress/components';
import NewAddress from './NewAddress';

const REFUSED = {
	address: __( 'That address does not look right.', 'plume-pro' ),
	not_removable: __( 'This link cannot be removed here.', 'plume-pro' ),
	changed: __( 'Changed since the check. Open it to see.', 'plume-pro' ),
	code: __( 'This sits in code. Open it to change it.', 'plume-pro' ),
};

/**
 * The sentence, with the link in it as it will be.
 *
 * @param {Object}  props
 * @param {Object}  props.row    The finding.
 * @param {?Object} props.chosen The choice for it.
 * @return {ReactElement} The line.
 */
function Sentence( { row, chosen } ) {
	const words = row.words || row.address;

	if ( 'new' === chosen?.choice ) {
		return (
			<p>
				{ words }
				<span aria-hidden="true"> → </span>
				<VisuallyHidden as="span">
					{ __( 'will lead to', 'plume-pro' ) }
				</VisuallyHidden>{ ' ' }
				<ins>{ chosen.title || chosen.address }</ins>
			</p>
		);
	}

	return (
		<p>
			{ row.before }
			{ 'remove' === chosen?.choice ? (
				words
			) : (
				<span className="plume-check-dead">{ words }</span>
			) }
			{ row.after }
			{ 'remove' === chosen?.choice && (
				<span className="plume-words-row__note">
					{ __( 'Link removed', 'plume-pro' ) }
				</span>
			) }
		</p>
	);
}

/**
 * One finding.
 *
 * @example
 * <LinkRow row={ row } chosen={ null } open onOpen={ open } onChoose={ choose } onLeave={ leave } check={ check } />
 *
 * @param {Object}   props
 * @param {Object}   props.row       The finding.
 * @param {?Object}  props.chosen    The choice for it: `choice`, `address`, `title`, `works`, `ticked`.
 * @param {boolean}  props.open      Whether the preview shows its page.
 * @param {string}   [props.refused] Why the last save left it out.
 * @param {boolean}  props.disabled  Whether nothing may be changed now.
 * @param {Function} props.onOpen    Shows its page.
 * @param {Function} props.onChoose  Called with the new choice, or null.
 * @param {Function} props.onLeave   Leaves it as it is.
 * @param {Function} props.check     From useCheck().
 * @return {ReactElement} A list item.
 */
export default function LinkRow( {
	row,
	chosen,
	open,
	refused,
	disabled,
	onOpen,
	onChoose,
	onLeave,
	check,
} ) {
	const [ searching, setSearching ] = useState( false );
	const fixable = 'open' !== row.fix;
	const place = row.note ? `${ row.title }, ${ row.note }` : row.title;

	return (
		// The buttons inside do the same for the keyboard.
		// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-noninteractive-element-interactions
		<li
			className={ `plume-words-row${ open ? ' is-chosen' : '' }` }
			onClick={ onOpen }
			onFocus={ onOpen }
		>
			<div className="plume-check-tick">
				{ chosen && (
					<CheckboxControl
						__nextHasNoMarginBottom
						checked={ chosen.ticked }
						onChange={ ( ticked ) =>
							onChoose( { ...chosen, ticked } )
						}
						aria-label={ sprintf(
							/* translators: %s: where the link stands. */
							__( 'Change the link on %s', 'plume-pro' ),
							place
						) }
					/>
				) }
			</div>
			<div className="plume-words-row__text">
				<p className="plume-words-row__title">
					<Button variant="link" onClick={ onOpen }>
						{ row.title }
					</Button>
					{ row.note && (
						<span className="plume-words-row__note">
							{ row.note }
						</span>
					) }
				</p>
				<Sentence row={ row } chosen={ chosen } />
				{ row.binned && (
					<p className="plume-words-row__reason">
						{ __(
							'The page it led to is in the bin.',
							'plume-pro'
						) }{ ' ' }
						<a href={ row.binned }>
							{ __( 'Open the bin', 'plume-pro' ) }
						</a>
					</p>
				) }
				{ 'local' === row.why && (
					<p className="plume-words-row__reason">
						{ __(
							'Visitors cannot open this address.',
							'plume-pro'
						) }
					</p>
				) }
				{ false === chosen?.works && (
					<p className="plume-check-warning">
						{ __( 'This address did not answer.', 'plume-pro' ) }
					</p>
				) }
				{ refused && (
					<p className="plume-check-warning" role="alert">
						{ REFUSED[ refused ] ?? REFUSED.changed }
					</p>
				) }
				{ searching && (
					<NewAddress
						title={ place }
						check={ check }
						onPick={ ( picked ) => {
							setSearching( false );
							onChoose( {
								choice: 'new',
								ticked: true,
								...picked,
							} );
						} }
					/>
				) }
				<div className="plume-check-actions">
					{ fixable ? (
						<>
							{ ! searching && (
								<Button
									variant="link"
									disabled={ disabled }
									onClick={ () => setSearching( true ) }
									aria-label={ sprintf(
										/* translators: %s: where the link stands. */
										__( 'New address: %s', 'plume-pro' ),
										place
									) }
								>
									{ __( 'New address', 'plume-pro' ) }
								</Button>
							) }
							{ 'full' === row.fix &&
								'remove' !== chosen?.choice && (
									<Button
										variant="link"
										disabled={ disabled }
										onClick={ () => {
											setSearching( false );
											onChoose( {
												choice: 'remove',
												ticked: true,
											} );
										} }
										aria-label={ sprintf(
											/* translators: %s: where the link stands. */
											__(
												'Remove link: %s',
												'plume-pro'
											),
											place
										) }
									>
										{ __( 'Remove link', 'plume-pro' ) }
									</Button>
								) }
						</>
					) : (
						!! row.edit && (
							<a
								href={ row.edit }
								aria-label={ sprintf(
									/* translators: %s: where the link stands. */
									__( 'Open: %s', 'plume-pro' ),
									place
								) }
							>
								{ __( 'Open', 'plume-pro' ) }
							</a>
						)
					) }
					<Button
						variant="link"
						onClick={ onLeave }
						aria-label={ sprintf(
							/* translators: %s: where the link stands. */
							__( 'Leave it: %s', 'plume-pro' ),
							place
						) }
					>
						{ __( 'Leave it', 'plume-pro' ) }
					</Button>
				</div>
			</div>
		</li>
	);
}
