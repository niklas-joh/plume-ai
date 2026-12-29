import { __, _n, sprintf } from '@wordpress/i18n';
import PlanChanges from './PlanChanges';

/**
 * What the look of a page does not show of a draft: the extra fields saved with
 * it, those that will not be saved, where its links go and how its pictures are
 * described. One line names them and opens to the rest.
 *
 * Addresses and descriptions are shown as text, never as links.
 *
 * @example
 * <DraftExtras preview={ preview } />
 *
 * @param {Object} props
 * @param {Object} props.preview The plan preview of a new post.
 * @return {?ReactElement} Null when the page shows everything.
 */
export default function DraftExtras( { preview } ) {
	const { changes = [], skipped = [], links = [], pictures = [] } = preview;

	const names = [
		...changes.map( ( change ) => change.label || change.key ),
		links.length > 0 &&
			sprintf(
				/* translators: %d: number of links in the draft. */
				_n( '%d link', '%d links', links.length, 'plume' ),
				links.length
			),
		pictures.length > 0 &&
			sprintf(
				/* translators: %d: number of pictures in the draft. */
				_n( '%d picture', '%d pictures', pictures.length, 'plume' ),
				pictures.length
			),
		skipped.length > 0 &&
			sprintf(
				/* translators: %s: names of fields, separated by commas. */
				__( 'Not saved: %s', 'plume' ),
				skipped
					.map( ( field ) => field.label || field.key )
					.join( ', ' )
			),
	].filter( Boolean );

	if ( ! names.length ) {
		return null;
	}

	return (
		<details className="plume-draft-pane__extras">
			<summary>{ names.join( ', ' ) }</summary>
			<PlanChanges
				heading={ __( 'Also saved', 'plume' ) }
				changes={ changes }
				skipped={ skipped }
				showCurrent={ false }
			/>
			{ links.length > 0 && (
				<>
					<h3>{ __( 'Links', 'plume' ) }</h3>
					<ul>
						{ links.map( ( link, i ) => (
							<li key={ i }>
								{ link.text && <span>{ link.text } </span> }
								<bdi className="plume-draft-pane__address">
									{ link.url }
								</bdi>
							</li>
						) ) }
					</ul>
				</>
			) }
			{ pictures.length > 0 && (
				<>
					<h3>{ __( 'Pictures', 'plume' ) }</h3>
					<ul>
						{ pictures.map( ( picture, i ) => (
							<li key={ i }>
								<span>
									{ picture.alt ||
										__( 'No description', 'plume' ) }{ ' ' }
								</span>
								<bdi className="plume-draft-pane__address">
									{ picture.url }
								</bdi>
							</li>
						) ) }
					</ul>
				</>
			) }
		</details>
	);
}
