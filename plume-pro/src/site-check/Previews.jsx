/* Beside the list: the page with the dead link marked, or how a description shows in search. */

import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';
import { DESKTOP, PHONE } from '../shared/frame';
import PageView from '../site-words/PageView';
import { Switch } from '../site-words/Preview';
import { markLink } from './mark';

/**
 * The page a dead link stands on.
 *
 * @example
 * <LinkPreview row={ row } />
 *
 * @param {Object} props
 * @param {Object} props.row The chosen finding.
 * @return {ReactElement} The preview.
 */
export function LinkPreview( { row } ) {
	const [ device, setDevice ] = useState( () =>
		window.matchMedia?.( '(min-width: 861px)' )?.matches
			? 'computer'
			: 'phone'
	);

	return (
		<section
			className="plume-words__preview"
			aria-label={ __( 'Preview', 'plume-pro' ) }
		>
			<div className="plume-words-bar">
				<h2>{ row.title }</h2>
				<Switch
					className="plume-words-switch--device"
					label={ __( 'Screen size', 'plume-pro' ) }
					options={ [
						[ 'computer', __( 'Computer', 'plume-pro' ) ],
						[ 'phone', __( 'Phone', 'plume-pro' ) ],
					] }
					value={ device }
					onChange={ setDevice }
				/>
			</div>
			<PageView
				key={ `${ row.url }|${ row.address }|${ device }` }
				url={ row.url }
				title={ row.title }
				width={ 'computer' === device ? DESKTOP : PHONE }
				words={ [] }
				mark={ ( doc ) => markLink( doc, row.address ) }
			/>
		</section>
	);
}

/**
 * A page's entry in search results, with the new description and as it is today.
 *
 * @example
 * <SearchPreview page={ page } text="Fresh bread since 1962." site="Hopper Bakery" />
 *
 * @param {Object} props
 * @param {Object} props.page The chosen page.
 * @param {string} props.text The description in the field.
 * @param {string} props.site The site's name.
 * @return {ReactElement} The preview.
 */
export function SearchPreview( { page, text, site } ) {
	const [ when, setWhen ] = useState( 'new' );
	const today = 'today' === when;

	return (
		<section
			className="plume-words__preview plume-check__search"
			aria-label={ __( 'Search preview', 'plume-pro' ) }
		>
			<div className="plume-words-bar">
				<h2>{ __( 'Search preview', 'plume-pro' ) }</h2>
				<Switch
					label={ __( 'Version', 'plume-pro' ) }
					options={ [
						[ 'new', __( 'New', 'plume-pro' ) ],
						[ 'today', __( 'Today', 'plume-pro' ) ],
					] }
					value={ when }
					onChange={ setWhen }
				/>
			</div>
			<div className="plume-check-result">
				<p className="plume-check-result__site">
					<span aria-hidden="true">{ site.slice( 0, 1 ) }</span>
					<span>
						{ site }
						<small>{ page.url }</small>
					</span>
				</p>
				<p className="plume-check-result__title">
					{ page.search || page.title }
				</p>
				<p className="plume-check-result__text">
					{ ! today && text.trim()
						? text
						: __(
								'No description. The search engine picks a line from the page.',
								'plume-pro'
							) }
				</p>
			</div>
		</section>
	);
}
