/**
 * Listing Featured Block — Editor registration.
 *
 * @package WBListora
 */

import { registerBlockType } from '@wordpress/blocks';
import { useBlockProps, InspectorControls } from '@wordpress/block-editor';
import {
	PanelBody,
	SelectControl,
	TextControl,
	ToggleControl,
	__experimentalNumberControl as NumberControl,
} from '@wordpress/components';
import { __ } from '@wordpress/i18n';
import ServerSideRender from '@wordpress/server-side-render';
import { SpacingControl, BoxShadowControl, BorderRadiusControl, DeviceVisibility, ListingTypeControl } from '../../shared/components';
import { useUniqueId } from '../../shared/hooks';
import metadata from '../../../blocks/listing-featured/block.json';

registerBlockType( metadata.name, {
	edit( { attributes, setAttributes, clientId } ) {
		const blockProps = useBlockProps();
		useUniqueId( clientId, attributes.uniqueId, setAttributes );

		return (
			<>
				<InspectorControls>
					<PanelBody title={ __( 'Content', 'wb-listora' ) }>
						<TextControl
							label={ __( 'Title', 'wb-listora' ) }
							help={ __( 'Leave empty for no title.', 'wb-listora' ) }
							value={ attributes.title }
							onChange={ ( title ) => setAttributes( { title } ) }
						/>
						<ToggleControl
							label={ __( 'Show the See all link', 'wb-listora' ) }
							checked={ attributes.showSeeAll }
							onChange={ ( showSeeAll ) => setAttributes( { showSeeAll } ) }
						/>
						<ListingTypeControl
							value={ attributes.listingType }
							onChange={ ( listingType ) => setAttributes( { listingType } ) }
						/>
						<NumberControl
							label={ __( 'Count', 'wb-listora' ) }
							value={ attributes.count }
							onChange={ ( count ) => setAttributes( { count: Number( count ) } ) }
							min={ 1 }
							max={ 20 }
						/>
						<NumberControl
							label={ __( 'Columns', 'wb-listora' ) }
							value={ attributes.columns }
							onChange={ ( columns ) => setAttributes( { columns: Number( columns ) } ) }
							min={ 1 }
							max={ 6 }
						/>
						<SelectControl
							label={ __( 'Sort By', 'wb-listora' ) }
							value={ attributes.sort }
							options={ [
								{ label: __( 'Featured', 'wb-listora' ), value: 'featured' },
								{ label: __( 'Newest', 'wb-listora' ), value: 'newest' },
								{ label: __( 'Rating', 'wb-listora' ), value: 'rating' },
							] }
							onChange={ ( sort ) => setAttributes( { sort } ) }
						/>
						<ToggleControl
							label={ __( 'Follow page filters', 'wb-listora' ) }
							help={ __( 'Narrow this block with the filters in the page address (keyword, category, location, type fields), and carry them to the "See all" link. Off keeps it a showcase.', 'wb-listora' ) }
							checked={ !! attributes.followPageFilters }
							onChange={ ( followPageFilters ) => setAttributes( { followPageFilters } ) }
						/>
					</PanelBody>
					<PanelBody title={ __( 'Layout', 'wb-listora' ) } initialOpen={ false }>
						<SpacingControl
							label={ __( 'Padding', 'wb-listora' ) }
							values={ attributes.padding }
							unit={ attributes.paddingUnit }
							onChange={ ( padding ) => setAttributes( { padding } ) }
							onUnitChange={ ( paddingUnit ) => setAttributes( { paddingUnit } ) }
						/>
						<SpacingControl
							label={ __( 'Margin', 'wb-listora' ) }
							values={ attributes.margin }
							unit={ attributes.marginUnit }
							onChange={ ( margin ) => setAttributes( { margin } ) }
							onUnitChange={ ( marginUnit ) => setAttributes( { marginUnit } ) }
						/>
					</PanelBody>
					<PanelBody title={ __( 'Style', 'wb-listora' ) } initialOpen={ false }>
						<BoxShadowControl
							enabled={ attributes.boxShadow }
							horizontal={ attributes.shadowHorizontal }
							vertical={ attributes.shadowVertical }
							blur={ attributes.shadowBlur }
							spread={ attributes.shadowSpread }
							color={ attributes.shadowColor }
							onToggle={ ( boxShadow ) => setAttributes( { boxShadow } ) }
							onChangeHorizontal={ ( shadowHorizontal ) => setAttributes( { shadowHorizontal } ) }
							onChangeVertical={ ( shadowVertical ) => setAttributes( { shadowVertical } ) }
							onChangeBlur={ ( shadowBlur ) => setAttributes( { shadowBlur } ) }
							onChangeSpread={ ( shadowSpread ) => setAttributes( { shadowSpread } ) }
							onChangeColor={ ( shadowColor ) => setAttributes( { shadowColor } ) }
						/>
						<BorderRadiusControl
							values={ attributes.borderRadius }
							unit={ attributes.borderRadiusUnit }
							onChange={ ( borderRadius ) => setAttributes( { borderRadius } ) }
							onUnitChange={ ( borderRadiusUnit ) => setAttributes( { borderRadiusUnit } ) }
						/>
					</PanelBody>
					<PanelBody title={ __( 'Visibility', 'wb-listora' ) } initialOpen={ false }>
						<DeviceVisibility
							hideOnDesktop={ attributes.hideOnDesktop }
							hideOnTablet={ attributes.hideOnTablet }
							hideOnMobile={ attributes.hideOnMobile }
							onChange={ ( vals ) => setAttributes( vals ) }
						/>
					</PanelBody>
				</InspectorControls>
				<div { ...blockProps }>
					<ServerSideRender
						block={ metadata.name }
						attributes={ attributes }
					/>
				</div>
			</>
		);
	},
	save() {
		return null;
	},
} );
