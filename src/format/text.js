/**
 * Locate the active format run inside a RichText value.
 *
 * slice( value ) only covers the current selection, which is empty when the caret is
 * simply placed inside a span — the common case when reopening the popover on an
 * existing string. Walking the format runs gives the span's real boundaries whether or
 * not anything is selected, which is what both reading and rewriting the source text
 * depend on.
 */

/**
 * @param {Object} value      RichText value.
 * @param {string} formatName Format type name.
 * @return {{from: number, to: number}|null} Run boundaries, or null when not inside one.
 */
export function getFormatRange( value, formatName ) {
	const { formats, text, start } = value;

	if ( ! text ) {
		return null;
	}

	const at = typeof start === 'number' ? start : 0;

	const has = ( i ) =>
		i >= 0 &&
		i < text.length &&
		Array.isArray( formats[ i ] ) &&
		formats[ i ].some( ( f ) => f.type === formatName );

	// The caret can sit either just before or just after a formatted character.
	let pivot = -1;

	if ( has( at ) ) {
		pivot = at;
	} else if ( has( at - 1 ) ) {
		pivot = at - 1;
	}

	if ( pivot === -1 ) {
		return null;
	}

	let from = pivot;
	while ( has( from - 1 ) ) {
		from -= 1;
	}

	let to = pivot;
	while ( has( to ) ) {
		to += 1;
	}

	return { from, to };
}

/**
 * @param {Object} value      RichText value.
 * @param {string} formatName Format type name.
 * @return {string} The formatted run's text, or an empty string.
 */
export function getFormatText( value, formatName ) {
	const range = getFormatRange( value, formatName );

	return range ? value.text.slice( range.from, range.to ) : '';
}
