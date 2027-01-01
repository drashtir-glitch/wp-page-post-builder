<?php
/**
 * Extracts images from a Google Doc and adds them to the Media Library.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';


add_action( 'rest_api_init', function () {
	


	register_rest_route( 'custom/v1', '/direct-media-upload', array(
        'methods'             => 'POST',
        'callback'            => 'handle_direct_multipart_upload',
        'permission_callback' => function () { return current_user_can( 'upload_files' ); }
    ) );

	
	

} );

function handle_direct_multipart_upload( $request ) {
	
	$params = $request->get_params();

	if ( empty( $params['google_doc_url'] ) ) {
		return new WP_Error(
			'missing_url',
			'Missing google_doc_url.',
			array( 'status' => 400 )
		);
	}

	$google_doc_url = trim( $params['google_doc_url'] );

	// Extract Google Doc ID.
	if ( ! preg_match( '#/document/d/([a-zA-Z0-9_-]+)#', $google_doc_url, $matches ) ) {
		return new WP_Error(
			'invalid_url',
			'Invalid Google Docs URL.',
			array( 'status' => 400 )
		);
	}

	$doc_id = $matches[1];

	$download_url = sprintf(
		'https://docs.google.com/document/d/%s/export?format=docx',
		$doc_id
	);


	$response = wp_remote_get(
		$download_url,
		array(
			'timeout' => 60,
		)
	);

	if ( is_wp_error( $response ) ) {
		return $response;
	}

	if ( 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return new WP_Error(
			'download_failed',
			'Could not download Google Doc.',
			array(
				'status' => wp_remote_retrieve_response_code( $response ),
			)
		);
	}

	$content_type = wp_remote_retrieve_header( $response, 'content-type' );

	if ( false === strpos( $content_type, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document' ) ) {
		return new WP_Error(
			'invalid_response',
			'Google did not return a DOCX file.',
			array(
				'status' => 400,
				'content_type' => $content_type,
			)
		);
	}

	$file_path = wp_tempnam( 'google-doc.docx' );

	file_put_contents(
		$file_path,
		wp_remote_retrieve_body( $response )
	);

	$doc_base_name     = 'google-doc';
	$original_filename = 'google-doc.docx';
	$extracted_images  = array();

	// If the file is a doc/docx file, extract images from it and upload them to media library.
	//if ( in_array( $file_ext, array( 'doc', 'docx' ), true ) ) {
		if ( class_exists( 'ZipArchive' ) ) {
			$zip = new ZipArchive();
			if ( true === $zip->open( $file_path ) ) {
				for ( $i = 0; $i < $zip->numFiles; $i++ ) {
					$stat = $zip->statIndex( $i );
					if ( ! $stat || empty( $stat['name'] ) ) {
						continue;
					}

					$entry_name  = $stat['name'];
					$lower_entry = strtolower( $entry_name );

					// Look for media files inside word/media/ or media/
					if ( 0 === strpos( $lower_entry, 'word/media/' ) || 0 === strpos( $lower_entry, 'media/' ) || false !== strpos( $lower_entry, '/media/' ) ) {
						$ext = strtolower( pathinfo( $entry_name, PATHINFO_EXTENSION ) );
						if ( ! in_array( $ext, array( 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'svg', 'tif', 'tiff' ), true ) ) {
							continue;
						}

						$image_data = $zip->getFromIndex( $i );
						if ( empty( $image_data ) ) {
							continue;
						}

						$img_filename = sanitize_file_name( $doc_base_name . '-' . basename( $entry_name ) );
						$tmp_img      = tempnam( get_temp_dir(), 'wpmcp_doc_img_' );

						if ( $tmp_img ) {
							file_put_contents( $tmp_img, $image_data );
							$file_array = array(
								'name'     => $img_filename,
								'tmp_name' => $tmp_img,
							);

							// convert images to webp before uploading -------
							// List of allowed image mime types to convert
							$tmp_path = $file_array['tmp_name'];
							$allowed_mimes = array( 'image/jpeg', 'image/jpg', 'image/png' );
							$file_type     = mime_content_type( $tmp_path );

							// If it's a JPEG or PNG, convert it to WebP before uploading to WP
							if ( in_array( $file_type, $allowed_mimes, true ) ) {

								// 1. Load image from temporary uploaded file
								$image = imagecreatefromstring( file_get_contents( $tmp_path ) );

								if ( $image ) {
									// 2. Preserve alpha channel transparency for PNGs
									imagealphablending( $image, true );
									imagesavealpha( $image, true );

									// 3. Define new WebP temp path and filename
									$webp_tmp_path = $tmp_path . '.webp';
									$path_info     = pathinfo( $file_array['name'] );
									$webp_filename = $path_info['filename'] . '.webp';

									// 4. Convert and save as WebP (quality set to 82)
									$converted = imagewebp( $image, $webp_tmp_path, 82 );
									imagedestroy( $image );
									if ( $converted ) {
										// 5. Update PHP's $_FILES array to point to the new WebP file
										$file_array['tmp_name'] = $webp_tmp_path;
										$file_array['name']     = $webp_filename;
										$file_array['type']     = 'image/webp';
										$file_array['size']     = filesize( $webp_tmp_path );
									}
								}
							}
							// ------- webp converted --------

							$attachment_id = media_handle_sideload( $file_array, 0, sprintf( 'Image extracted from %s', $original_filename ) );

							if ( file_exists( $tmp_img ) ) {
								@unlink( $tmp_img );
							}

							if ( ! is_wp_error( $attachment_id ) ) {
								$extracted_images[] = array(
									'attachment_id' => $attachment_id,
									'url'           => wp_get_attachment_url( $attachment_id ),
									'filename'      => $img_filename,
								);
							} else {
								error_log( 'Image sideload failed: ' . $attachment_id->get_error_message() );
							}
						}
					}
				}
				$zip->close();

				// NOTE: removed the redundant second upload loop that re-called
				// $file_array entirely, re-processed the ORIGINAL docx's
				// $_FILES['file'] on every iteration, and crashed with a fatal
				// "Object of class WP_Error could not be converted to string"
				// once the same uploaded temp file couldn't be moved a second
				// time. media_handle_sideload() above already uploads each
				// image correctly — nothing further needs to happen here.
			}
		}
	//}

	return array(
		'success'          => true,
		'extracted_images' => $extracted_images,
	);
}
