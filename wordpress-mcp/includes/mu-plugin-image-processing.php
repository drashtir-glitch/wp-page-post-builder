<?php
/**
 * MU Plugin Name: mcp-media-upload-bridge
 * Description: REST endpoint to upload an image to the WordPress Media Library.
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
        'permission_callback' => '__return_true'
    ) );

	
	

} );

function handle_direct_multipart_upload( $request ) {
	
	// error_log( json_encode( $_FILES ) );

	// if ( empty( $_FILES['file'] ) ) {
	// 	return new WP_Error( 'no_file', 'No file was uploaded.', array( 'status' => 400 ) );
	// }

	$params = $request->get_body_params();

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

	error_log( 'Downloading: ' . $download_url );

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
	error_log( 'Content-Type: ' . $content_type );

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
				error_log( 'Opened docx file as zip archive.' );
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
							error_log($tmp_path);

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


//new code to minimize the token usage --------------------------------
add_action( 'rest_api_init', function () {
 
	register_rest_route( 'custom/v1', '/post-template-profile', array(
		'methods'             => 'GET',
		'callback'            => 'lyt_pft_profile',
		'permission_callback' => function () { return current_user_can( 'edit_posts' ); },
		'args'                => array(
			'post_type' => array( 'default' => 'post' ),
		),
	) );
 
	register_rest_route( 'custom/v1', '/create-post-from-template', array(
		'methods'             => 'POST',
		'callback'            => 'lyt_pft_create',
		'permission_callback' => function () { return current_user_can( 'edit_posts' ); },
	) );
} );
 
/* ------------------------------------------------------------------ helpers */
 
function lyt_pft_new_id( array &$used ) {
	do {
		$id = substr( dechex( random_int( 0x1000000, 0xfffffff ) ), 0, 7 );
	} while ( isset( $used[ $id ] ) );
	$used[ $id ] = true;
	return $id;
}
 
/** Recursively assign fresh element ids + fresh _ha_condition_list ids. */
function lyt_pft_reid( &$els, array &$used ) {
	if ( ! is_array( $els ) ) { return; }
	foreach ( $els as &$el ) {
		if ( isset( $el['id'] ) ) { $el['id'] = lyt_pft_new_id( $used ); }
		if ( isset( $el['settings']['_ha_condition_list'] ) && is_array( $el['settings']['_ha_condition_list'] ) ) {
			foreach ( $el['settings']['_ha_condition_list'] as &$c ) {
				if ( isset( $c['_id'] ) ) { $c['_id'] = lyt_pft_new_id( $used ); }
			}
			unset( $c );
		}
		if ( ! empty( $el['elements'] ) ) { lyt_pft_reid( $el['elements'], $used ); }
	}
	unset( $el );
}
 
/** Collect refs to every widget of the given type inside a subtree. */
function lyt_pft_find( &$els, $widget_type, &$hits ) {
	if ( ! is_array( $els ) ) { return; }
	foreach ( $els as &$el ) {
		if ( isset( $el['widgetType'] ) && $el['widgetType'] === $widget_type ) {
			$hits[] = &$el;
		}
		if ( ! empty( $el['elements'] ) ) { lyt_pft_find( $el['elements'], $widget_type, $hits ); }
	}
	unset( $el );
}
 
/** Any widget whose type matches one of $types (button vendors vary). */
function lyt_pft_find_any( &$els, array $types, &$hits ) {
	foreach ( $types as $t ) { lyt_pft_find( $els, $t, $hits ); }
}
 
function lyt_pft_button_types() {
	return array( 'tp-button', 'ha-button', 'button', 'tp-dual-button' );
}
 
/** Detect authoring mode of a post: elementor | gutenberg | classic. */
function lyt_pft_mode( $post_id ) {
	if ( get_post_meta( $post_id, '_elementor_edit_mode', true ) === 'builder' ) { return 'elementor'; }
	$c = (string) get_post_field( 'post_content', $post_id );
	return ( strpos( $c, '<!-- wp:' ) !== false ) ? 'gutenberg' : 'classic';
}
 
/** Wrap inner HTML as a Gutenberg block comment pair. */
function lyt_pft_block( $name, $inner, $attrs = array() ) {
	$a = $attrs ? ' ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES ) : '';
	return "<!-- wp:{$name}{$a} -->\n{$inner}\n<!-- /wp:{$name} -->\n\n";
}
 
