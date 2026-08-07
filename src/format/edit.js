/**
 * Toolbar entry point for the inline translation format.
 */

import { RichTextToolbarButton } from '@wordpress/block-editor';
import {
	applyFormat,
	create,
	getTextContent,
	insert,
	removeFormat,
	slice,
} from '@wordpress/rich-text';
import { useState } from '@wordpress/element';
import { __ } from '@wordpress/i18n';

import StringPopover from './popover';
import { FORMAT_NAME } from './constants';
import { getFormatRange, getFormatText } from './text';
import { generateIdentifier } from '../api';

export default function Edit( { isActive, value, onChange, contentRef, activeAttributes } ) {
	const [ isOpen, setIsOpen ] = useState( false );

	const identifier = activeAttributes?.key || '';

	// On an existing string, the span's own text wins over the selection: the caret is
	// usually collapsed inside it, and post_content is the authority for source text.
	const selectedText = isActive
		? getFormatText( value, FORMAT_NAME ) || getTextContent( slice( value ) )
		: getTextContent( slice( value ) );

	// Applying to an empty selection would create a span with no source text, which
	// has nothing to translate and nothing to fall back to.
	const canApply = isActive || selectedText.trim().length > 0;

	/**
	 * Write the string back into the document.
	 *
	 * Source text lives in post_content, not in the mirror — it is what renders for the
	 * source locale, with no lookup at all. So editing the source in the popover has to
	 * rewrite the editor's text as well; updating only the mirror would leave the
	 * editor and the front end showing the old wording, and the next post save would
	 * copy that stale text back over the change.
	 *
	 * @param {string} key        Identifier.
	 * @param {string} sourceText Possibly edited source text.
	 */
	const apply = ( key, sourceText ) => {
		const range = getFormatRange( value, FORMAT_NAME );
		const from = range ? range.from : value.start;
		let to = range ? range.to : value.end;

		let next = value;
		const current = value.text.slice( from, to );

		if ( typeof sourceText === 'string' && sourceText.length > 0 && sourceText !== current ) {
			next = insert( value, create( { text: sourceText } ), from, to );
			to = from + sourceText.length;
		}

		onChange(
			applyFormat(
				next,
				{
					type: FORMAT_NAME,
					attributes: {
						key,
						ts: String( Math.floor( Date.now() / 1000 ) ),
					},
				},
				from,
				to
			)
		);
	};

	const remove = () => {
		onChange( removeFormat( value, FORMAT_NAME ) );
		setIsOpen( false );
	};

	return (
		<>
			<RichTextToolbarButton
				icon="translation"
				title={ __( 'Translation string', 'crowdin-l10n' ) }
				isActive={ isActive }
				onClick={ () => canApply && setIsOpen( true ) }
			/>
			{ isOpen && (
				<StringPopover
					contentRef={ contentRef }
					identifier={ identifier }
					sourceText={ selectedText }
					isExisting={ isActive }
					suggestedIdentifier={ generateIdentifier() }
					onApply={ apply }
					onRemove={ remove }
					onClose={ () => setIsOpen( false ) }
				/>
			) }
		</>
	);
}
