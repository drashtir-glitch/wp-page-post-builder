<?php
/**
 * Custom REST endpoint: upload media via a base64-encoded JSON payload.
 *
 * Problem this solves: AI/MCP clients can only send JSON request bodies.
 * The core /wp/v2/media endpoint requires multipart/form-data or a raw
 * binary body with a Content-Disposition header — neither of which a
 * JSON-only proxy (like run_api_function) can produce. This route accepts
 * base64 text instead, decodes it server-side, and hands it to WordPress's
 * normal media-sideload pipeline so the result is a real attachment with
 * thumbnails, metadata, etc.
 *
 * Endpoint: POST /wp-json/wpmcp/v1/media/upload-base64
 *
 * Request JSON body:
 * {
 *   "filename":  "screenshot.png",
 *   "file_data": "<base64 bytes, with or without a data: URI prefix>",
 *   "title":     "Optional title",
 *   "alt_text":  "Optional alt text",
 *   "caption":   "Optional caption",
 *   "post_id":   0   // optional, attach to a post/page id
 * }
 *
 * Response JSON body:
 * {
 *   "media_id":   123,
 *   "source_url": "https://yoursite.com/wp-content/uploads/2026/06/screenshot.png",
 *   "mime_type":  "image/png"
 * }
 *
 * Drop this file in your plugin (e.g. includes/media-upload-base64.php)
 * and require it from your main plugin file, or paste the contents
 * directly into your main plugin file if you're keeping things in one
 * place.
 */

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

// already defines them. If the functions exist, skip the rest of this file.
// if ( function_exists( 'wpmcp_upload_base64_media_to_wp' ) || function_exists( 'wpmcp_upload_base64_permission_check' ) ) {
// var_dump( function_exists( 'wpmcp_upload_base64_media_to_wp' ) );
// var_dump( function_exists( 'wpmcp_upload_base64_permission_check' ) );
// exit;
// return;
// }

add_action( 'rest_api_init', function () {

	register_rest_route(
		'wpmcp/v1',
		'/media/upload-base64',
		array(
			'methods'             => 'POST',
			'callback'            => 'wpmcp_upload_base64_media_to_wp',
			'permission_callback' => 'wpmcp_upload_base64_permission_check',
			'args' => array(
				'filename'      => array( 'type' => 'string', 'required' => true ),
				'file_data'     => array( 'type' => 'string', 'required' => true ),
				'title'         => array( 'type' => 'string' ),
				'alt_text'      => array( 'type' => 'string' ),
				'caption'       => array( 'type' => 'string' ),
				'post_id'       => array( 'type' => 'integer', 'default' => 0 ),
				'mime_type'     => array( 'type' => 'string' ),
				'max_dimension' => array( 'type' => 'integer', 'default' => 1920 ),
				'quality'       => array( 'type' => 'integer', 'default' => 82 ),
				'skip_subsizes' => array( 'type' => 'boolean', 'default' => true ),
			),
		)
	);
} );

/**
 * Permission check.
 *
 * IMPORTANT: adjust this to match however your MCP plugin already
 * authenticates the JWT Bearer token on its other routes. If your plugin
 * hooks into `determine_current_user` to set the current user from the
 * JWT's user_id claim, current_user_can() below will already work
 * correctly with no changes. If it uses a separate custom check, call
 * that same function here instead so this route is gated consistently
 * with the rest of your MCP server.
 */
function wpmcp_upload_base64_permission_check( WP_REST_Request $request ) {
	return current_user_can( 'upload_files' );
}

// function wpmcp_upload_base64_media_to_wp( WP_REST_Request $request ) {
// 	$filename  = $request->get_param( 'filename' );
// 	$file_data = $request->get_param( 'file_data' );
// 	$title     = $request->get_param( 'title' );
// 	$alt_text  = $request->get_param( 'alt_text' );
// 	$caption   = $request->get_param( 'caption' );
// 	$post_id   = (int) $request->get_param( 'post_id' );

// 	// Strip a data: URI prefix if present (e.g. "data:image/png;base64,...."),
// 	// since some clients include it and some send raw base64 only.
// 	if ( preg_match( '#^data:([a-zA-Z0-9/+.-]+);base64,(.*)$#', $file_data, $matches ) ) {
// 		$file_data = $matches[2];
// 	}

// 	$decoded = base64_decode( $file_data, true );

// 	if ( false === $decoded ) {
// 		return new WP_Error(
// 			'wpmcp_invalid_base64',
// 			'file_data could not be decoded as base64.',
// 			array( 'status' => 400 )
// 		);
// 	}

