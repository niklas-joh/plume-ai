import { useEffect, useRef, useState } from '@wordpress/element';
import { __, _n, sprintf } from '@wordpress/i18n';
import {
	TextControl,
	SelectControl,
	Button,
	Notice,
} from '@wordpress/components';
import { Wand2, Loader2, CheckCircle2, Square } from 'lucide-react';
import apiFetch from '@wordpress/api-fetch';
import { getErrorMessage } from '../../shared/errors';
import PageHeader from '../../shared/PageHeader';
import Screen from '../../shared/Screen';
import { isOutOfCreditsError, useCreditStatus } from '../../shared/credits';
import LowCreditsHint from '../../shared/LowCreditsHint';
import OutOfCreditsNotice from '../../shared/OutOfCreditsNotice';
import NextSteps from '../../shared/NextSteps';
import MarkdownContent from '../../shared/MarkdownContent';
import {
	shouldStream,
	useStreamingRun,
} from '../../shared/stream/useStreamingRun';
import { buildFlowUrl, FLOW_SCREENS } from '../../shared/flowLinks';
import { readScheduleParam, readTopicParam } from '../../shared/scheduleLink';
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

/** The word count in the status line changes at most this often (ms). */
export const WORD_COUNT_MS = 5000;

/**
 * Count the words in a piece of Markdown, roughly.
 *
 * @param {string} text Markdown so far.
 * @return {number} Number of whitespace-separated words.
 */
function countWords( text ) {
	const trimmed = text.trim();
	return trimmed === '' ? 0 : trimmed.split( /\s+/ ).length;
}

/**
 * A value that follows `value`, but changes at most once every `ms`.
 *
 * The first change shows at once, and the latest value always shows after the wait.
 * This keeps a screen reader from reading out every few words.
 *
 * @param {number} value Latest value.
 * @param {number} ms    Minimum time between two changes.
 * @return {number} The throttled value.
 */
function useThrottledValue( value, ms ) {
	const [ shown, setShown ] = useState( value );
	const current = useRef( value );
	const changedAt = useRef( 0 );
	useEffect( () => {
		if ( value === current.current ) {
			return undefined;
		}
		const wait = Math.max( 0, changedAt.current + ms - Date.now() );
		const timer = setTimeout( () => {
			current.current = value;
			changedAt.current = Date.now();
			setShown( value );
		}, wait );
		return () => clearTimeout( timer );
	}, [ value, ms ] );
	return shown;
}

/**
 * Multi-step wizard for AI-assisted full post generation.
 *
 * Manages a three-state machine: step 1 (brief form) → step 2 (generating) →
 * step 3 (success screen with preview). On success, the generated post already
 * exists in WordPress and the user is offered the editor, SEO and featured-image
 * screens for the new draft.
 *
 * Step 2 shows the draft as it is written, with a word count and a Stop button,
 * when the site streams (`plumeData.streaming`); Stop keeps what was written as a
 * draft. Otherwise it shows a spinner and the whole draft arrives at once.
 *
 * The shared page header is shown on every step.
 *
 * @return {ReactElement}
 */
