import { TextareaControl } from '@wordpress/components';
import { __, sprintf } from '@wordpress/i18n';
import SaveBar from './SaveBar';

const MAX_CHARS = 2000;

/**
 * Settings tab for defining the site-wide AI writing voice and persona.
 *
 * The text is part of the draft held by SettingsApp, so it is kept across tabs
 * and after a failed save. Text over 2 000 characters cannot be saved.
 *
 * @param {Object}   props
 * @param {Object}   props.values   Settings with the unsaved changes applied.
 * @param {Function} props.setDraft Adds a change to the draft.
 * @param {boolean}  props.disabled True while the draft is being saved.
 * @param {Object}   props.saveBar  Props for this tab's SaveBar.
 * @return {ReactElement}
 */
export default function VoiceTab( { values, setDraft, disabled, saveBar } ) {
	const value = values?.site_voice ?? '';
	const isOverLimit = value.length > MAX_CHARS;
	const countText = isOverLimit
		? sprintf(
				/* translators: 1: number of characters typed, 2: maximum number of characters allowed. */
				__(
					'%1$d of %2$d characters. Shorten the text to save it.',
					'plume'
				),
				value.length,
				MAX_CHARS
			)
		: sprintf(
				/* translators: 1: number of characters typed, 2: maximum number of characters allowed. */
				__( '%1$d / %2$d characters', 'plume' ),
				value.length,
				MAX_CHARS
			);

	return (
		<div className="plume-voice-tab plume-save-scope">
			<section className="plume-settings-section">
				<div className="plume-settings-section-header">
					<h3 className="plume-settings-section-title">
						{ __( 'Site Voice & Persona', 'plume' ) }
					</h3>
					<p className="plume-settings-section-desc">
						{ __(
							'Define the writing style, tone, and persona the AI should adopt across all features. These instructions are applied site-wide.',
							'plume'
						) }
					</p>
				</div>

				<TextareaControl
					label={ __( 'Your site’s voice', 'plume' ) }
					help={ countText }
					rows={ 10 }
					value={ value }
					placeholder={ __(
						'Describe the writing style and persona for AI responses…',
						'plume'
					) }
					onChange={ ( text ) => setDraft( { site_voice: text } ) }
					disabled={ disabled }
					__nextHasNoMarginBottom
				/>
			</section>

			<SaveBar { ...saveBar } blocked={ isOverLimit } />
		</div>
	);
}
