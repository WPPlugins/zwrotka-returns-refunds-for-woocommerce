import { __ } from '@wordpress/i18n';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import { PanelBody, TextControl } from '@wordpress/components';
import ServerSideRender from '@wordpress/server-side-render';
import metadata from './block.json';

export default function Edit( { attributes, setAttributes } ) {
	return (
		<div { ...useBlockProps() }>
			<InspectorControls>
				<PanelBody title={ __( 'Button settings', 'zwrotka-returns-refunds-for-woocommerce' ) }>
					<TextControl label={ __( 'Label', 'zwrotka-returns-refunds-for-woocommerce' ) } value={ attributes.label } onChange={ ( label ) => setAttributes( { label } ) } />
					<TextControl
						label={ __( 'URL (empty = the form page from settings)', 'zwrotka-returns-refunds-for-woocommerce' ) }
						value={ attributes.url }
						onChange={ ( url ) => setAttributes( { url } ) }
					/>
				</PanelBody>
			</InspectorControls>
			<ServerSideRender block={ metadata.name } attributes={ attributes } />
		</div>
	);
}
