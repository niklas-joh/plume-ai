import { useEffect, useRef, useState } from '@wordpress/element';
import { __, sprintf } from '@wordpress/i18n';
import { Button, ExternalLink, Notice, Spinner } from '@wordpress/components';
import Screen from '../../shared/Screen';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { withUtm } from '../../shared/telemetry';
import ConnectionChoice, {
	offersConnectionChoice,
} from '../../shared/ConnectionChoice';
import { connectPlume } from './connect';

/**
 * Address of the chat screen once the site is connected. Keeps `plume_prompt`, so
 * a link that filled the box still does, and drops everything else.
 *
 * @param {string} href Current address.
 * @return {string} Address of the chat screen.
 */
function chatUrl( href ) {
	const current = new URL( href );
	const next = new URL( current.pathname, current.origin );
	next.searchParams.set( 'page', 'plume' );

	const prompt = current.searchParams.get( 'plume_prompt' );
	if ( prompt ) {
		next.searchParams.set( 'plume_prompt', prompt );
	}
	return next.toString();
}

/**
 * The first card: how Plume reaches an AI model (Plume credits, or the provider
 * set up in WordPress where that applies), and the answer about usage
 * statistics. Nothing is requested until a button is pressed.
 *
 * Reads `plumeData.connection`. Only an administrator gets buttons.
 *
 * @param {Object}   props
 * @param {Function} [props.navigate] Loads an address. Defaults to `window.location.assign`.
 * @return {ReactElement} The screen.
 *
 * @example
 * <ConnectScreen />
 */
