/**
 * Inline translation format.
 *
 * A format rather than a block, because these strings live mid-sentence inside a
 * paragraph and blocks cannot nest there. Formats always render a wrapper element, so
 * this uses the lightest one available: a span carrying the identifier.
 *
 * The text stored in post_content is always the SOURCE language. Translations are
 * swapped in server-side at render time, which keeps the default locale free of
 * lookups and makes a missing translation degrade to correct source text.
 */

import { registerFormatType } from '@wordpress/rich-text';
import { __ } from '@wordpress/i18n';

import Edit from './edit';
import { ATTRIBUTES, FORMAT_CLASS, FORMAT_NAME, FORMAT_TAG } from './constants';

export function registerFormat() {
	registerFormatType( FORMAT_NAME, {
		title: __( 'Translation string', 'crowdin-l10n' ),
		tagName: FORMAT_TAG,
		className: FORMAT_CLASS,
		attributes: ATTRIBUTES,
		edit: Edit,
	} );
}