/**
 * Build the CTA + FAQ appendix in the dialect the site actually uses.
 * $mode: gutenberg → block markup; anything else → plain HTML.
 * $lv:   array( 'section' => 'h3', 'sub' => 'h4' )
 */
function lyt_pft_appendix( $mode, array $cta, array $faqs, array $lv ) {
	$sec = isset( $lv['section'] ) ? $lv['section'] : 'h3';
	$sub = isset( $lv['sub'] ) ? $lv['sub'] : 'h4';
	$sn  = (int) ltrim( $sec, 'hH' ); if ( $sn < 1 || $sn > 6 ) { $sn = 3; }
	$bn  = (int) ltrim( $sub, 'hH' ); if ( $bn < 1 || $bn > 6 ) { $bn = 4; }
	$gb  = ( $mode === 'gutenberg' );
	$out = '';
 
	$head = function ( $text, $tag, $level ) use ( $gb ) {
		$h = "<{$tag}>" . esc_html( $text ) . "</{$tag}>";
		if ( ! $gb ) { return $h; }
		return lyt_pft_block( 'heading', $h, ( 2 === $level ? array() : array( 'level' => $level ) ) );
	};
 
	if ( ! empty( $cta['heading'] ) ) { $out .= $head( $cta['heading'], $sec, $sn ); }
 
	if ( ! empty( $cta['text_html'] ) ) {
		$t = $cta['text_html'];
		if ( $gb ) {
			// split multi-paragraph blurbs so each becomes its own block
			$parts = preg_split( '/(?<=<\/p>)\s*/', trim( $t ), -1, PREG_SPLIT_NO_EMPTY );
			foreach ( $parts as $pp ) { $out .= lyt_pft_block( 'paragraph', trim( $pp ) ); }
		} else {
			$out .= $t;
		}
	}
 
	// The button: previously only honoured in the Elementor branch.
	if ( ! empty( $cta['button_text'] ) && ! empty( $cta['button_url'] ) ) {
		$url = esc_url( $cta['button_url'] );
		$txt = esc_html( $cta['button_text'] );
		if ( $gb ) {
			$inner = '<div class="wp-block-buttons"><!-- wp:button -->'
			       . '<div class="wp-block-button"><a class="wp-block-button__link wp-element-button" href="'
			       . $url . '">' . $txt . '</a></div>'
			       . '<!-- /wp:button --></div>';
			$out .= lyt_pft_block( 'buttons', $inner );
		} else {
			$out .= '<p><a class="button" href="' . $url . '">' . $txt . '</a></p>';
		}
	}
 
	if ( $faqs ) {
		$out .= $head( 'FAQs', $sec, $sn );
		foreach ( $faqs as $f ) {
			$q = isset( $f['q'] ) ? $f['q'] : '';
			$a = isset( $f['a'] ) ? $f['a'] : '';
			$out .= $head( $q, $sub, $bn );
			if ( $gb ) { $out .= lyt_pft_block( 'paragraph', '<p>' . wp_kses_post( $a ) . '</p>' ); }
			else       { $out .= '<p>' . wp_kses_post( $a ) . '</p>'; }
		}
	}
	return $out;
}
 
function lyt_pft_get_data( $post_id ) {
	$raw = get_post_meta( $post_id, '_elementor_data', true );
	if ( is_string( $raw ) && $raw !== '' ) {
		$d = json_decode( $raw, true );
		if ( is_array( $d ) ) { return $d; }
	}
	return null;
}
 
/* ------------------------------------------------------------------ profile */
/**
 * Tiny structural fingerprint so the client can skip a full reference-post fetch.
 * Response is a few hundred tokens instead of tens of thousands.
 */