export default function ConnectScreen( {
	navigate = ( url ) => window.location.assign( url ),
} ) {
	const data = window.plumeData ?? {};
	const connection = data.connection ?? {};
	const [ saving, setSaving ] = useState( false );
	const [ failure, setFailure ] = useState( null );
	const [ route, setRoute ] = useState( 'managed' );
	// Said with a success, so it is read before the card goes.
	const [ note, setNote ] = useState( '' );
	const statusRef = useRef( null );
	// The statistics answer, so that "Try again" sends it too.
	const shareRef = useRef();

	// The pressed button is disabled while saving, so focus moves to the status.
	useEffect( () => {
		if ( saving ) {
			statusRef.current?.focus();
		}
	}, [ saving ] );

	const connect = async ( share ) => {
		shareRef.current = share;
		setSaving( true );
		const { ready, message } = await connectPlume( share, route );

		if ( ready && ! message ) {
			navigate( chatUrl( window.location.href ) );
			return;
		}
		if ( ready ) {
			setNote( message );
			setSaving( false );
			return;
		}

		setFailure( { message } );
		setSaving( false );
	};

	const usesOwnDefault = ! connection.usesPlume;
	const offersChoice = offersConnectionChoice( connection );
	const hasTwoChoices = offersChoice && Boolean( connection.providerReady );
	const connectNote = hasTwoChoices
		? __( 'Both start Plume with the connection you chose.', 'plume' )
		: __( 'Both start Plume with Plume credits.', 'plume' );
	const privacyUrl = withUtm(
		`${ data.websiteUrl || DEFAULT_WEBSITE_URL }/privacy-policy`,
		'onboarding',
		'first_card'
	);

	let actions = null;
	if ( note ) {
		actions = (
			<Button
				variant="primary"
				className="plume-connect__button"
				onClick={ () => navigate( chatUrl( window.location.href ) ) }
			>
				{ __( 'Continue', 'plume' ) }
			</Button>
		);
	} else if ( ! failure ) {
		actions = connection.askUsage ? (
			<>
				<p>
					{ __(
						'Help improve Plume by sharing anonymous usage statistics. Never your content or site address.',
						'plume'
					) }
				</p>
				<Button
					variant="primary"
					className="plume-connect__button"
					disabled={ saving }
					onClick={ () => connect( true ) }
				>
					{ __( 'Accept and share', 'plume' ) }
				</Button>
				<Button
					className="plume-connect__button plume-connect__button--quiet"
					disabled={ saving }
					onClick={ () => connect( false ) }
				>
					{ __( 'Skip and continue', 'plume' ) }
				</Button>
				<p className="plume-home-muted plume-connect__note">
					{ connectNote }
				</p>
			</>
		) : (
			<Button
				variant="primary"
				className="plume-connect__button"
				disabled={ saving }
				onClick={ () => connect() }
			>
				{ __( 'Continue', 'plume' ) }
			</Button>
		);
	}

	return (
		<Screen
			className="plume-home-screen"
			header={
				<header className="plume-home-header">
					{ /* Product name, deliberately not translated. */ }
					<h1 className="plume-home-header__title">Plume</h1>
				</header>
			}
		>
			<div className="plume-home-column">
				<div className="plume-home-intro">
					<h2 className="plume-home-heading">
						{ __( 'Welcome to Plume', 'plume' ) }
					</h2>
					<p className="plume-home-muted">
						{ hasTwoChoices
							? __(
									'Plume writes and improves posts on your site. First, choose how it reaches an AI model.',
									'plume'
								)
							: __(
									'Plume writes and improves posts on your site, using Plume credits to reach an AI model.',
									'plume'
								) }
						{ connection.askUsage && (
							<>
								{ ' ' }
								{ __(
									'Plume sends nothing until you choose.',
									'plume'
								) }
							</>
						) }
					</p>
				</div>

				{ ! connection.canChoose ? (
					<p>
						{ __(
							'An administrator needs to connect Plume before you can use it.',
							'plume'
						) }
					</p>
				) : (
					<>
						<section className="plume-connect__route">
							{ offersChoice ? (
								<ConnectionChoice
									label={ __(
										'Choose how Plume connects',
										'plume'
									) }
									selected={ route }
									onChange={ setRoute }
									connection={ connection }
									disabled={ saving }
								/>
							) : (
								<>
									<h3 className="plume-connect__subheading">
										{ __( 'How Plume connects', 'plume' ) }
									</h3>
									<p>
										<strong>
											{ __( 'Plume credits', 'plume' ) }
										</strong>{ ' ' }
										<span className="plume-home-badge">
											{ __( 'No key needed', 'plume' ) }
										</span>
									</p>
									<p className="plume-home-muted">
										{ sprintf(
											/* translators: %d: number of free credits a month. */
											__(
												'%d free credits a month. Your requests go to Plume’s service, which uses Claude.',
												'plume'
											),
											connection.freeCredits
										) }
									</p>
								</>
							) }
							{ connection.usesPlume && connection.hasOwnKey && (
								<p className="plume-home-muted">
									{ __(
										'Already have an API key?',
										'plume'
									) }{ ' ' }
									<a href={ data.settingsUrl }>
										{ __(
											'Choose that provider as your default in Settings',
											'plume'
										) }
									</a>
								</p>
							) }
							{ usesOwnDefault && (
								<p className="plume-home-muted">
									{ __(
										'Your default AI provider stays as it is. To spend Plume credits, choose a default provider without its own key in Settings.',
										'plume'
									) }
								</p>
							) }
						</section>

						<div className="plume-connect__choose">
							{ actions }
							<div
								role="status"
								tabIndex={ -1 }
								ref={ statusRef }
								className="plume-connect__status"
							>
								{ saving && (
									<p>
										<Spinner />
										{ __(
											'Connecting your site. This can take half a minute.',
											'plume'
										) }
									</p>
								) }
								{ note && (
									<Notice
										status="info"
										isDismissible={ false }
									>
										{ note }
									</Notice>
								) }
								{ ! saving && failure && (
									<Notice
										status="warning"
										isDismissible={ false }
									>
										{ failure.message }
									</Notice>
								) }
							</div>
							{ failure && (
								<Button
									variant="primary"
									className="plume-connect__button"
									disabled={ saving }
									onClick={ () =>
										connect( shareRef.current )
									}
								>
									{ __( 'Try again', 'plume' ) }
								</Button>
							) }
							<p className="plume-connect__note">
								<ExternalLink href={ privacyUrl }>
									{ __( 'What is sent, and where', 'plume' ) }
								</ExternalLink>
							</p>
						</div>
					</>
				) }
			</div>
		</Screen>
	);
}