export default function GeneratorWizard() {
	const [ step, setStep ] = useState( 1 ); // 1=brief, 2=generating, 3=done
	const [ form, setForm ] = useState( () => ( {
		// The Calendar's "Suggest posts" link pre-fills the title; nothing is generated until Generate.
		title: readTopicParam(),
		keywords: '',
		tone: 'professional',
		length: 'medium',
	} ) );
	// Scheduling is offered only to someone who may publish: a scheduled post
	// goes live on its own, so it needs the same permission as publishing.
	const canSchedule = window.plumeData?.canSchedule === true;
	// The Calendar's "Write a post" link pre-fills a time. Only trusted for someone
	// who can schedule; the server checks the value again on submit.
	const [ preset ] = useState( () =>
		canSchedule ? readScheduleParam() : ''
	);
	const [ when, setWhen ] = useState( preset ? 'schedule' : 'draft' ); // 'draft' or 'schedule'
	const [ scheduleAt, setScheduleAt ] = useState( preset ); // 2026-12-24T09:30, site time
	const scheduling = canSchedule && when === 'schedule';
	const [ result, setResult ] = useState( null ); // { post_id, edit_url, content, credits_used }
	const [ error, setError ] = useState( null );
	const [ notice, setNotice ] = useState( null ); // plain information for step 1
	const [ streamed, setStreamed ] = useState( false ); // step 2 reads the live run
	const [ deleting, setDeleting ] = useState( false );
	const { run, start, stop } = useStreamingRun();
	const doneHeading = useRef( null );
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
		const wantsStream = shouldStream( window.plumeData?.streaming );
		setStreamed( wantsStream );
		setStep( 2 );
		setError( null );
		setNotice( null );
		setOutOfCredits( false );
		const data = {
			...form,
			...( scheduling ? { schedule_at: scheduleAt } : {} ),
			surface: SURFACE_ADMIN_GENERATOR,
		};
		try {
			let res;
			if ( wantsStream ) {
				const outcome = await start( {
					path: '/plume/v1/generate',
					data,
				} );
				if ( outcome.status === 'aborted' ) {
					return;
				}
				if ( outcome.status === 'lost' ) {
					// The server carries on after a dropped connection and saves the draft.
					setNotice(
						__(
							'The connection was lost, but your post is still being written. It will be saved as a draft when it is finished, so please do not generate it again. Check your drafts in a minute.',
							'plume'
						)
					);
					setStep( 1 );
					return;
				}
				res = outcome.body;
			} else {
				res = await apiFetch( {
					path: '/plume/v1/generate',
					method: 'POST',
					data,
				} );
			}
			updateCreditStatus( res );
			if ( res.run_status === 'stopped' && ! res.post_id ) {
				setNotice(
					res.credits_used > 0
						? sprintf(
								/* translators: %s: number of credits used. */
								_n(
									'Stopped before anything was written, so no draft was saved. %s credit was used.',
									'Stopped before anything was written, so no draft was saved. %s credits were used.',
									res.credits_used,
									'plume'
								),
								res.credits_used
							)
						: __(
								'Stopped before anything was written, so no draft was saved.',
								'plume'
							)
				);
				setStep( 1 );
				return;
			}
			setResult( res );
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

	async function deleteDraft() {
		if ( ! result?.post_id ) {
			return;
		}
		setDeleting( true );
		try {
			await apiFetch( {
				path: `/wp/v2/posts/${ result.post_id }`,
				method: 'DELETE',
			} );
			setResult( null );
			setNotice(
				__( 'The partial draft was moved to the bin.', 'plume' )
			);
			setStep( 1 );
		} catch ( e ) {
			setError(
				getErrorMessage(
					e,
					__(
						'The draft could not be deleted. Please try again.',
						'plume'
					)
				)
			);
		} finally {
			setDeleting( false );
		}
	}

	// A streamed run ends on a new screen, so move focus to its heading.
	useEffect( () => {
		if ( step === 3 && result?.run_status ) {
			doneHeading.current?.focus();
		}
	}, [ step, result ] );

	const words = useThrottledValue( countWords( run.text ), WORD_COUNT_MS );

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
		const stopping = run.phase === 'stopping';
		let statusText = __(
			'Generating your post — a long draft can take up to two minutes…',
			'plume'
		);
		if ( streamed ) {
			if ( stopping ) {
				statusText = __(
					'Stopping and saving what was written…',
					'plume'
				);
			} else if ( words > 0 ) {
				statusText = sprintf(
					/* translators: %s: number of words written so far. */
					_n( '%s word so far', '%s words so far', words, 'plume' ),
					words
				);
			} else {
				statusText = __( 'Starting to write your post…', 'plume' );
			}
		}
		return (
			<Screen header={ header } className="plume-generator">
				<div
					className="plume-generator__card plume-generator__status plume-measure"
					role={ streamed ? undefined : 'status' }
				>
					{ ! streamed && (
						<Loader2
							size={ 32 }
							className="plume-spin plume-generator__accent"
						/>
					) }
					<p
						className="plume-generator__muted"
						role={ streamed ? 'status' : undefined }
					>
						{ statusText }
					</p>
					{ streamed && (
						<>
							<div
								className="plume-generator__live"
								aria-busy="true"
								aria-label={ __( 'Draft preview', 'plume' ) }
							>
								{ run.text === '' ? (
									<Loader2
										size={ 24 }
										className="plume-spin plume-generator__accent"
									/>
								) : (
									<MarkdownContent content={ run.text } />
								) }
							</div>
							<div className="plume-generator__actions plume-generator__live-actions">
								<Button
									variant="secondary"
									onClick={ stop }
									disabled={ stopping }
									className="plume-generator__stop"
								>
									<Square size={ 14 } aria-hidden="true" />{ ' ' }
									{ __( 'Stop', 'plume' ) }
								</Button>
							</div>
						</>
					) }
				</div>
			</Screen>
		);
	}

	if ( step === 3 && result ) {
		const stopped = result.run_status === 'stopped';
		let heading = __( 'Post Generated!', 'plume' );
		if ( stopped ) {
			heading = __( 'Stopped', 'plume' );
		} else if ( result.status === 'future' ) {
			heading = __( 'Post scheduled!', 'plume' );
		}
		return (
			<Screen header={ header } className="plume-generator">
				<div className="plume-measure">
					<div className="plume-generator__success">
						<CheckCircle2
							size={ 40 }
							className="plume-generator__accent"
						/>
						<h2 ref={ doneHeading } tabIndex={ -1 }>
							{ heading }
						</h2>
						{ stopped && (
							<p role="status">
								{ scheduling
									? __(
											'The part that was written is saved as a draft. It was not scheduled.',
											'plume'
										)
									: __(
											'The part that was written is saved as a draft.',
											'plume'
										) }
							</p>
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
						{ stopped ? (
							<div className="plume-generator__actions plume-generator__stopped-actions">
								<a
									className="components-button is-primary"
									href={ result.edit_url }
								>
									{ __( 'Open draft', 'plume' ) }
								</a>
								<Button
									variant="secondary"
									isDestructive
									isBusy={ deleting }
									disabled={ deleting }
									onClick={ deleteDraft }
								>
									{ __( 'Delete draft', 'plume' ) }
								</Button>
							</div>
						) : (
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
										label: __(
											'Write SEO fields',
											'plume'
										),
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
						) }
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
								setError( null );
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

				{ notice && (
					<Notice
						status="info"
						isDismissible={ false }
						className="plume-generator__notice"
					>
						{ notice }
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
