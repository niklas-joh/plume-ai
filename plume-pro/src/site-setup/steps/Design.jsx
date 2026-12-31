import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import PageThumb from '../PageThumb';
import {
	address,
	Cost,
	isVersion,
	leadOf,
	Shape,
	SiteStage,
	Spent,
	Why,
	notWritten,
} from '../parts';

/**
 * The designs as pictures of the person's own homepage.
 *
 * @param {Object}   props
 * @param {Object}   props.state   The set-up.
 * @param {Object}   props.busy    Requests running.
 * @param {string}   props.error   Message of the last failed request.
 * @param {Object}   props.writing From useWriting().
 * @param {Function} props.onUse   Called with the design chosen.
 * @return {ReactElement} Both sides.
 */
export default function Design( { state, busy, error, writing, onUse } ) {
	const [ picked, setPicked ] = useState( state.design );
	const home = leadOf( state );
	// Where the site keeps its front page, another page leads and is named.
	const isHome =
		! state.lead ||
		! isVersion( home ) ||
		address( home.path )?.pathname === address( state.view_url )?.pathname;
	const design =
		state.designs.find( ( one ) => one.id === picked ) ??
		state.designs[ 0 ];
	const written = 'written' === home?.state;
	const pending =
		writing.current === home?.name || state.writing.includes( home?.name );
	const canAdjust =
		window.plumeDesigner && Object.keys( state.previews ).length > 0;

	// The homepage is named as such, any other lead by its title.
	const named = ( ownWords, sentence ) =>
		isHome ? ownWords : sprintf( sentence, home.title );
	let heading = __( 'Which design suits you?', 'plume-pro' );
	if ( ! written && pending ) {
		heading = named(
			__( 'Writing your homepage', 'plume-pro' ),
			/* translators: %s: page title. */
			__( 'Writing %s', 'plume-pro' )
		);
	} else if ( ! written ) {
		heading = named(
			__( 'Your homepage is not written yet', 'plume-pro' ),
			/* translators: %s: page title. */
			__( '%s is not written yet', 'plume-pro' )
		);
	}

	return (
		<>
			<section className="plume-setup__panel">
				<h1 tabIndex={ -1 }>{ heading }</h1>
				{ written && (
					<div className="plume-setup-looks">
						{ state.designs.map( ( one ) => (
							<Button
								key={ one.id }
								className="plume-setup-look"
								isPressed={ one.id === design.id }
								onClick={ () => setPicked( one.id ) }
							>
								<PageThumb
									key={ one.preview }
									url={ one.preview }
									name={ home.name }
									sameOrigin={ state.frame_same_origin }
								/>
								<span>{ one.name }</span>
							</Button>
						) ) }
					</div>
				) }
				{ ! written && ! pending && 'failed' === home.state && (
					<p>{ notWritten( home.title ) }</p>
				) }
				<Why
					refusal={ writing.halt ?? state.refusal }
					error={ error }
				/>
				<div className="plume-setup__foot">
					{ ! written && ! pending && state.can.write ? (
						<Cost
							state={ state }
							estimate={ home.cost ?? state.page_estimate }
						/>
					) : (
						<Spent state={ state } />
					) }
					{ written && (
						<Button
							__next40pxDefaultSize
							variant="primary"
							isBusy={ busy.choose }
							onClick={ () => onUse( design.id ) }
						>
							{ sprintf(
								/* translators: %s: name of a page design, such as Mosaic. */
								__( 'Use %s', 'plume-pro' ),
								design.name
							) }
						</Button>
					) }
					{ written && canAdjust && (
						<Button
							__next40pxDefaultSize
							variant="tertiary"
							onClick={ () =>
								window.plumeDesigner.open( {
									design: design.id,
									previews: state.previews,
									onUsed: ( id ) => {
										setPicked( id );
										onUse( id );
									},
								} )
							}
						>
							{ __( 'Adjust', 'plume-pro' ) }
						</Button>
					) }
					{ ! written && ! pending && state.can.write && (
						<Button
							__next40pxDefaultSize
							variant="primary"
							onClick={ () => writing.write( home.name ) }
						>
							{ 'failed' === home.state
								? __( 'Try again', 'plume-pro' )
								: named(
										__( 'Write my homepage', 'plume-pro' ),
										/* translators: %s: page title. */
										__( 'Write %s', 'plume-pro' )
									) }
						</Button>
					) }
				</div>
			</section>
			{ written ? (
				<SiteStage
					pages={ [
						{
							name: home.name,
							title: home.title,
							url: design.preview,
							path: home.path,
							hash: design.id,
							today: home.today_url,
						},
					] }
					shown={ home.name }
					onShow={ () => {} }
					sameOrigin={ state.frame_same_origin }
				/>
			) : (
				<section className="plume-setup__stage">
					<div className="plume-setup__view">
						<Shape
							busy={ pending }
							text={ __(
								'Your homepage takes shape here',
								'plume-pro'
							) }
							sample={
								'existing' === state.kind
									? state.view_url
									: state.sample
							}
							plain={ 'existing' === state.kind }
							sameOrigin={ state.frame_same_origin }
						/>
					</div>
				</section>
			) }
		</>
	);
}