function lyt_pft_profile( WP_REST_Request $req ) {
	$type = $req->get_param( 'post_type' ) ?: 'post';
	$ref  = (int) $req->get_param( 'reference_post_id' );
 
	if ( ! $ref ) {
		$q = get_posts( array(
			'post_type'   => $type,
			'post_status' => 'publish',
			'numberposts' => 1,
			'orderby'     => 'date',
			'order'       => 'DESC',
			'fields'      => 'ids',
		) );
		if ( empty( $q ) ) {
			return new WP_Error( 'no_reference', 'No published post of that type to profile.', array( 'status' => 404 ) );
		}
		$ref = (int) $q[0];
	}
 
	$mode    = lyt_pft_mode( $ref );
	$content = get_post_field( 'post_content', $ref );
 
	$out = array(
		'reference_post_id' => $ref,
		'post_type'         => $type,
		'authoring_mode'    => $mode,
		'heading_levels'    => array(),
		'link_domain'       => null,
		'link_attrs'        => array(),
		'faq_title_prefix'  => '',
		'faq_answer_wrap'   => 'p',
		'components'        => array( 'cta' => false, 'faq' => false, 'table_classes' => null ),
		'categories'        => wp_get_post_categories( $ref ),
		'featured_media'    => (int) get_post_thumbnail_id( $ref ),
		'taxonomies'        => array_values( get_object_taxonomies( $type ) ),
		'acf_conclusion_field' => null,
		'meta_flags'        => array(),
	);
 
	foreach ( array( 'ast-featured-img', 'site-post-title', 'ast-disable-related-posts' ) as $k ) {
		$v = get_post_meta( $ref, $k, true );
		if ( $v !== '' ) { $out['meta_flags'][ $k ] = $v; }
	}
 
	// ACF conclusion field name, if any.
	if ( function_exists( 'get_field_objects' ) ) {
		$objs = get_field_objects( $ref );
		if ( is_array( $objs ) ) {
			foreach ( array_keys( $objs ) as $name ) {
				if ( stripos( $name, 'conclusion' ) !== false ) { $out['acf_conclusion_field'] = $name; break; }
			}
		}
	}
 
	$data = lyt_pft_get_data( $ref );
	$body_html = '';
	if ( $data ) {
		$eds = array(); lyt_pft_find( $data, 'text-editor', $eds );
		$best = '';
		foreach ( $eds as $e ) {
			$v = isset( $e['settings']['editor'] ) ? $e['settings']['editor'] : '';
			if ( strlen( $v ) > strlen( $best ) ) { $best = $v; }
		}
		$body_html = $best;
 
		$btns = array(); lyt_pft_find_any( $data, lyt_pft_button_types(), $btns );
		if ( $btns ) {
			$out['components']['cta'] = true;
			$out['components']['cta_button_widget'] = $btns[0]['widgetType'];
		}
		$accs = array(); lyt_pft_find( $data, 'accordion', $accs );
		if ( $accs ) {
			$out['components']['faq'] = true;
			$tabs = isset( $accs[0]['settings']['tabs'] ) ? $accs[0]['settings']['tabs'] : array();
			$out['components']['faq_items'] = count( $tabs );
			if ( $tabs ) {
				$t0 = $tabs[0];
				if ( isset( $t0['tab_title'] ) && preg_match( '/^([A-Za-z]{1,3}[:.]\s)/', $t0['tab_title'], $m ) ) {
					$out['faq_title_prefix'] = $m[1];
				}
				if ( isset( $t0['tab_content'] ) && strpos( $t0['tab_content'], 'font-weight: 400' ) !== false ) {
					$out['faq_answer_wrap'] = 'p-span400';
				}
			}
		}
	} else {
		$body_html = (string) $content;
	}
 
	if ( preg_match_all( '/<(h[1-6])[^>]*>/i', $body_html, $m ) ) {
		$lv = array_values( array_unique( array_map( 'strtolower', $m[1] ) ) );
		sort( $lv );
		$out['heading_levels'] = $lv;
		// first = section level, second = sub-section level (many sites use h3/h4, not h2/h3)
		$out['heading_roles'] = array(
			'section' => isset( $lv[0] ) ? $lv[0] : 'h3',
			'sub'     => isset( $lv[1] ) ? $lv[1] : ( isset( $lv[0] ) ? $lv[0] : 'h4' ),
		);
	}
	if ( preg_match( '/<a\s[^>]*href="(https?:\/\/[^\/"]+)/i', $body_html, $m ) ) {
		$out['link_domain'] = $m[1];
	}
	if ( preg_match( '/<a\s[^>]*(target="_blank")/i', $body_html ) ) { $out['link_attrs'][] = 'target="_blank"'; }
	if ( preg_match( '/<a\s[^>]*(rel="[^"]*noopener)/i', $body_html ) ) { $out['link_attrs'][] = 'rel="noopener"'; }
	if ( preg_match( '/<table[^>]*class="([^"]+)"/i', $body_html, $m ) ) {
		$out['components']['table_classes'] = $m[1];
		if ( preg_match( '/<div[^>]*class="([^"]*wrapper[^"]*)"[^>]*>\s*<table/i', $body_html, $w ) ) {
			$out['components']['table_wrapper_class'] = $w[1];
		}
	}
 
	return rest_ensure_response( $out );
}
 
 
/* ------------------------- Gutenberg helpers ------------------------- */

