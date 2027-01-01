<?php
/**
 * Loads the features added on top of Automattic's WordPress MCP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/** Filter every string in a request for users who cannot post unfiltered HTML. */
function wpmcp_ext_kses( $value ) {
	if ( is_array( $value ) ) {
		foreach ( $value as $key => $item ) {
			// URLs are escaped where they are used; filtering them here would turn & into &amp;.
			$value[ $key ] = ( is_string( $key ) && str_ends_with( $key, '_url' ) ) ? $item : wpmcp_ext_kses( $item );
		}
		return $value;
	}
	return is_string( $value ) ? wp_kses_post( $value ) : $value;
}

// Skip any file whose functions another copy (an mu-plugin, say) already defines.
if ( ! function_exists( 'handle_direct_multipart_upload' ) ) {
	require_once __DIR__ . '/google-doc-images.php';
}
if ( ! function_exists( 'lyt_pft_create' ) ) {
	require_once __DIR__ . '/post-templates.php';
}
if ( ! function_exists( 'wpmcp_upload_base64_media_to_wp' ) ) {
	require_once __DIR__ . '/media-base64.php';
}
if ( ! function_exists( 'wpmcp_cb_build' ) ) {
	require_once __DIR__ . '/content-source.php';
	require_once __DIR__ . '/content-build.php';
}

add_action(
	'wordpress_mcp_init',
	function () {
		require_once __DIR__ . '/upload-media-tool.php';
		( new Wpmcp_Ext_Upload_Tool() )->register_tool();
	}
);
