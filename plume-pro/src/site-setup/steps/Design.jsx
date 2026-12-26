import { useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button } from '@wordpress/components';
import PageThumb from '../PageThumb';
import { Cost, Shape, SiteStage, Spent, Why } from '../parts';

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
	const home = state.pages[ 0 ];
	const design =
		state.designs.find( ( one ) => one.id === picked ) ??
		state.designs[ 0 ];
	const written = 'written' === home?.state;
	const pending =
		writing.current === home?.name || state.writing.includes( home?.name );
	const canAdjust =
		window.plumeDesigner && Object.keys( state.previews ).length > 0;

	let heading = __( 'Which design suits you?', 'plume-pro' );
	if ( ! written && pending ) {
		heading = __( 'Writing your homepage', 'plume-pro' );
	} else if ( ! written ) {
		heading = __( 'Your homepage is not written yet', 'plume-pro' );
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
					<p>
						{ sprintf(
							/* translators: %s: page title. */
							__(
								'%s could not be written. Try again.',
								'plume-pro'
							),
							home.title
						) }
					</p>
				) }
				<Why
					refusal={ writing.halt ?? state.refusal }
					error={ error }
				/>
				<div className="plume-setup__foot">
					{ ! written && ! pending && state.can.write ? (
						<Cost
							state={ state }
							estimate={ state.page_estimate }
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
								/* translators: %s: name of a page design, such as Bold. */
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
								: __( 'Write my homepage', 'plume-pro' ) }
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
							sample={ state.sample }
							sameOrigin={ state.frame_same_origin }
						/>
					</div>
				</section>
			) }
		</>
	);
}
