import { useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	TextControl,
	SelectControl,
	Button,
	Notice,
} from '@wordpress/components';
import { Wand2, Loader2, CheckCircle2 } from 'lucide-react';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../shared/errors';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';
import { isOutOfCreditsError, useCreditStatus } from '../../shared/credits';
import LowCreditsHint from '../../shared/LowCreditsHint';
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import NextSteps from '../../shared/NextSteps';
import { buildFlowUrl, FLOW_SCREENS } from '../../shared/flowLinks';
import { DEFAULT_WEBSITE_URL } from '../../shared/constants';
import { SURFACE_ADMIN_GENERATOR } from '../../shared/surfaces';
import { NEXT_STEP_TRIGGER, recordNextStepClick } from '../../shared/telemetry';

const TONES = [
	{ value: 'professional', label: __( 'Professional', 'plume' ) },
	{ value: 'casual', label: __( 'Casual', 'plume' ) },
	{ value: 'friendly', label: __( 'Friendly', 'plume' ) },
	{ value: 'authoritative', label: __( 'Authoritative', 'plume' ) },
	{ value: 'witty', label: __( 'Witty', 'plume' ) },
];
const LENGTHS = [
	{ value: 'short', label: __( 'Short (300–500 words)', 'plume' ) },
	{ value: 'medium', label: __( 'Medium (600–900 words)', 'plume' ) },
	{ value: 'long', label: __( 'Long (1200–1800 words)', 'plume' ) },
];

/**
 * Multi-step wizard for AI-assisted full post generation.
 *
 * Manages a three-state machine: step 1 (brief form) → step 2 (generating
 * spinner) → step 3 (success screen with preview). On success, the generated
 * post already exists in WordPress and the user is offered the editor, SEO and
 * featured-image screens for the new draft.
 *
 * The shared page header is shown on every step.
 *
 * @return {ReactElement}
 */
