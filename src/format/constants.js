/**
 * Format identity, kept dependency-free.
 *
 * index -> edit -> popover all need these. Importing them from index would create a
 * cycle that only happens to work because the values are read at render time; a
 * standalone module removes the hazard entirely.
 */

export const FORMAT_NAME = 'crowdin-l10n/string';
export const FORMAT_TAG = 'span';
export const FORMAT_CLASS = 'crl-string';

export const ATTRIBUTES = {
	key: 'data-crl-key',
	ts: 'data-crl-ts',
};

/**
 * Minimal shape useAnchor() needs to locate the formatted element.
 */
export const ANCHOR_SETTINGS = {
	tagName: FORMAT_TAG,
	className: FORMAT_CLASS,
};