// 	if ( empty( $decoded ) ) {
// 		return new WP_Error(
// 			'wpmcp_empty_file',
// 			'Decoded file_data is empty.',
// 			array( 'status' => 400 )
// 		);
// 	}

// 	$filename = sanitize_file_name( $filename );
// 	$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
// 	$detected_mime = '';
// 	if ( function_exists( 'finfo_buffer' ) ) {
// 		$info = finfo_open( FILEINFO_MIME_TYPE );
// 		if ( $info ) {
// 			$detected_mime = finfo_buffer( $info, $decoded );
// 			finfo_close( $info );
// 		}
// 	}

// 	if ( empty( $detected_mime ) && preg_match( '#^data:([^;]+);base64,#', $request->get_param( 'file_data' ), $matches ) ) {
// 		$detected_mime = $matches[1];
// 	}

// 	$mime_to_ext = array(
// 		'image/jpeg'    => 'jpg',
// 		'image/jpg'     => 'jpg',
// 		'image/pjpeg'   => 'jpg',
// 		'image/png'     => 'png',
// 		'image/gif'     => 'gif',
// 		'image/webp'    => 'webp',
// 		'image/bmp'     => 'bmp',
// 		'image/tiff'    => 'tif',
// 		'image/x-icon'  => 'ico',
// 		'image/svg+xml' => 'svg',
// 		'image/jp2'     => 'jpg',
// 		'image/jpx'     => 'jpg',
// 	);

// 	if ( ! empty( $detected_mime ) && isset( $mime_to_ext[ $detected_mime ] ) ) {
// 		$good_ext = $mime_to_ext[ $detected_mime ];
// 		if ( $good_ext !== $extension ) {
// 			$filename = preg_replace( '/\.[^.]+$/', '.' . $good_ext, $filename );
// 			$extension = $good_ext;
// 		}
// 	}

// 	$mime_hint = $request->get_param( 'mime_type' );
// 	$filetype = wp_check_filetype( $filename );
// 	$error_log_data = array(
// 		'filename' => $filename,
// 		'extension' => $extension,
// 		'mime_hint' => $mime_hint,
// 		'detected_mime' => $detected_mime,
// 		'filetype' => $filetype,
// 		'allowed' => get_allowed_mime_types(),
// 	);
// 	error_log( '[pdf-draft-importer] helper filetype check: ' . wp_json_encode( $error_log_data ) );
// 	if ( empty( $filetype['type'] ) ) {
// 		$allowed = get_allowed_mime_types();
// 		$mime_to_ext = array(
// 			'image/jpeg'    => 'jpg',
// 			'image/jpg'     => 'jpg',
// 			'image/pjpeg'   => 'jpg',
// 			'image/png'     => 'png',
// 			'image/gif'     => 'gif',
// 			'image/webp'    => 'webp',
// 			'image/bmp'     => 'bmp',
// 			'image/tiff'    => 'tif',
// 			'image/x-icon'  => 'ico',
// 			'image/svg+xml' => 'svg',
// 			'image/jp2'     => 'jpg',
// 			'image/jpx'     => 'jpg',
// 		);

// 		$trusted_mime = '';
// 		if ( ! empty( $mime_hint ) ) {
// 			$trusted_mime = $mime_hint;
// 		} elseif ( ! empty( $detected_mime ) ) {
// 			$trusted_mime = $detected_mime;
// 		}

// 		if ( ! empty( $trusted_mime ) && in_array( $trusted_mime, $allowed, true ) ) {
// 			$filetype = array(
// 				'ext'  => isset( $mime_to_ext[ $trusted_mime ] ) ? $mime_to_ext[ $trusted_mime ] : $extension,
// 				'type' => $trusted_mime,
// 			);
// 		}
// 	}

// 	if ( empty( $filetype['type'] ) ) {
// 		return new WP_Error(
// 			'wpmcp_disallowed_filetype',
// 			sprintf( 'File type for "%s" is not allowed.', $filename ),
// 			array( 'status' => 400 )
// 		);
// 	}

// 	// Write the decoded bytes to a temp file so we can hand it to
// 	// media_handle_sideload(), which does all the normal WP processing:
// 	// moving into uploads/, generating image sizes, creating the
// 	// attachment post, etc.
// 	$tmp_file = wp_tempnam( $filename );

// 	if ( ! $tmp_file ) {
// 		return new WP_Error(
// 			'wpmcp_tmp_file_failed',
// 			'Could not create a temporary file on the server.',
// 			array( 'status' => 500 )
// 		);
// 	}