export default function GeneratorWizard() {
	const [ step, setStep ] = useState( 1 ); // 1=brief, 2=generating, 3=done
	const [ form, setForm ] = useState( {
		title: '',
		keywords: '',
		tone: 'professional',
		length: 'medium',
	} );
	// Scheduling is offered only to someone who may publish: a scheduled post
	// goes live on its own, so it needs the same permission as publishing.
	const canSchedule = window.plumeData?.canSchedule === true;
	const [ when, setWhen ] = useState( 'draft' ); // 'draft' or 'schedule'
	const [ scheduleAt, setScheduleAt ] = useState( '' ); // 2026-12-24T09:30, site time
	const scheduling = canSchedule && when === 'schedule';
	const [ result, setResult ] = useState( null ); // { post_id, edit_url, content, credits_used }
	const [ error, setError ] = useState( null );
	const [ outOfCredits, setOutOfCredits ] = useState( false );
	const {
		creditStatus,
		updateFrom: updateCreditStatus,
		clear: clearCreditStatus,
	} = useCreditStatus();

	function update( field, value ) {
		setForm( ( prev ) => ( { ...prev, [ field ]: value } ) );
	}

	async function generate() {
		if ( ! form.title.trim() || ( scheduling && ! scheduleAt ) ) {
			return;
		}
		setStep( 2 );
		setError( null );
		setOutOfCredits( false );
		try {
			const res = await apiFetch( {
				path: '/plume/v1/generate',
				method: 'POST',
				data: {
					...form,
					...( scheduling ? { schedule_at: scheduleAt } : {} ),
					surface: SURFACE_ADMIN_GENERATOR,
				},
			} );
			setResult( res );
			updateCreditStatus( res );
			setStep( 3 );
		} catch ( e ) {
			if ( isOutOfCreditsError( e ) ) {
				setOutOfCredits( true );
				clearCreditStatus();
			} else {
				setError(
					getErrorMessage(
						e,
						__( 'Generation failed. Please try again.', 'plume' )
					)
				);
			}
			setStep( 1 );
		}
	}

	const header = (
		<PageHeader
			title={ __( 'Post Generator', 'plume' ) }
			description={ __(
				'Describe your post and AI will write a full draft.',
				'plume'
			) }
		/>
	);

	if ( step === 2 ) {
		return (
			<Screen header={ header } className="plume-generator">
				<div
					className="plume-generator__card plume-generator__status plume-measure"
					role="status"
				>
					<Loader2
						size={ 32 }
						className="plume-spin plume-generator__accent"
					/>
					<p className="plume-generator__muted">
						{ __(
							'Generating your post — a long draft can take up to two minutes…',
							'plume'
						) }
					</p>
				</div>
			</Screen>
		);
	}

	if ( step === 3 && result ) {
		return (
			<Screen header={ header } className="plume-generator">
				<div className="plume-measure">
					<div className="plume-generator__success">
						<CheckCircle2
							size={ 40 }
							className="plume-generator__accent"
						/>
						<h2>
							{ result.status === 'future'
								? __( 'Post scheduled!', 'plume' )
								: __( 'Post Generated!', 'plume' ) }
						</h2>
						{ result.status === 'future' && (
							<p className="plume-generator__scheduled">
								{ sprintf(
									/* translators: %s: the date and time the post will be published. */
									__(
										'It will be published on %s. Open it in the editor to read it through before then.',
										'plume'
									),
									result.scheduled_for
								) }
							</p>
						) }
						{ result.schedule_missed && (
							<Notice
								status="warning"
								isDismissible={ false }
								className="plume-generator__error"
							>
								{ __(
									'The time you chose passed while the post was being written, so it is saved as a draft instead.',
									'plume'
								) }
							</Notice>
						) }
						<p>
							{ sprintf(
								/* translators: %s: number of credits the generation used. */
								_n(
									'%s credit used',
									'%s credits used',
									result.credits_used,
									'plume'
								),
								result.credits_used
							) }
						</p>
						<NextSteps
							className="plume-generator__next-steps"
							primaryClassName="components-button is-primary"
							buttonClassName="components-button is-secondary"
							steps={ [
								{
									key: 'open_editor',
									label: __( 'Open in editor', 'plume' ),
									href: result.edit_url,
									primary: true,
								},
								{
									key: 'seo',
									label: __( 'Write SEO fields', 'plume' ),
									href: buildFlowUrl(
										FLOW_SCREENS.SEO,
										result.post_id
									),
								},
								{
									key: 'images',
									label: __(
										'Create featured image',
										'plume'
									),
									href: buildFlowUrl(
										FLOW_SCREENS.IMAGES,
										result.post_id
									),
								},
							] }
							onStepClick={ ( nextStep ) =>
								recordNextStepClick(
									SURFACE_ADMIN_GENERATOR,
									nextStep.key,
									NEXT_STEP_TRIGGER.POST_CREATED
								)
							}
						/>
					</div>
					<div className="plume-generator__card plume-generator__preview-card">
						<h3 className="plume-generator__preview-title">
							{ __( 'Preview', 'plume' ) }
						</h3>
						<div
							className="plume-generator__preview"
							dangerouslySetInnerHTML={ {
								__html: result.content,
							} }
						/>
					</div>
					<div className="plume-generator__actions">
						<Button
							variant="tertiary"
							onClick={ () => {
								setStep( 1 );
								setResult( null );
							} }
						>
							{ __( 'Generate another', 'plume' ) }
						</Button>
					</div>
				</div>
			</Screen>
		);
	}

	// Step 1 — Brief form
	return (
		<Screen header={ header } className="plume-generator">
			<div className="plume-measure">
				{ outOfCredits && (
					<OutOfCreditsNotice
						websiteUrl={
							window.plumeData?.websiteUrl ?? DEFAULT_WEBSITE_URL
						}
						screen="generator"
						settingsUrl={ window.plumeData?.settingsUrl }
					/>
				) }

				{ error && (
					<Notice
						status="error"
						isDismissible={ false }
						className="plume-generator__error"
					>
						{ error }
					</Notice>
				) }

				{ ! outOfCredits && (
					<LowCreditsHint
						status={ creditStatus }
						screen="generator"
					/>
				) }

				<div className="plume-generator__card">
					<TextControl
						label={ __( 'Post title *', 'plume' ) }
						value={ form.title }
						onChange={ ( val ) => update( 'title', val ) }
						placeholder={ __(
							'e.g. 10 Tips for Better Sleep',
							'plume'
						) }
						__nextHasNoMarginBottom
					/>

					<TextControl
						label={ __( 'Keywords', 'plume' ) }
						value={ form.keywords }
						onChange={ ( val ) => update( 'keywords', val ) }
						placeholder={ __(
							'e.g. sleep hygiene, circadian rhythm, melatonin',
							'plume'
						) }
						__nextHasNoMarginBottom
					/>

					<div className="plume-generator__options">
						<SelectControl
							label={ __( 'Tone', 'plume' ) }
							options={ TONES }
							value={ form.tone }
							onChange={ ( val ) => update( 'tone', val ) }
							__nextHasNoMarginBottom
						/>
						<SelectControl
							label={ __( 'Length', 'plume' ) }
							options={ LENGTHS }
							value={ form.length }
							onChange={ ( val ) => update( 'length', val ) }
							__nextHasNoMarginBottom
						/>
					</div>

					{ canSchedule && (
						<div className="plume-generator__when">
							<SelectControl
								label={ __(
									'When should it go out?',
									'plume'
								) }
								value={ when }
								options={ [
									{
										label: __( 'Save as a draft', 'plume' ),
										value: 'draft',
									},
									{
										label: __(
											'Schedule for a date and time',
											'plume'
										),
										value: 'schedule',
									},
								] }
								onChange={ setWhen }
								__nextHasNoMarginBottom
							/>
							{ when === 'schedule' && (
								<TextControl
									label={ __( 'Publish on', 'plume' ) }
									type="datetime-local"
									value={ scheduleAt }
									onChange={ setScheduleAt }
									help={ sprintf(
										/* translators: %s: the site's time zone, such as Europe/Luxembourg. */
										__(
											"In your site's time zone (%s), at least five minutes from now.",
											'plume'
										),
										window.plumeData?.siteTimezone ?? 'UTC'
									) }
									__nextHasNoMarginBottom
								/>
							) }
						</div>
					) }

					<div className="plume-generator__actions">
						<Button
							variant="primary"
							isBusy={ step === 2 }
							disabled={
								! form.title.trim() ||
								( scheduling && ! scheduleAt )
							}
							onClick={ generate }
							className="plume-generator__generate"
						>
							<Wand2 size={ 14 } />{ ' ' }
							{ __( 'Generate Post', 'plume' ) }
						</Button>
					</div>
				</div>
			</div>
		</Screen>
	);
}