function lyt_pft_html_to_blocks( $html ) {
	$html = trim( (string) $html );
	if ( '' === $html || false !== strpos( $html, '<!-- wp:' ) ) return $html;

	$dom = new DOMDocument();
	$old = libxml_use_internal_errors( true );
	$ok  = $dom->loadHTML( '<?xml encoding="UTF-8"><div id="lyt-pft-root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD );
	libxml_clear_errors();
	libxml_use_internal_errors( $old );
	if ( ! $ok ) return $html;

	$root = $dom->getElementById( 'lyt-pft-root' );
	if ( ! $root ) return $html;

	$out = '';
	foreach ( $root->childNodes as $node ) $out .= lyt_pft_node_block( $node );
	return trim( $out );
}

function lyt_pft_inner_html( DOMNode $node ) {
	$out = '';
	foreach ( $node->childNodes as $child ) $out .= $node->ownerDocument->saveHTML( $child );
	return $out;
}

function lyt_pft_node_block( DOMNode $node ) {
	if ( XML_TEXT_NODE === $node->nodeType ) {
		$text = trim( $node->textContent );
		return '' === $text ? '' : '<!-- wp:paragraph --><p>' . esc_html( $text ) . '</p><!-- /wp:paragraph -->';
	}
	if ( XML_ELEMENT_NODE !== $node->nodeType ) return '';

	$tag = strtolower( $node->nodeName );
	$inner = lyt_pft_inner_html( $node );

	if ( 'p' === $tag ) return '<!-- wp:paragraph --><p>' . $inner . '</p><!-- /wp:paragraph -->';

	if ( preg_match( '/^h([1-6])$/', $tag, $m ) ) {
		$level = (int) $m[1];
		$id = $node->hasAttribute( 'id' ) ? sanitize_title( $node->getAttribute( 'id' ) ) : '';
		$attrs = array( 'level' => $level );
		if ( $id ) $attrs['anchor'] = $id;
		return '<!-- wp:heading ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . ' --><h' . $level . ( $id ? ' id="' . esc_attr( $id ) . '"' : '' ) . '>' . $inner . '</h' . $level . '><!-- /wp:heading -->';
	}

	if ( 'ul' === $tag || 'ol' === $tag ) {
		$items = '';
		foreach ( $node->childNodes as $child ) {
			if ( XML_ELEMENT_NODE === $child->nodeType && 'li' === strtolower( $child->nodeName ) ) {
				$items .= '<!-- wp:list-item --><li>' . lyt_pft_inner_html( $child ) . '</li><!-- /wp:list-item -->';
			}
		}
		$attrs = 'ol' === $tag ? ' {"ordered":true}' : '';
		return '<!-- wp:list' . $attrs . ' --><' . $tag . ' class="wp-block-list">' . $items . '</' . $tag . '><!-- /wp:list -->';
	}

	if ( 'table' === $tag ) return lyt_pft_table_block( $node );

	if ( 'img' === $tag ) {
		$id = 0;
		foreach ( array( 'data-attachment-id', 'data-id', 'attachment-id' ) as $a ) {
			if ( $node->hasAttribute( $a ) ) { $id = (int) $node->getAttribute( $a ); break; }
		}
		$src = $node->hasAttribute( 'src' ) ? $node->getAttribute( 'src' ) : '';
		$alt = $node->hasAttribute( 'alt' ) ? $node->getAttribute( 'alt' ) : '';
		if ( $id && ( $url = wp_get_attachment_image_url( $id, 'full' ) ) ) $src = $url;
		if ( ! $src ) return '';
		$attrs = $id ? array( 'id' => $id, 'sizeSlug' => 'full' ) : array();
		return '<!-- wp:image ' . wp_json_encode( $attrs, JSON_UNESCAPED_SLASHES ) . ' --><figure class="wp-block-image"><img src="' . esc_url( $src ) . '" alt="' . esc_attr( $alt ) . '"' . ( $id ? ' class="wp-image-' . $id . '"' : '' ) . '/></figure><!-- /wp:image -->';
	}

	if ( 'blockquote' === $tag ) return '<!-- wp:quote --><blockquote class="wp-block-quote"><p>' . $inner . '</p></blockquote><!-- /wp:quote -->';
	if ( 'pre' === $tag ) return '<!-- wp:code --><pre class="wp-block-code"><code>' . esc_html( $node->textContent ) . '</code></pre><!-- /wp:code -->';
	if ( 'hr' === $tag ) return '<!-- wp:separator --><hr class="wp-block-separator has-alpha-channel-opacity" /><!-- /wp:separator -->';

	if ( in_array( $tag, array( 'div', 'section', 'article', 'figure' ), true ) ) {
		$out = '';
		foreach ( $node->childNodes as $child ) $out .= lyt_pft_node_block( $child );
		return $out;
	}

	return trim( wp_strip_all_tags( $inner ) ) === '' ? '' : '<!-- wp:paragraph --><p>' . $inner . '</p><!-- /wp:paragraph -->';
}

function lyt_pft_table_block( DOMElement $table ) {
	$rows = array();
	foreach ( $table->getElementsByTagName( 'tr' ) as $tr ) {
		$row = array();
		foreach ( $tr->childNodes as $cell ) {
			if ( XML_ELEMENT_NODE !== $cell->nodeType || ! in_array( strtolower( $cell->nodeName ), array( 'td', 'th' ), true ) ) continue;
			$row[] = array(
				'tag' => strtolower( $cell->nodeName ),
				'html' => lyt_pft_inner_html( $cell ),
				'colspan' => $cell->hasAttribute( 'colspan' ) ? (int) $cell->getAttribute( 'colspan' ) : 0,
				'rowspan' => $cell->hasAttribute( 'rowspan' ) ? (int) $cell->getAttribute( 'rowspan' ) : 0,
			);
		}
		if ( $row ) $rows[] = $row;
	}
	if ( ! $rows ) return '<!-- wp:table --><figure class="wp-block-table"><table></table></figure><!-- /wp:table -->';

	$head = ! empty( array_filter( $rows[0], function( $c ) { return 'th' === $c['tag']; } ) );
	$thead = $tbody = '';
	$make_row = function( $row ) {
		$out = '<tr>';
		foreach ( $row as $c ) {
			$tag = 'th' === $c['tag'] ? 'th' : 'td';
			$attrs = '';
			if ( $c['colspan'] ) $attrs .= ' colspan="' . (int) $c['colspan'] . '"';
			if ( $c['rowspan'] ) $attrs .= ' rowspan="' . (int) $c['rowspan'] . '"';
			$out .= '<' . $tag . $attrs . '>' . $c['html'] . '</' . $tag . '>';
		}
		return $out . '</tr>';
	};

	if ( $head ) { $thead = '<thead>' . $make_row( $rows[0] ) . '</thead>'; $rows = array_slice( $rows, 1 ); }
	foreach ( $rows as $row ) $tbody .= $make_row( $row );
	$tbody = $tbody ? '<tbody>' . $tbody . '</tbody>' : '';
	return '<!-- wp:table --><figure class="wp-block-table"><table class="has-fixed-layout">' . $thead . $tbody . '</table></figure><!-- /wp:table -->';
}

function lyt_pft_clone_gutenberg_structure( $ref_id, $body ) {
	$ref = (string) get_post_field( 'post_content', $ref_id );
	if ( ! $ref ) return $body;

	$open = strpos( $ref, '<!-- wp:acf/sefblogdetail' );
	if ( false !== $open ) {
		$open_end = strpos( $ref, '-->', $open );
		$close = false !== $open_end ? strpos( $ref, '<!-- /wp:acf/sefblogdetail -->', $open_end + 3 ) : false;
		if ( false !== $close ) {
			$prefix = substr( $ref, 0, $open_end + 3 );
			$suffix = substr( $ref, $close + strlen( '<!-- /wp:acf/sefblogdetail -->' ) );
			return trim( $prefix . "\n" . $body . "\n<!-- /wp:acf/sefblogdetail -->" . $suffix );
		}
	}

	// Generic Gutenberg fallback: preserve non-content reference blocks.
	$blocks = parse_blocks( $ref );
	if ( ! $blocks ) return $body;
	$content_names = array( 'core/paragraph', 'core/heading', 'core/list', 'core/table', 'core/image', 'core/quote', 'core/code', 'core/separator' );
	$first = $last = null;
	foreach ( $blocks as $i => $block ) {
		if ( in_array( $block['blockName'], $content_names, true ) ) {
			if ( null === $first ) $first = $i;
			$last = $i;
		}
	}
	if ( null === $first ) return $body;
	$prefix = $suffix = '';
	foreach ( array_slice( $blocks, 0, $first ) as $b ) $prefix .= serialize_block( $b );
	foreach ( array_slice( $blocks, $last + 1 ) as $b ) $suffix .= serialize_block( $b );
	return trim( $prefix . "\n" . $body . "\n" . $suffix );
}

/* ------------------------- Taxonomies ------------------------- */

function lyt_pft_rest_taxonomies( $post_type ) {
	$out = array();
	foreach ( get_object_taxonomies( $post_type, 'objects' ) as $name => $tax ) {
		if ( ! empty( $tax->show_in_rest ) ) $out[] = $name;
	}
	return $out;
}

function lyt_pft_set_taxonomies( $post_id, $post_type, $ref_id, $taxonomies, &$warnings ) {
	$registered = lyt_pft_rest_taxonomies( $post_type );
	$explicit = is_array( $taxonomies );

	if ( ! $explicit && $ref_id ) {
		$taxonomies = array();
		foreach ( $registered as $tax ) {
			$ids = wp_get_object_terms( $ref_id, $tax, array( 'fields' => 'ids' ) );
			if ( ! is_wp_error( $ids ) && $ids ) $taxonomies[ $tax ] = $ids;
		}
	}

	foreach ( (array) $taxonomies as $tax => $terms ) {
		if ( ! in_array( $tax, $registered, true ) ) {
			$warnings[] = "Taxonomy '$tax' is not registered for '$post_type'; skipped.";
			continue;
		}
		$result = wp_set_post_terms( $post_id, (array) $terms, $tax );
		if ( is_wp_error( $result ) ) $warnings[] = "Taxonomy '$tax' failed: " . $result->get_error_message();
	}
}

function lyt_pft_get_taxonomies( $post_id, $post_type ) {
	$out = array();
	foreach ( lyt_pft_rest_taxonomies( $post_type ) as $tax ) {
		$ids = wp_get_object_terms( $post_id, $tax, array( 'fields' => 'ids' ) );
		$out[ $tax ] = is_wp_error( $ids ) ? array() : array_map( 'intval', $ids );
	}
	return $out;
}

/* ------------------------- Endpoint ------------------------- */

function lyt_pft_create( WP_REST_Request $req ) {
	$b = $req->get_json_params();
	if ( ! is_array( $b ) ) $b = $req->get_params();

	$type = ! empty( $b['post_type'] ) ? sanitize_key( $b['post_type'] ) : 'post';
	if ( ! post_type_exists( $type ) ) return new WP_Error( 'bad_post_type', "Post type '$type' is not registered.", array( 'status' => 400 ) );

	$title = isset( $b['title'] ) ? wp_strip_all_tags( $b['title'] ) : '';
	if ( '' === $title ) return new WP_Error( 'no_title', 'title is required.', array( 'status' => 400 ) );

	$body   = isset( $b['body_html'] ) ? (string) $b['body_html'] : '';
	$faqs   = ! empty( $b['faqs'] ) && is_array( $b['faqs'] ) ? $b['faqs'] : array();
	$cta    = ! empty( $b['cta'] ) && is_array( $b['cta'] ) ? $b['cta'] : array();
	$status = ! empty( $b['status'] ) ? sanitize_key( $b['status'] ) : 'draft';
	if ( 'publish' === $status && empty( $b['allow_publish'] ) ) $status = 'draft';
	$slug = ! empty( $b['slug'] ) ? sanitize_title( $b['slug'] ) : sanitize_title( $title );

	$ref = ! empty( $b['reference_post_id'] ) ? (int) $b['reference_post_id'] : 0;
	if ( $ref && get_post_type( $ref ) !== $type ) return new WP_Error( 'reference_post_type_mismatch', 'Reference post does not belong to the requested post type.', array( 'status' => 400 ) );
	if ( ! $ref ) {
		$q = get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 1, 'orderby' => 'date', 'order' => 'DESC', 'fields' => 'ids' ) );
		$ref = $q ? (int) $q[0] : 0;
	}

	$warnings = array();
	$ref_mode = $ref ? lyt_pft_mode( $ref ) : 'classic';
	$data = ( 'elementor' === $ref_mode && $ref ) ? lyt_pft_get_data( $ref ) : null;
	$mode = ( 'elementor' === $ref_mode && $data ) ? 'elementor' : $ref_mode;
	if ( 'elementor' === $ref_mode && ! $data ) { $mode = 'classic'; $warnings[] = "Reference $ref has no Elementor data; used classic HTML."; }

	$levels = array( 'section' => 'h3', 'sub' => 'h4' );
	if ( ! empty( $b['heading_roles'] ) && is_array( $b['heading_roles'] ) ) $levels = array_merge( $levels, array_map( 'sanitize_key', $b['heading_roles'] ) );
	if ( ! empty( $b['cta_heading_level'] ) ) $levels['section'] = sanitize_key( $b['cta_heading_level'] );

	$appendix = lyt_pft_appendix( $mode, $cta, $faqs, $levels );
	$block_version = 0;

	if ( 'gutenberg' === $mode ) {
		$content = lyt_pft_html_to_blocks( $body );
		if ( $appendix ) $content .= "\n" . lyt_pft_html_to_blocks( $appendix );
		$content = $ref ? lyt_pft_clone_gutenberg_structure( $ref, $content ) : $content;
		$block_version = strpos( $content, '<!-- wp:' ) !== false ? 1 : 0;
		if ( ! $block_version ) $warnings[] = 'Gutenberg mode selected but no block markup was generated.';
	} else {
		$content = $body . ( $appendix ? "\n" . $appendix : '' );
	}

	$post = array(
		'post_type' => $type,
		'post_title' => $title,
		'post_name' => $slug,
		'post_status' => $status,
		'post_content' => $content,
	);
	if ( isset( $b['excerpt'] ) ) $post['post_excerpt'] = (string) $b['excerpt'];

	$id = wp_insert_post( $post, true );
	if ( is_wp_error( $id ) ) return $id;

	// Explicit taxonomies win. Legacy category/tag fields are also accepted.
	$tax = isset( $b['taxonomies'] ) && is_array( $b['taxonomies'] ) ? $b['taxonomies'] : null;
	if ( null === $tax ) {
		$tax = array();
		if ( isset( $b['categories'] ) ) $tax['category'] = array_map( 'intval', (array) $b['categories'] );
		if ( isset( $b['tags'] ) ) $tax['post_tag'] = (array) $b['tags'];
		if ( ! $tax ) $tax = null;
	}
	lyt_pft_set_taxonomies( $id, $type, $ref, $tax, $warnings );

	$media = ! empty( $b['featured_media'] ) ? (int) $b['featured_media'] : ( $ref ? (int) get_post_thumbnail_id( $ref ) : 0 );
	if ( $media ) set_post_thumbnail( $id, $media );

	// Preserve small theme flags; don't copy arbitrary reference metadata.
	if ( $ref ) {
		foreach ( array( 'ast-featured-img', 'site-post-title', 'ast-disable-related-posts' ) as $key ) {
			$value = get_post_meta( $ref, $key, true );
			if ( '' !== $value ) update_post_meta( $id, $key, $value );
		}
	}
	if ( ! empty( $b['meta'] ) && is_array( $b['meta'] ) ) {
		foreach ( $b['meta'] as $key => $value ) {
			if ( 0 === strpos( $key, '_elementor' ) ) continue;
			update_post_meta( $id, sanitize_key( $key ), $value );
		}
	}

	$components = array( 'body' => 'classic HTML', 'cta' => $cta ? 'inline HTML button' : 'none', 'faq' => $faqs ? 'body content' : 'none' );

	if ( 'elementor' === $mode ) {
		$used = array();
		lyt_pft_reid( $data, $used );

		// Replace the largest text-editor with article content.
		$editors = array(); lyt_pft_find( $data, 'text-editor', $editors );
		$body_i = -1; $body_len = -1;
		foreach ( $editors as $i => $widget ) {
			$len = isset( $widget['settings']['editor'] ) ? strlen( $widget['settings']['editor'] ) : 0;
			if ( $len > $body_len ) { $body_len = $len; $body_i = $i; }
		}
		if ( $body_i >= 0 ) $editors[ $body_i ]['settings']['editor'] = $body;

		// CTA button + heading + secondary text.
		$buttons = array(); lyt_pft_find_any( $data, lyt_pft_button_types(), $buttons );
		if ( $buttons && $cta ) {
			if ( ! empty( $cta['button_text'] ) ) $buttons[0]['settings']['button_text'] = $cta['button_text'];
			if ( ! empty( $cta['button_url'] ) ) {
				$link = isset( $buttons[0]['settings']['button_link'] ) && is_array( $buttons[0]['settings']['button_link'] ) ? $buttons[0]['settings']['button_link'] : array();
				$link['url'] = esc_url_raw( $cta['button_url'] );
				$buttons[0]['settings']['button_link'] = $link;
			}
			$heads = array(); lyt_pft_find( $data, 'heading', $heads );
			foreach ( $heads as $i => $heading ) {
				if ( ! empty( $cta['heading'] ) && stripos( $heading['settings']['title'] ?? '', 'faq' ) === false ) { $heads[ $i ]['settings']['title'] = $cta['heading']; break; }
			}
			if ( ! empty( $cta['text_html'] ) && count( $editors ) > 1 ) {
				$shortest = -1; $len = PHP_INT_MAX;
				foreach ( $editors as $i => $widget ) if ( $i !== $body_i ) {
					$l = isset( $widget['settings']['editor'] ) ? strlen( $widget['settings']['editor'] ) : 0;
					if ( $l < $len ) { $len = $l; $shortest = $i; }
				}
				if ( $shortest >= 0 ) $editors[ $shortest ]['settings']['editor'] = $cta['text_html'];
			}
			$components['cta'] = 'Elementor button';
		} elseif ( $cta ) $warnings[] = "Reference $ref has no Elementor button widget.";

		// FAQ accordion.
		$accordions = array(); lyt_pft_find( $data, 'accordion', $accordions );
		if ( $accordions && $faqs ) {
			$old = $accordions[0]['settings']['tabs'] ?? array();
			$prefix = ( ! empty( $old[0]['tab_title'] ) && preg_match( '/^([A-Za-z]{1,3}[:.]\s)/', $old[0]['tab_title'], $m ) ) ? $m[1] : '';
			$tabs = array();
			foreach ( $faqs as $faq ) $tabs[] = array( 'tab_title' => $prefix . ( $faq['q'] ?? '' ), 'tab_content' => '<p>' . ( $faq['a'] ?? '' ) . '</p>', '_id' => lyt_pft_new_id( $used ) );
			$accordions[0]['settings']['tabs'] = $tabs;
			$components['faq'] = 'Elementor accordion, ' . count( $tabs ) . ' items';
		} elseif ( $faqs ) $warnings[] = "Reference $ref has no Elementor accordion widget.";

		$json = wp_json_encode( $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		if ( false === $json ) {
			$warnings[] = 'Elementor data could not be serialized; post remains classic HTML.';
			$mode = 'classic';
		} else {
			update_post_meta( $id, '_elementor_edit_mode', 'builder' );
			update_post_meta( $id, '_elementor_template_type', 'wp-post' );
			update_post_meta( $id, '_elementor_data', wp_slash( $json ) );
			update_post_meta( $id, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0' );
			$components['body'] = 'Elementor text-editor';
			if ( class_exists( '\Elementor\Plugin' ) ) {
				try { \Elementor\Plugin::$instance->files_manager->clear_cache(); } catch ( Throwable $e ) {}
			}
		}
	} elseif ( 'gutenberg' === $mode ) {
		$components = array( 'body' => 'Gutenberg blocks', 'cta' => $cta ? 'Gutenberg body/blocks' : 'none', 'faq' => $faqs ? 'Gutenberg body/blocks, ' . count( $faqs ) . ' items' : 'none' );
	}

	// Optional ACF conclusion. The MCP skill should only send this after probing the field.
	if ( ! empty( $b['conclusion_html'] ) && ! empty( $b['acf_conclusion_field'] ) && function_exists( 'update_field' ) ) {
		$field = sanitize_key( $b['acf_conclusion_field'] );
		update_field( $field, $b['conclusion_html'], $id );
		if ( function_exists( 'get_field' ) && empty( get_field( $field, $id ) ) ) $warnings[] = "ACF conclusion field '$field' did not read back.";
	}

	return rest_ensure_response( array(
		'id' => (int) $id,
		'slug' => get_post_field( 'post_name', $id ),
		'status' => get_post_status( $id ),
		'authoring_mode' => $mode,
		'block_version' => 'gutenberg' === $mode ? $block_version : 0,
		'reference_used' => $ref ?: null,
		'components' => $components,
		'taxonomies' => lyt_pft_get_taxonomies( $id, $type ),
		'featured_media' => (int) get_post_thumbnail_id( $id ),
		'edit_url' => admin_url( 'post.php?post=' . $id . '&action=edit' ),
		'elementor_url' => admin_url( 'post.php?post=' . $id . '&action=elementor' ),
		'preview_url' => get_preview_post_link( $id ),
		'warnings' => $warnings,
	) );
}
