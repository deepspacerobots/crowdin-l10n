/**
 * Locale preview for the editor canvas.
 *
 * The post stores source text. Substituting translations into the RichText value
 * would mark the post dirty and, on save, persist the wrong language into
 * post_content — a data-loss bug rather than a cosmetic one. So the preview is done
 * entirely in CSS: a generated stylesheet replaces the rendered content of each span
 * without touching the underlying value.
 *
 * Previewed spans are made non-interactive, because the editable text underneath is
 * still the source string and caret offsets would not line up with what is displayed.
 */

import { PluginDocumentSettingPanel } from '@wordpress/editor';
import { SelectControl } from '@wordpress/components';
import { registerPlugin } from '@wordpress/plugins';
import { useEffect, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { __ } from '@wordpress/i18n';

import { fetchLocales } from '../api';
import apiFetch from '@wordpress/api-fetch';

const STYLE_ID = 'crl-preview-style';
const KEY_PATTERN = /data-crl-key="([^"]+)"/g;

/**
 * The canvas is iframed in modern WordPress, so styles must go into that document
 * rather than the admin one.
 *
 * @return {Document|null} The canvas document.
 */
function getCanvasDocument() {
	const iframe = document.querySelector( 'iframe[name="editor-canvas"]' );

	if ( iframe && iframe.contentDocument ) {
		return iframe.contentDocument;
	}

	// Non-iframed canvas (classic themes, or an older editor).
	return document.querySelector( '.editor-styles-wrapper' ) ? document : null;
}

/**
 * Escape a translation for use inside a CSS content: string.
 *
 * @param {string} text Raw text.
 * @return {string} Escaped text.
 */
function escapeForCss( text ) {
	return text
		.replace( /\\/g, '\\\\' )
		.replace( /"/g, '\\"' )
		.replace( /\n/g, '\\A ' );
}

function applyPreview( doc, rules ) {
	if ( ! doc ) {
		return;
	}

	let style = doc.getElementById( STYLE_ID );

	if ( ! style ) {
		style = doc.createElement( 'style' );
		style.id = STYLE_ID;
		doc.head.appendChild( style );
	}

	style.textContent = rules;
}

function PreviewPanel() {
	const [ locales, setLocales ] = useState( [] );
	const [ locale, setLocale ] = useState( '' );

	const content = useSelect(
		( select ) => select( 'core/editor' )?.getEditedPostContent(),
		[]
	);

	useEffect( () => {
		fetchLocales()
			.then( ( all ) => setLocales( ( all || [] ).filter( ( l ) => ! l.isSource ) ) )
			.catch( () => setLocales( [] ) );
	}, [] );

	useEffect( () => {
		const doc = getCanvasDocument();

		if ( ! locale ) {
			applyPreview( doc, '' );
			return;
		}

		const keys = Array.from( ( content || '' ).matchAll( KEY_PATTERN ) ).map( ( m ) => m[ 1 ] );

		if ( keys.length === 0 ) {
			applyPreview( doc, '' );
			return;
		}

		let cancelled = false;

		apiFetch( {
			path: `/crowdin-l10n/v1/strings?keys=${ encodeURIComponent(
				Array.from( new Set( keys ) ).join( ',' )
			) }`,
		} )
			.then( ( rows ) => {
				if ( cancelled ) {
					return;
				}

				const declarations = ( rows || [] )
					.map( ( row ) => {
						const value = row.translations?.[ locale ];

						if ( ! value ) {
							return '';
						}

						return `.crl-string[data-crl-key="${ row.identifier }"]{content:"${ escapeForCss(
							value
						) }";pointer-events:none;user-select:none;}`;
					} )
					.filter( Boolean )
					.join( '\n' );

				// Mark untranslated spans so a gap in coverage is visible rather than
				// silently showing source text that looks translated.
				const base =
					'.crl-string{outline:1px dashed rgba(0,0,0,.25);outline-offset:2px;}';

				applyPreview( getCanvasDocument(), base + '\n' + declarations );
			} )
			.catch( () => {} );

		return () => {
			cancelled = true;
		};
	}, [ locale, content ] );

	// Clear the stylesheet when the panel unmounts, so a preview cannot linger.
	useEffect( () => () => applyPreview( getCanvasDocument(), '' ), [] );

	return (
		<PluginDocumentSettingPanel
			name="crl-preview"
			title={ __( 'Translation preview', 'crowdin-l10n' ) }
			className="crl-preview-panel"
		>
			<SelectControl
				label={ __( 'Preview locale', 'crowdin-l10n' ) }
				value={ locale }
				options={ [
					{ label: __( 'Source (editing)', 'crowdin-l10n' ), value: '' },
					...locales.map( ( l ) => ( { label: `${ l.name } (${ l.id })`, value: l.id } ) ),
				] }
				onChange={ setLocale }
				help={ __(
					'Preview only. The post always stores source text, so switching locales never changes what is saved.',
					'crowdin-l10n'
				) }
				__nextHasNoMarginBottom
			/>
		</PluginDocumentSettingPanel>
	);
}

export function registerPreview() {
	registerPlugin( 'crowdin-l10n-preview', { render: PreviewPanel } );
}
