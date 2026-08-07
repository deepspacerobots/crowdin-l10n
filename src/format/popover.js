/**
 * Popover for editing a translation string and its per-locale values.
 */

import {
	Button,
	Flex,
	FlexItem,
	Notice,
	Popover,
	Spinner,
	TextControl,
	TextareaControl,
} from '@wordpress/components';
import { useAnchor } from '@wordpress/rich-text';
import { useEffect, useState } from '@wordpress/element';
import { useSelect } from '@wordpress/data';
import { __, sprintf } from '@wordpress/i18n';

import { fetchLocales, fetchString, saveString } from '../api';
import { ANCHOR_SETTINGS } from './constants';

export default function StringPopover( {
	contentRef,
	identifier,
	sourceText,
	isExisting,
	suggestedIdentifier,
	onApply,
	onRemove,
	onClose,
} ) {
	const anchor = useAnchor( {
		editableContentElement: contentRef?.current,
		settings: ANCHOR_SETTINGS,
	} );

	const postId = useSelect( ( select ) => select( 'core/editor' )?.getCurrentPostId(), [] );
	const postTitle = useSelect(
		( select ) => select( 'core/editor' )?.getEditedPostAttribute( 'title' ),
		[]
	);

	const [ locales, setLocales ] = useState( [] );
	const [ key, setKey ] = useState( identifier || suggestedIdentifier );
	const [ source, setSource ] = useState( sourceText );
	const [ values, setValues ] = useState( {} );
	const [ isLoading, setIsLoading ] = useState( true );
	const [ isSaving, setIsSaving ] = useState( false );
	const [ error, setError ] = useState( '' );

	useEffect( () => {
		let cancelled = false;

		Promise.all( [ fetchLocales(), identifier ? fetchString( identifier ).catch( () => null ) : null ] )
			.then( ( [ allLocales, existing ] ) => {
				if ( cancelled ) {
					return;
				}

				setLocales( ( allLocales || [] ).filter( ( l ) => ! l.isSource ) );

				if ( existing ) {
					setValues( existing.translations || {} );

					// Only adopt the stored source text when the editor could not supply
					// any. Overwriting unconditionally discards an inline edit and then
					// pushes the stale value straight back over it on save.
					if ( ! sourceText ) {
						setSource( existing.sourceText );
					}
				}

				setIsLoading( false );
			} )
			.catch( ( err ) => {
				if ( ! cancelled ) {
					setError( err?.message || __( 'Could not load translations.', 'crowdin-l10n' ) );
					setIsLoading( false );
				}
			} );

		return () => {
			cancelled = true;
		};
	}, [ identifier ] );

	const save = () => {
		setIsSaving( true );
		setError( '' );

		saveString( {
			identifier: key,
			source_text: source,
			// Context is what gives a translator orientation for a fragment lifted out
			// of a sentence. Without it they are translating three words in a vacuum.
			context: [ postTitle, sourceText ].filter( Boolean ).join( '\n' ),
			post_id: postId,
			translations: values,
		} )
			.then( () => {
				setIsSaving( false );
				// Hand the (possibly edited) source text back so the document is updated
				// too, not just the mirror.
				onApply( key, source );
				onClose();
			} )
			.catch( ( err ) => {
				setIsSaving( false );
				setError( err?.message || __( 'Could not save.', 'crowdin-l10n' ) );
			} );
	};

	return (
		<Popover
			anchor={ anchor }
			onClose={ onClose }
			placement="bottom-start"
			className="crl-popover"
			focusOnMount="firstElement"
		>
			<div className="crl-popover__inner">
				{ error && (
					<Notice status="error" isDismissible={ false }>
						{ error }
					</Notice>
				) }

				{ isLoading ? (
					<Flex justify="center">
						<Spinner />
					</Flex>
				) : (
					<>
						<TextControl
							label={ __( 'Translation key', 'crowdin-l10n' ) }
							value={ key }
							onChange={ setKey }
							disabled={ isExisting }
							help={
								isExisting
									? __(
											'The key is fixed once the string exists — renaming it would orphan every span already using it.',
											'crowdin-l10n'
									  )
									: __( 'Used as the Crowdin identifier. Edit it now if you want a readable name.', 'crowdin-l10n' )
							}
							__nextHasNoMarginBottom
						/>

						<TextareaControl
							label={ __( 'Source text', 'crowdin-l10n' ) }
							value={ source }
							onChange={ setSource }
							rows={ 2 }
							__nextHasNoMarginBottom
						/>

						{ locales.length === 0 && (
							<Notice status="warning" isDismissible={ false }>
								{ __( 'No target languages yet. Sync languages in the plugin settings.', 'crowdin-l10n' ) }
							</Notice>
						) }

						{ locales.map( ( locale ) => (
							<TextareaControl
								key={ locale.id }
								label={ sprintf(
									/* translators: 1: language name, 2: language code. */
									__( '%1$s (%2$s)', 'crowdin-l10n' ),
									locale.name,
									locale.id
								) }
								value={ values[ locale.id ] || '' }
								onChange={ ( next ) =>
									setValues( { ...values, [ locale.id ]: next } )
								}
								rows={ 2 }
								dir={ locale.direction }
								__nextHasNoMarginBottom
							/>
						) ) }

						<Flex className="crl-popover__actions">
							<FlexItem>
								<Button variant="primary" onClick={ save } isBusy={ isSaving } disabled={ isSaving || ! key }>
									{ __( 'Save', 'crowdin-l10n' ) }
								</Button>
							</FlexItem>
							{ isExisting && (
								<FlexItem>
									<Button variant="tertiary" isDestructive onClick={ onRemove }>
										{ __( 'Unlink', 'crowdin-l10n' ) }
									</Button>
								</FlexItem>
							) }
						</Flex>
					</>
				) }
			</div>
		</Popover>
	);
}
