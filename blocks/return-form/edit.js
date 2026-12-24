import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl, ToggleControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Form settings', 'zwrotka-returns-refunds-for-woocommerce' ) }>
					<TextControl
						label={ __( 'Request types (comma separated: withdrawal, complaint, cancellation)', 'zwrotka-returns-refunds-for-woocommerce' ) }
						value={ attributes.types }
						onChange={ ( types ) => setAttributes( { types } ) }
					/>
					<ToggleControl
						label={ __( 'Let customers pick items', 'zwrotka-returns-refunds-for-woocommerce' ) }
						checked={ !! attributes.show_items }
						onChange={ ( show_items ) => setAttributes( { show_items } ) }
					/>
					<TextControl label={ __( 'Title', 'zwrotka-returns-refunds-for-woocommerce' ) } value={ attributes.title } onChange={ ( title ) => setAttributes( { title } ) } />
					<TextControl label={ __( 'Intro', 'zwrotka-returns-refunds-for-woocommerce' ) } value={ attributes.intro } onChange={ ( intro ) => setAttributes( { intro } ) } />
					<TextControl label={ __( 'Button label', 'zwrotka-returns-refunds-for-woocommerce' ) } value={ attributes.button_label } onChange={ ( button_label ) => setAttributes( { button_label } ) } />
					<TextControl label={ __( 'Confirm button label', 'zwrotka-returns-refunds-for-woocommerce' ) } value={ attributes.confirm_label } onChange={ ( confirm_label ) => setAttributes( { confirm_label } ) } />
				</PanelBody>
			</InspectorControls>
			<ServerSideRender block={ metadata.name } attributes={ attributes } />
		</div>
	);
}
