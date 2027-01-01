import { useId } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

/**
 * The looks a page can be designed in, each by name and picture. A look is the
 * page's character; its layout is picked in the list of designs.
 *
 * @example
 * <FeelList feels={ feels } selected="theme" onPick={ setFeel } />
 *
 * @param {Object}   props
 * @param {Array}    props.feels       `{ feel, name, picture }` for each look, from the server.
 * @param {string}   props.selected    The look picked.
 * @param {string}   [props.suggested] The look that suits the page's business, to mark.
 * @param {Function} props.onPick      Called with the look's ID.
 * @return {ReactElement}
 */
export default function FeelList( { feels, selected, suggested, onPick } ) {
	const group = useId();
	// The suggested look stands next to the theme's own, so that a narrow strip shows it.
	const rank = ( { feel } ) => {
		if ( 'theme' === feel ) { return 1; }
		if ( suggested === feel ) { return 2; }
		return 3;
	};
	const ordered = [ ...feels ].sort( ( a, b ) => rank( a ) - rank( b ) );

	return (
		<fieldset className="plume-designer__feels">
			<legend className="plume-designer__heading">
				{ __( 'Look', 'plume' ) }
			</legend>
			<div className="plume-designer__feel-items">
				{ ordered.map( ( { feel, name, picture } ) => (
					// The radio is the control; this only widens its target.
					// eslint-disable-next-line jsx-a11y/click-events-have-key-events, jsx-a11y/no-static-element-interactions
					<div
						key={ feel }
						className={ `plume-designer__item${
							selected === feel ? ' is-selected' : ''
						}` }
						onClick={ () => onPick( feel ) }
					>
						<img src={ picture } alt="" loading="lazy" />
						<label
							htmlFor={ group + feel }
							className="plume-designer__name"
						>
							<input
								id={ group + feel }
								type="radio"
								name={ group }
								value={ feel }
								checked={ selected === feel }
								onChange={ () => onPick( feel ) }
							/>
							<span>
								{ name }
								{ suggested === feel && (
									<em className="plume-designer__suggested">
										{ __( 'Suggested', 'plume' ) }
									</em>
								) }
							</span>
						</label>
					</div>
				) ) }
			</div>
		</fieldset>
	);
}