// 	$bytes_written = file_put_contents( $tmp_file, $decoded );

// 	if ( false === $bytes_written ) {
// 		@unlink( $tmp_file );
// 		return new WP_Error(
// 			'wpmcp_write_failed',
// 			'Could not write decoded file data to disk.',
// 			array( 'status' => 500 )
// 		);
// 	}



// 	$file_array = array(
// 		'name'     => $filename,
// 		'tmp_name' => $tmp_file,
// 		'type'     => ! empty( $filetype['type'] ) ? $filetype['type'] : ( ! empty( $detected_mime ) ? $detected_mime : 'application/octet-stream' ),
// 	);
// 	error_log( '[pdf-draft-importer] helper file array: ' . wp_json_encode( $file_array ) );

// 	$attachment_id = media_handle_sideload( $file_array, $post_id );
// 	if ( is_wp_error( $attachment_id ) ) {
// 		error_log( '[pdf-draft-importer] media_handle_sideload error: ' . $attachment_id->get_error_message() . ' - ' . wp_json_encode( $attachment_id->get_error_data() ) );
// 	}

// 	// media_handle_sideload() unlinks tmp_file on success; clean up
// 	// defensively in case it failed before reaching that point.
// 	if ( file_exists( $tmp_file ) ) {
// 		@unlink( $tmp_file );
// 	}

// 	if ( is_wp_error( $attachment_id ) ) {
// 		return $attachment_id;
// 	}

// 	$update = array();

// 	if ( ! empty( $title ) ) {
// 		$update['post_title'] = sanitize_text_field( $title );
// 	}

// 	if ( ! empty( $caption ) ) {
// 		$update['post_excerpt'] = sanitize_text_field( $caption );
// 	}

// 	if ( ! empty( $update ) ) {
// 		$update['ID'] = $attachment_id;
// 		wp_update_post( $update );
// 	}

// 	if ( ! empty( $alt_text ) ) {
// 		update_post_meta( $attachment_id, '_wp_attachment_image_alt', sanitize_text_field( $alt_text ) );
// 	}

// 	return rest_ensure_response(
// 		array(
// 			'media_id'   => $attachment_id,
// 			'source_url' => wp_get_attachment_url( $attachment_id ),
// 			'mime_type'  => $filetype['type'],
// 		)
// 	);
// }


/**
 * Updated version of wpmcp_upload_base64_media_to_wp().
 *
 * Changes from the original:
 *   1. Early validation of required params (filename, file_data) -> clean WP_Error
 *      instead of null-arg deprecation warnings on PHP 8+.
 *   2. Base64 payload size cap before decoding, to avoid memory exhaustion on huge
 *      uploads (configurable via `max_base64_bytes`, default ~15MB decoded).
 *   3. SVG is rejected by default (stored-XSS risk via inline <script> in SVG).
 *      Pass `allow_svg=true` only if you also sanitize SVGs elsewhere — this
 *      function does NOT sanitize SVG markup.
 *   4. Filename is now kept in sync with the resolved extension in the fallback
 *      mime-hint branch, so the file written to disk always matches $filetype.
 *
 * Reminder (not shown in this snippet): make sure the route registration uses a
 * real permission_callback, e.g. `current_user_can( 'upload_files' )`, not
 * `__return_true`.
 */
