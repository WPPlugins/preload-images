/**
 * Preload Images – block editor (Gutenberg) sidebar panel.
 *
 * Plain JavaScript using WordPress globals, so no build step is needed.
 */
( function ( wp ) {
	'use strict';

	if ( ! wp || ! wp.plugins || ! wp.data || ! wp.coreData ) {
		return;
	}

	var el = wp.element.createElement;
	var __ = wp.i18n.__;
	var registerPlugin = wp.plugins.registerPlugin;
	var useSelect = wp.data.useSelect;
	var useEntityProp = wp.coreData.useEntityProp;
	var TextareaControl = wp.components.TextareaControl;
	var Button = wp.components.Button;
	var blockEditor = wp.blockEditor || {};
	var MediaUpload = blockEditor.MediaUpload;
	var MediaUploadCheck = blockEditor.MediaUploadCheck;

	// WP 6.6+ moved the panel to wp.editor; fall back to wp.editPost for older versions.
	var PluginDocumentSettingPanel =
		( wp.editor && wp.editor.PluginDocumentSettingPanel ) ||
		( wp.editPost && wp.editPost.PluginDocumentSettingPanel );

	var settings = window.preloadImagesEditor || {};
	var META_KEY = settings.metaKey || 'preload_image_urls';
	var POST_TYPES = settings.postTypes || [];

	if ( ! PluginDocumentSettingPanel ) {
		return;
	}

	function toList( value ) {
		return ( value || '' )
			.split( /\r\n|\r|\n/ )
			.map( function ( line ) {
				return line.trim();
			} )
			.filter( Boolean );
	}

	function PreloadImagesPanel() {
		var postType = useSelect( function ( select ) {
			return select( 'core/editor' ).getCurrentPostType();
		}, [] );

		var entity = useEntityProp( 'postType', postType, 'meta' );
		var meta = entity[ 0 ] || {};
		var setMeta = entity[ 1 ];

		if ( POST_TYPES.indexOf( postType ) === -1 ) {
			return null;
		}

		var value = meta[ META_KEY ] || '';
		var urls = toList( value );

		function update( next ) {
			var changes = {};
			changes[ META_KEY ] = next;
			setMeta( Object.assign( {}, meta, changes ) );
		}

		function addFromMedia( media ) {
			var picked = ( Array.isArray( media ) ? media : [ media ] )
				.map( function ( item ) {
					return item && item.url;
				} )
				.filter( Boolean );

			var merged = urls.concat( picked ).filter( function ( url, index, all ) {
				return all.indexOf( url ) === index;
			} );

			update( merged.join( '\n' ) );
		}

		var children = [
			el( TextareaControl, {
				key: 'urls',
				label: __( 'Image URLs', 'preload-images' ),
				help: __( 'One URL per line. Loaded only on this page, in addition to the common image URLs.', 'preload-images' ),
				value: value,
				rows: 6,
				onChange: update,
				__nextHasNoMarginBottom: true,
			} ),
		];

		if ( MediaUpload && MediaUploadCheck ) {
			children.push(
				el(
					MediaUploadCheck,
					{ key: 'media' },
					el( MediaUpload, {
						allowedTypes: [ 'image' ],
						multiple: true,
						onSelect: addFromMedia,
						render: function ( props ) {
							return el(
								Button,
								{
									variant: 'secondary',
									onClick: props.open,
									style: { marginTop: '12px' },
								},
								__( 'Add from Media Library', 'preload-images' )
							);
						},
					} )
				)
			);
		}

		if ( urls.length ) {
			children.push(
				el(
					'p',
					{ key: 'count', style: { marginTop: '8px', color: '#757575' } },
					/* translators: %d: number of images. */
					__( 'Images to preload:', 'preload-images' ) + ' ' + urls.length
				)
			);
		}

		return el(
			PluginDocumentSettingPanel,
			{
				name: 'preload-images-panel',
				title: __( 'Preload Images', 'preload-images' ),
				className: 'preload-images-panel',
			},
			children
		);
	}

	registerPlugin( 'preload-images', {
		render: PreloadImagesPanel,
		icon: 'images-alt',
	} );
} )( window.wp );