function wpmcp_upload_base64_media_to_wp( WP_REST_Request $request ) {

	// ── 1. Give this request room to breathe ───────────────────────────
	// Suppressed with @ because some managed hosts disable these.
	// If they stick, great; if not, the client-side preprocessing below
	// still keeps the actual work well under any reasonable limit.
	// @set_time_limit( 180 );
	// @ini_set( 'memory_limit', '1024M' );

	// ── 2. Read + validate required params ─────────────────────────────
	$filename  = $request->get_param( 'filename' );
	$file_data = $request->get_param( 'file_data' );
	$title     = $request->get_param( 'title' );
	$alt_text  = $request->get_param( 'alt_text' );
	$caption   = $request->get_param( 'caption' );
	$post_id   = (int) $request->get_param( 'post_id' );
	$mime_hint = $request->get_param( 'mime_type' );
	$allow_svg = filter_var( $request->get_param( 'allow_svg' ), FILTER_VALIDATE_BOOLEAN );

	if ( empty( $filename ) || ! is_string( $filename ) ) {
		return new WP_Error(
			'wpmcp_missing_filename',
			'The "filename" parameter is required.',
			array( 'status' => 400 )
		);
	}

	if ( empty( $file_data ) || ! is_string( $file_data ) ) {
		return new WP_Error(
			'wpmcp_missing_file_data',
			'The "file_data" parameter is required.',
			array( 'status' => 400 )
		);
	}

	// Preprocessing knobs (with sane defaults).
	$max_dimension = (int) $request->get_param( 'max_dimension' );
	if ( $max_dimension <= 0 ) {
		$max_dimension = 1920;
	}
	$quality = (int) $request->get_param( 'quality' );
	if ( $quality <= 0 || $quality > 100 ) {
		$quality = 82;
	}
	$skip_subsizes = filter_var(
		$request->get_param( 'skip_subsizes' ),
		FILTER_VALIDATE_BOOLEAN
	);

	// Cap on the *decoded* payload size. Base64 inflates size by ~4/3, so we
	// check the raw string length before decoding to fail fast on huge uploads.
	$max_base64_bytes = (int) $request->get_param( 'max_base64_bytes' );
	if ( $max_base64_bytes <= 0 ) {
		$max_base64_bytes = 20 * 1024 * 1024; // ~15MB decoded, 20MB base64.
	}
	if ( strlen( $file_data ) > $max_base64_bytes ) {
		return new WP_Error(
			'wpmcp_payload_too_large',
			'file_data exceeds the maximum allowed size.',
			array( 'status' => 413 )
		);
	}

	// ── 3. Strip data URI prefix, decode base64 ────────────────────────
	if ( preg_match( '#^data:([a-zA-Z0-9/+.-]+);base64,(.*)$#', $file_data, $m ) ) {
		if ( empty( $mime_hint ) ) {
			$mime_hint = $m[1];
		}
		$file_data = $m[2];
	}

	$decoded = base64_decode( $file_data, true );
	if ( false === $decoded || '' === $decoded ) {
		return new WP_Error(
			'wpmcp_invalid_base64',
			'file_data could not be decoded as base64 or was empty.',
			array( 'status' => 400 )
		);
	}

	// ── 4. Resolve MIME + fix filename extension ───────────────────────
	$filename  = sanitize_file_name( $filename );
	$extension = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );

	$detected_mime = '';
	if ( function_exists( 'finfo_buffer' ) ) {
		$info = finfo_open( FILEINFO_MIME_TYPE );
		if ( $info ) {
			$detected_mime = finfo_buffer( $info, $decoded );
			finfo_close( $info );
		}
	}

	// Reject SVG by default — it isn't rasterized below, and unsanitized SVG
	// can carry embedded <script>, making this a stored-XSS vector if the
	// site's upload_mimes filter allows it through.
	$is_svg = ( 'image/svg+xml' === $detected_mime || 'svg' === $extension );
	if ( $is_svg && ! $allow_svg ) {
		return new WP_Error(
			'wpmcp_svg_not_allowed',
			'SVG uploads are disabled by default on this endpoint. Pass allow_svg=true only if SVGs are sanitized elsewhere in your stack.',
			array( 'status' => 400 )
		);
	}

	$mime_to_ext = array(
		'image/jpeg'    => 'jpg',
		'image/jpg'     => 'jpg',
		'image/pjpeg'   => 'jpg',
		'image/png'     => 'png',
		'image/gif'     => 'gif',
		'image/webp'    => 'webp',
		'image/bmp'     => 'bmp',
		'image/tiff'    => 'tif',
		'image/x-icon'  => 'ico',
		'image/svg+xml' => 'svg',
	);

	// If detected MIME disagrees with the extension, trust the MIME and rename.
	if ( ! empty( $detected_mime ) && isset( $mime_to_ext[ $detected_mime ] ) ) {
		$good_ext = $mime_to_ext[ $detected_mime ];
		if ( $good_ext !== $extension ) {
			$filename  = preg_replace( '/\.[^.]+$/', '.' . $good_ext, $filename );
			$extension = $good_ext;
		}
	}

	$filetype = wp_check_filetype( $filename );
	if ( empty( $filetype['type'] ) ) {
		$trusted_mime = $mime_hint ?: $detected_mime;
		$allowed      = get_allowed_mime_types();
		if ( $trusted_mime && in_array( $trusted_mime, $allowed, true ) ) {
			$resolved_ext = $mime_to_ext[ $trusted_mime ] ?? $extension;
			// Keep filename in sync with the resolved extension so the file
			// written to disk always matches $filetype.
			if ( $resolved_ext !== $extension ) {
				$filename = preg_replace( '/\.[^.]+$/', '.' . $resolved_ext, $filename );
			}
			$filetype = array(
				'ext'  => $resolved_ext,
				'type' => $trusted_mime,
			);
		}
	}

	if ( empty( $filetype['type'] ) ) {
		return new WP_Error(
			'wpmcp_disallowed_filetype',
			sprintf( 'File type for "%s" is not allowed.', $filename ),
			array( 'status' => 400 )
		);
	}

	// ── 5. Write bytes to tmp file ─────────────────────────────────────
	$tmp_file = wp_tempnam( $filename );
	if ( ! $tmp_file ) {
		return new WP_Error(
			'wpmcp_tmp_file_failed',
			'Could not create a temporary file.',
			array( 'status' => 500 )
		);
	}

	if ( false === file_put_contents( $tmp_file, $decoded ) ) {
		@unlink( $tmp_file );
		return new WP_Error(
			'wpmcp_write_failed',
			'Could not write decoded data to disk.',
			array( 'status' => 500 )
		);
	}

	// Free the big strings before we do image work — they can be several MB each.
	unset( $file_data, $decoded );

	// ── 6. Server-side preprocessing: resize + re-encode ───────────────
	// Only rasterizable formats — leave SVG/GIF/ICO alone.
	$rasterizable = array( 'image/jpeg', 'image/png', 'image/webp' );
	if ( in_array( $filetype['type'], $rasterizable, true ) ) {
		$editor = wp_get_image_editor( $tmp_file );
		if ( ! is_wp_error( $editor ) ) {
			$size = $editor->get_size();
			if ( is_array( $size )
				&& ( $size['width'] > $max_dimension || $size['height'] > $max_dimension ) ) {
				$editor->resize( $max_dimension, $max_dimension, false );
			}
			$editor->set_quality( $quality );
			$saved = $editor->save( $tmp_file );
			if ( is_wp_error( $saved ) ) {
				error_log(
					'[wpmcp-media] preprocess save failed: '
					. $saved->get_error_message()
				);
			}
		}
	}

	// ── 7. Optionally skip WP thumbnail generation ─────────────────────
	// When the source is already display-sized, subsizes are pure overhead.
	$skip_sizes_filter  = null;
	$skip_big_threshold = null;
	if ( $skip_subsizes ) {
		$skip_sizes_filter = function () {
			return array();
		};
		add_filter( 'intermediate_image_sizes_advanced', $skip_sizes_filter );

		$skip_big_threshold = '__return_false';
		add_filter( 'big_image_size_threshold', $skip_big_threshold );
	}

	// ── 8. Sideload ────────────────────────────────────────────────────
	// Ensure sideload deps are loaded — REST context won't autoload them.
	if ( ! function_exists( 'media_handle_sideload' ) ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/media.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';
	}

	$file_array = array(
		'name'     => $filename,
		'tmp_name' => $tmp_file,
		'type'     => $filetype['type'],
	);

	$attachment_id = media_handle_sideload( $file_array, $post_id );

	// Restore filters no matter what.
	if ( $skip_sizes_filter ) {
		remove_filter( 'intermediate_image_sizes_advanced', $skip_sizes_filter );
	}
	if ( $skip_big_threshold ) {
		remove_filter( 'big_image_size_threshold', $skip_big_threshold );
	}

	// Defensive tmp cleanup (sideload usually handles it on success).
	if ( file_exists( $tmp_file ) ) {
		@unlink( $tmp_file );
	}

	if ( is_wp_error( $attachment_id ) ) {
		error_log(
			'[wpmcp-media] sideload failed: '
			. $attachment_id->get_error_message()
		);
		return $attachment_id;
	}

	// ── 9. Post-upload metadata ────────────────────────────────────────
	$update = array();
	if ( ! empty( $title ) ) {
		$update['post_title'] = sanitize_text_field( $title );
	}
	if ( ! empty( $caption ) ) {
		$update['post_excerpt'] = sanitize_text_field( $caption );
	}
	if ( ! empty( $update ) ) {
		$update['ID'] = $attachment_id;
		wp_update_post( $update );
	}
	if ( ! empty( $alt_text ) ) {
		update_post_meta(
			$attachment_id,
			'_wp_attachment_image_alt',
			sanitize_text_field( $alt_text )
		);
	}

	return rest_ensure_response(
		array(
			'media_id'   => $attachment_id,
			'source_url' => wp_get_attachment_url( $attachment_id ),
			'mime_type'  => $filetype['type'],
		)
	);
}