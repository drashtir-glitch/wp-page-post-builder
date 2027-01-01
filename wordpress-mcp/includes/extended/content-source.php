<?php
/**
 * Reads a source document (Google Doc, .docx, web page or HTML) into numbered blocks,
 * so a client can place content by number instead of sending the text back and forth.
 *
 * POST /wpmcp/v1/content/source       { url | html, images }
 * POST /wpmcp/v1/content/upload-link  One-time link for sending a local file.
 * POST /wpmcp/v1/content/upload/{token}  multipart "file"
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WPMCP_CB_IMAGE_EXT = array( 'png', 'jpg', 'jpeg', 'gif', 'webp' );

add_action( 'rest_api_init', function () {
	$can_edit = function () { return current_user_can( 'edit_posts' ); };

	register_rest_route( 'wpmcp/v1', '/content/source', array(
		'methods'             => 'POST',
		'callback'            => 'wpmcp_cb_source',
		'permission_callback' => $can_edit,
		'args'                => array(
			'url'    => array( 'type' => 'string', 'description' => 'Google Doc, Google Drive .docx, .docx or web page URL.' ),
			'html'   => array( 'type' => 'string', 'description' => 'Content as HTML, when there is no readable URL.' ),
			'images' => array( 'type' => 'boolean', 'default' => true, 'description' => 'Add the images to the Media Library.' ),
		),
	) );
	register_rest_route( 'wpmcp/v1', '/content/upload-link', array(
		'methods'             => 'POST',
		'callback'            => 'wpmcp_cb_upload_link',
		'permission_callback' => function () { return current_user_can( 'edit_posts' ) && current_user_can( 'upload_files' ); },
	) );
	register_rest_route( 'wpmcp/v1', '/content/upload/(?P<token>[A-Za-z0-9]{40})', array(
		'methods'             => 'POST',
		'callback'            => 'wpmcp_cb_upload',
		'permission_callback' => 'wpmcp_cb_upload_permission',
		'show_in_index'       => false,
	) );
} );

/* ------------------------------------------------------------ one-time upload */

function wpmcp_cb_upload_link() {
	$token = wp_generate_password( 40, false );
	set_transient( 'wpmcp_up_' . hash( 'sha256', $token ), get_current_user_id(), 15 * MINUTE_IN_SECONDS );
	return array(
		'upload_url' => rest_url( 'wpmcp/v1/content/upload/' . $token ),
		'expires_in' => 15 * MINUTE_IN_SECONDS,
		'usage'      => 'curl -F "file=@/path/to/file.docx" "{upload_url}". Works once. Accepts docx, html, png, jpg, gif, webp.',
	);
}

function wpmcp_cb_upload_permission( WP_REST_Request $request ) {
	$key  = 'wpmcp_up_' . hash( 'sha256', $request['token'] );
	$user = (int) get_transient( $key );
	if ( ! $user ) {
		return new WP_Error( 'bad_upload_link', 'This upload link is invalid, used or expired. Request a new one.', array( 'status' => 403 ) );
	}
	delete_transient( $key );
	wp_set_current_user( $user );
	return current_user_can( 'edit_posts' ) && current_user_can( 'upload_files' );
}

function wpmcp_cb_upload( WP_REST_Request $request ) {
	$file = $request->get_file_params()['file'] ?? null;
	if ( ! $file || ! empty( $file['error'] ) || ! is_uploaded_file( $file['tmp_name'] ) ) {
		return new WP_Error( 'no_file', 'Send the file as multipart field "file". It may also be over the server upload limit.', array( 'status' => 400 ) );
	}
	$ext = strtolower( pathinfo( $file['name'], PATHINFO_EXTENSION ) );
	if ( 'docx' === $ext ) {
		return wpmcp_cb_from_docx( $file['tmp_name'], true );
	}
	if ( in_array( $ext, array( 'html', 'htm' ), true ) ) {
		return wpmcp_cb_from_html( file_get_contents( $file['tmp_name'] ), '', true );
	}
	if ( in_array( $ext, WPMCP_CB_IMAGE_EXT, true ) ) {
		return wpmcp_cb_import_image( file_get_contents( $file['tmp_name'] ), $file['name'], '' );
	}
	return new WP_Error( 'bad_type', 'Only docx, html, png, jpg, gif and webp files are accepted.', array( 'status' => 400 ) );
}

/* --------------------------------------------------------------------- source */

function wpmcp_cb_source( WP_REST_Request $request ) {
	$images = (bool) $request['images'] && current_user_can( 'upload_files' );
	if ( ! empty( $request['html'] ) ) {
		return wpmcp_cb_from_html( (string) $request['html'], '', $images );
	}
	$url = trim( (string) $request['url'] );
	if ( ! preg_match( '#^https?://#i', $url ) ) {
		return new WP_Error( 'no_source', 'Send url or html.', array( 'status' => 400 ) );
	}

	$fetch = $url;
	if ( preg_match( '#docs\.google\.com/document/(?:u/\d+/)?d/(?!e/)([\w-]+)#', $url, $m ) ) {
		$fetch = "https://docs.google.com/document/d/{$m[1]}/export?format=docx";
	} elseif ( preg_match( '#drive\.google\.com/(?:file/d/|open\?id=|uc\?.*?id=)([\w-]+)#', $url, $m ) ) {
		$fetch = "https://drive.google.com/uc?export=download&id={$m[1]}";
	}

	// wp_safe_remote_get refuses private network addresses.
	$response = wp_safe_remote_get( $fetch, array( 'timeout' => 60, 'limit_response_size' => 60 * MB_IN_BYTES ) );
	if ( is_wp_error( $response ) ) {
		return new WP_Error( 'source_unreachable', $response->get_error_message(), array( 'status' => 502 ) );
	}
	$code = wp_remote_retrieve_response_code( $response );
	$body = wp_remote_retrieve_body( $response );
	$type = (string) wp_remote_retrieve_header( $response, 'content-type' );

	if ( 0 === strpos( $body, "PK\x03\x04" ) ) {
		$tmp = wp_tempnam( 'source.docx' );
		file_put_contents( $tmp, $body );
		$out = wpmcp_cb_from_docx( $tmp, $images );
		@unlink( $tmp );
		return $out;
	}
	if ( 200 !== $code || $fetch !== $url || false !== strpos( $body, 'accounts.google.com/v3/signin' ) ) {
		return new WP_Error(
			'source_private',
			"The document could not be read without signing in (HTTP $code). Download it with a connector that has access, then send it through /wpmcp/v1/content/upload-link, or ask for link sharing.",
			array( 'status' => 403 )
		);
	}
	if ( false === stripos( $type, 'html' ) ) {
		return new WP_Error( 'bad_type', "Cannot read content of type '$type'. Convert it to HTML and send it as html.", array( 'status' => 415 ) );
	}
	return wpmcp_cb_from_html( $body, $url, $images );
}

/** Get a stored source. Only the user who created it can use it. */
function wpmcp_cb_get_source( $id ) {
	$source = get_transient( 'wpmcp_src_' . preg_replace( '/[^A-Za-z0-9]/', '', (string) $id ) );
	return ( is_array( $source ) && get_current_user_id() === $source['user'] ) ? $source : null;
}

/** Store parsed blocks and return the summary for the client. */
function wpmcp_cb_store_source( array $blocks, array $images, array $warnings ) {
	if ( ! $blocks ) {
		return new WP_Error( 'empty_source', 'No content was found in the source.', array( 'status' => 422 ) );
	}
	$fields = array();
	$labels = 'title|h1|url(?: path)?|slug|permalink|meta title|seo title|meta description|seo description|excerpt|summary|authors?(?:\(s\))?|tags?(?:\(s\))?|categor(?:y|ies)|focus key(?:word|phrase)|post type|page type|image alt(?: text)?';
	$out    = array();
	$n      = 0;
	foreach ( $blocks as $block ) {
		$n++;
		$html = trim( wp_kses_post( $block['html'] ) );
		$text = wpmcp_cb_text( $html );
		if ( '' === $text && false === strpos( $html, '<img' ) ) {
			$n--;
			continue;
		}
		$item = array( 'n' => $n, 'type' => $block['type'], 'html' => $html, 'text' => $text );
		// "Meta Title: ..." lines near the top describe the page and are not page content.
		if ( $n <= 40 ) {
			$found = array();
			if ( 'table' === $block['type'] ) {
				preg_match_all( '#<tr[^>]*>\s*<t[dh][^>]*>(.*?)</t[dh]>\s*<t[dh][^>]*>(.*?)</t[dh]>\s*</tr>#s', $html, $rows, PREG_SET_ORDER );
				foreach ( $rows as $row ) {
					if ( preg_match( "/^($labels)\s*:?$/i", wpmcp_cb_text( $row[1] ), $m ) ) {
						$found[ strtolower( $m[1] ) ] = wpmcp_cb_text( $row[2] );
					}
				}
				$found = count( $found ) === substr_count( $html, '<tr' ) ? $found : array();
			} elseif ( 'p' === $block['type'] || 'h' === $block['type'][0] ) {
				$lines = array_filter( array_map( 'wpmcp_cb_text', preg_split( '#<br\s*/?>#', $html ) ) );
				foreach ( $lines as $line ) {
					if ( preg_match( "/^($labels)\s*:\s*(.+)$/iu", $line, $m ) ) {
						$found[ strtolower( $m[1] ) ] = trim( $m[2] );
					}
				}
				$found = count( $found ) === count( $lines ) ? $found : array();
			}
			if ( $found ) {
				$fields       += $found;
				$item['field'] = true;
			}
		}
		$out[] = $item;
	}

	$id = wp_generate_password( 16, false );
	set_transient( 'wpmcp_src_' . $id, array( 'user' => get_current_user_id(), 'blocks' => $out, 'fields' => $fields ), WEEK_IN_SECONDS );
	return array(
		'source_id' => $id,
		'fields'    => $fields,
		'words'     => str_word_count( implode( ' ', array_column( $out, 'text' ) ) ),
		'blocks'    => array_map( function ( $b ) {
			$row = array( 'n' => $b['n'], 'type' => $b['type'], 'text' => $b['text'] );
			if ( preg_match_all( '#<a [^>]*href="([^"]+)"[^>]*>(.*?)</a>#s', $b['html'], $m, PREG_SET_ORDER ) ) {
				foreach ( $m as $a ) {
					$row['links'][] = wpmcp_cb_text( $a[2] ) . ' -> ' . html_entity_decode( $a[1] );
				}
			}
			if ( preg_match_all( '#data-id="(\d+)"#', $b['html'], $m ) ) {
				$row['images'] = array_map( 'intval', $m[1] );
			}
			if ( ! empty( $b['field'] ) ) {
				$row['field'] = true;
			}
			return $row;
		}, $out ),
		'images'    => $images,
		'warnings'  => $warnings,
	);
}

/** Plain text of an HTML fragment. */
function wpmcp_cb_text( $html ) {
	$html = preg_replace( '#<(?:br|ul|ol|/p|/li|/h[1-6]|/t[dhr]|/div)[^>]*>#i', ' ', (string) $html );
	return trim( preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) ) );
}

/** Add an image to the Media Library, reusing an earlier import of the same file. */
function wpmcp_cb_import_image( $bytes, $name, $alt ) {
	$hash = md5( $bytes );
	$old  = get_posts( array( 'post_type' => 'attachment', 'post_status' => 'inherit', 'numberposts' => 1, 'fields' => 'ids', 'meta_key' => '_wpmcp_hash', 'meta_value' => $hash ) );
	$id   = $old ? (int) $old[0] : 0;
	if ( ! $id ) {
		$tmp = wp_tempnam( $name );
		file_put_contents( $tmp, $bytes );
		$mime = wp_get_image_mime( $tmp );
		$exts = array( 'image/png' => 'png', 'image/jpeg' => 'jpg', 'image/gif' => 'gif', 'image/webp' => 'webp' );
		if ( ! isset( $exts[ $mime ] ) ) {
			@unlink( $tmp );
			return new WP_Error( 'bad_image', "'$name' is not a supported image.", array( 'status' => 400 ) );
		}
		$ext = $exts[ $mime ];
		if ( in_array( $ext, array( 'png', 'jpg' ), true ) && wp_image_editor_supports( array( 'mime_type' => 'image/webp' ) ) ) {
			$editor = wp_get_image_editor( $tmp );
			if ( ! is_wp_error( $editor ) ) {
				$editor->maybe_exif_rotate();
				$editor->set_quality( 82 );
				$saved = $editor->save( $tmp, 'image/webp' );
				if ( ! is_wp_error( $saved ) && $saved['path'] !== $tmp ) {
					@unlink( $tmp );
					$tmp = $saved['path'];
					$ext = 'webp';
				}
			}
		}
		$stem = sanitize_file_name( sanitize_title( $alt ? wp_trim_words( $alt, 8, '' ) : pathinfo( $name, PATHINFO_FILENAME ) ) );
		$id   = media_handle_sideload( array( 'name' => ( $stem ? $stem : 'image' ) . '.' . $ext, 'tmp_name' => $tmp ), 0 );
		if ( file_exists( $tmp ) ) {
			@unlink( $tmp );
		}
		if ( is_wp_error( $id ) ) {
			return $id;
		}
		update_post_meta( $id, '_wpmcp_hash', $hash );
		if ( $alt ) {
			update_post_meta( $id, '_wp_attachment_image_alt', wp_slash( sanitize_text_field( $alt ) ) );
		}
	}
	$src = wp_get_attachment_image_src( $id, 'full' );
	return array(
		'id'     => $id,
		'url'    => $src ? $src[0] : wp_get_attachment_url( $id ),
		'width'  => $src ? $src[1] : 0,
		'height' => $src ? $src[2] : 0,
		'alt'    => (string) get_post_meta( $id, '_wp_attachment_image_alt', true ),
		'reused' => (bool) $old,
	);
}

function wpmcp_cb_img_tag( array $image ) {
	return '<img src="' . esc_url( $image['url'] ) . '" alt="' . esc_attr( $image['alt'] ) . '" data-id="' . (int) $image['id'] . '">';
}

/* ----------------------------------------------------------------------- HTML */

function wpmcp_cb_dom( $html ) {
	$dom = new DOMDocument();
	$old = libxml_use_internal_errors( true );
	$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET );
	libxml_clear_errors();
	libxml_use_internal_errors( $old );
	return $dom;
}

function wpmcp_cb_from_html( $html, $base, $import ) {
	$dom   = wpmcp_cb_dom( $html );
	$xpath = new DOMXPath( $dom );
	foreach ( iterator_to_array( $xpath->query( '//script|//style|//noscript|//template|//svg|//form|//iframe|//nav|//comment()' . ( $base ? '|//header[not(ancestor::article)]|//footer|//aside' : '' ) ) ) as $node ) {
		$node->parentNode->removeChild( $node );
	}

	$root = null;
	foreach ( array( '//article', '//main', '//*[@role="main"]' ) as $query ) {
		$list = $xpath->query( $query );
		// More than one <article> is usually a list of cards, not the page itself.
		if ( 1 === $list->length ) {
			$root = $list->item( 0 );
			break;
		}
	}
	$root = $root ? $root : $dom->getElementsByTagName( 'body' )->item( 0 );
	if ( ! $root ) {
		return new WP_Error( 'empty_source', 'No content was found in the source.', array( 'status' => 422 ) );
	}

	$images   = array();
	$warnings = array();
	foreach ( iterator_to_array( $xpath->query( './/img', $root ) ) as $img ) {
		$src = $img->getAttribute( 'data-src' ) ? $img->getAttribute( 'data-src' ) : $img->getAttribute( 'src' );
		$new = null;
		if ( $import && count( $images ) < 40 && $src ) {
			if ( preg_match( '#^data:image/[\w+.-]+;base64,(.+)$#s', $src, $m ) ) {
				$new = wpmcp_cb_import_image( (string) base64_decode( $m[1] ), 'image', $img->getAttribute( 'alt' ) );
			} else {
				$url = $base ? WP_Http::make_absolute_url( $src, $base ) : $src;
				$get = wp_safe_remote_get( $url, array( 'timeout' => 20, 'limit_response_size' => 20 * MB_IN_BYTES ) );
				$new = is_wp_error( $get ) ? $get : wpmcp_cb_import_image( wp_remote_retrieve_body( $get ), basename( (string) wp_parse_url( $url, PHP_URL_PATH ) ), $img->getAttribute( 'alt' ) );
			}
		}
		if ( is_array( $new ) ) {
			$images[] = $new;
			foreach ( iterator_to_array( $img->attributes ) as $attribute ) {
				$img->removeAttribute( $attribute->name );
			}
			$img->setAttribute( 'src', $new['url'] );
			$img->setAttribute( 'alt', $new['alt'] );
			$img->setAttribute( 'data-id', (string) $new['id'] );
		} else {
			$warnings[] = 'Image not imported: ' . substr( $src, 0, 150 ) . ( is_wp_error( $new ) ? ' (' . $new->get_error_message() . ')' : '' );
			$img->parentNode->removeChild( $img );
		}
	}
	if ( $base ) {
		foreach ( $xpath->query( './/a[@href]', $root ) as $a ) {
			$a->setAttribute( 'href', WP_Http::make_absolute_url( $a->getAttribute( 'href' ), $base ) );
		}
	}
	// Source styling is never carried over.
	foreach ( iterator_to_array( $xpath->query( './/@class|.//@style|.//@id', $root ) ) as $attribute ) {
		$attribute->ownerElement->removeAttribute( $attribute->name );
	}

	$blocks = array();
	wpmcp_cb_walk( $root, $blocks );
	return wpmcp_cb_store_source( $blocks, $images, $warnings );
}

/** Flatten an HTML tree into content blocks. */
function wpmcp_cb_walk( DOMNode $parent, array &$blocks ) {
	$leaf   = array( 'p', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'table', 'pre', 'blockquote', 'img', 'hr', 'dl' );
	$inline = '';
	$flush  = function () use ( &$inline, &$blocks ) {
		if ( '' !== trim( wp_strip_all_tags( $inline ) ) ) {
			$blocks[] = array( 'type' => 'p', 'html' => '<p>' . trim( $inline ) . '</p>' );
		}
		$inline = '';
	};
	$xpath = new DOMXPath( $parent->ownerDocument );
	foreach ( $parent->childNodes as $node ) {
		$tag = strtolower( $node->nodeName );
		if ( in_array( $tag, $leaf, true ) ) {
			$flush();
			$blocks[] = array( 'type' => $tag, 'html' => $node->ownerDocument->saveHTML( $node ) );
		} elseif ( XML_ELEMENT_NODE === $node->nodeType && $xpath->query( './/' . implode( '|.//', $leaf ) . '|.//div|.//section', $node )->length ) {
			$flush();
			wpmcp_cb_walk( $node, $blocks );
		} elseif ( in_array( $tag, array( 'div', 'section', 'figcaption', 'button', 'li' ), true ) ) {
			$flush();
			$inline = lyt_pft_inner_html( $node );
			$flush();
		} else {
			$inline .= $node->ownerDocument->saveHTML( $node );
		}
	}
	$flush();
}

/* ----------------------------------------------------------------------- DOCX */

function wpmcp_cb_from_docx( $path, $import ) {
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new WP_Error( 'no_zip', 'The server is missing the PHP zip extension.', array( 'status' => 500 ) );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $path ) ) {
		return new WP_Error( 'bad_docx', 'The file is not a readable .docx.', array( 'status' => 400 ) );
	}
	$read = function ( $name ) use ( $zip ) {
		$stat = $zip->statName( $name );
		return ( $stat && $stat['size'] < 40 * MB_IN_BYTES ) ? $zip->getFromName( $name ) : '';
	};
	$load = function ( $name ) use ( $read ) {
		$dom = new DOMDocument();
		$xml = $read( $name );
		if ( ! $xml || false !== stripos( $xml, '<!DOCTYPE' ) || ! @$dom->loadXML( $xml, LIBXML_NONET ) ) {
			return null;
		}
		$xp = new DOMXPath( $dom );
		$xp->registerNamespace( 'w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main' );
		$xp->registerNamespace( 'a', 'http://schemas.openxmlformats.org/drawingml/2006/main' );
		$xp->registerNamespace( 'wp', 'http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing' );
		$xp->registerNamespace( 'mc', 'http://schemas.openxmlformats.org/markup-compatibility/2006' );
		return $xp;
	};

	$xp = $load( 'word/document.xml' );
	if ( ! $xp ) {
		$zip->close();
		return new WP_Error( 'bad_docx', 'The file has no readable document body.', array( 'status' => 400 ) );
	}

	$ctx = array( 'xp' => $xp, 'rels' => array(), 'lists' => array(), 'styles' => array(), 'images' => array(), 'warnings' => array() );
	$rels = new DOMDocument();
	if ( @$rels->loadXML( (string) $read( 'word/_rels/document.xml.rels' ), LIBXML_NONET ) ) {
		foreach ( $rels->getElementsByTagName( 'Relationship' ) as $rel ) {
			$ctx['rels'][ $rel->getAttribute( 'Id' ) ] = $rel->getAttribute( 'Target' );
		}
	}
	$styles = $load( 'word/styles.xml' );
	if ( $styles ) {
		foreach ( $styles->query( '//w:style' ) as $style ) {
			$ctx['styles'][ $style->getAttribute( 'w:styleId' ) ] = strtolower( $styles->evaluate( 'string(w:name/@w:val)', $style ) );
		}
	}
	$numbering = $load( 'word/numbering.xml' );
	if ( $numbering ) {
		foreach ( $numbering->query( '//w:num' ) as $num ) {
			$abstract = $numbering->evaluate( 'string(w:abstractNumId/@w:val)', $num );
			foreach ( $numbering->query( "//w:abstractNum[@w:abstractNumId='" . (int) $abstract . "']/w:lvl" ) as $level ) {
				$format = $numbering->evaluate( 'string(w:numFmt/@w:val)', $level );
				$ctx['lists'][ $num->getAttribute( 'w:numId' ) ][ (int) $level->getAttribute( 'w:ilvl' ) ] = in_array( $format, array( 'bullet', 'none', '' ), true ) ? 'ul' : 'ol';
			}
		}
	}
	$ctx['image'] = function ( $rid, $alt ) use ( &$ctx, $read, $import ) {
		$name = 'word/' . ltrim( $ctx['rels'][ $rid ] ?? '', '/' );
		if ( ! $import || 'word/' === $name ) {
			return '';
		}
		$image = wpmcp_cb_import_image( (string) $read( $name ), basename( $name ), $alt );
		if ( is_wp_error( $image ) ) {
			$ctx['warnings'][] = $image->get_error_message();
			return '';
		}
		$ctx['images'][] = $image;
		return wpmcp_cb_img_tag( $image );
	};

	$blocks = array();
	wpmcp_cb_docx_body( $xp->query( '/w:document/w:body' )->item( 0 ), $ctx, $blocks );
	$zip->close();
	return wpmcp_cb_store_source( $blocks, $ctx['images'], $ctx['warnings'] );
}

function wpmcp_cb_docx_body( DOMNode $body, array &$ctx, array &$blocks ) {
	$xp    = $ctx['xp'];
	$items = array(); // Pending list items: array( level, tag, html ).
	$code  = array(); // Pending code lines.
	$list  = '';      // Id of the list being collected.
	$flush = function () use ( &$items, &$code, &$blocks ) {
		if ( $items ) {
			$blocks[] = array( 'type' => $items[0][1], 'html' => wpmcp_cb_nest_list( $items ) );
			$items    = array();
		}
		if ( $code ) {
			$blocks[] = array( 'type' => 'pre', 'html' => '<pre>' . esc_html( rtrim( implode( "\n", $code ) ) ) . '</pre>' );
			$code     = array();
		}
	};
	foreach ( $xp->query( 'w:p|w:tbl|w:sdt/w:sdtContent/w:p|w:sdt/w:sdtContent/w:tbl', $body ) as $node ) {
		if ( 'w:tbl' === $node->nodeName ) {
			$flush();
			$html = '';
			foreach ( $xp->query( 'w:tr', $node ) as $r => $row ) {
				$html .= '<tr>';
				foreach ( $xp->query( 'w:tc', $row ) as $cell ) {
					$inner = array();
					wpmcp_cb_docx_body( $cell, $ctx, $inner );
					$parts = array_map( function ( $b ) { return 'p' === $b['type'] ? preg_replace( '#^<p>|</p>$#', '', $b['html'] ) : $b['html']; }, $inner );
					$span  = (int) $xp->evaluate( 'string(w:tcPr/w:gridSpan/@w:val)', $cell );
					$tag   = 0 === $r ? 'th' : 'td';
					$html .= "<$tag" . ( $span > 1 ? " colspan=\"$span\"" : '' ) . '>' . implode( '<br>', $parts ) . "</$tag>";
				}
				$html .= '</tr>';
			}
			$blocks[] = array( 'type' => 'table', 'html' => "<table>$html</table>" );
			continue;
		}

		$style = $ctx['styles'][ $xp->evaluate( 'string(w:pPr/w:pStyle/@w:val)', $node ) ] ?? '';
		list( $html, $plain, $mono, $images ) = wpmcp_cb_docx_runs( $node, $ctx );
		if ( $mono || preg_match( '/code|preformatted/', $style ) ) {
			if ( $items ) { $flush(); }
			$code[] = $plain;
			continue;
		}
		if ( $code && '' === trim( $plain ) && ! $images ) {
			$code[] = '';
			continue;
		}
		$num = $xp->evaluate( 'string(w:pPr/w:numPr/w:numId/@w:val)', $node );
		if ( $num && ! preg_match( '/^heading/', $style ) && '' !== trim( $plain ) ) {
			if ( $code ) { $flush(); }
			$level   = (int) $xp->evaluate( 'string(w:pPr/w:numPr/w:ilvl/@w:val)', $node );
			// A new list at the top level starts a new block.
			if ( $items && 0 === $level && $num !== $list ) { $flush(); }
			if ( ! $items ) { $list = $num; }
			$items[] = array( $level, $ctx['lists'][ $num ][ $level ] ?? 'ul', trim( $html ) );
			foreach ( $images as $image ) {
				$flush();
				$blocks[] = array( 'type' => 'img', 'html' => $image );
			}
			continue;
		}
		if ( '' === trim( $plain ) && ! $images ) {
			continue;
		}
		$flush();
		if ( '' !== trim( $plain ) ) {
			$tag = 'p';
			if ( preg_match( '/^heading (\d)/', $style, $m ) ) {
				$tag  = 'h' . min( 6, (int) $m[1] );
				$html = preg_replace( '#</?strong>#', '', $html );
			} elseif ( 'title' === $style ) {
				$tag = 'h1';
			} elseif ( preg_match( '/quote/', $style ) ) {
				$tag = 'blockquote';
			}
			$blocks[] = array( 'type' => $tag, 'html' => "<$tag>" . trim( $html ) . "</$tag>" );
		}
		foreach ( $images as $image ) {
			$blocks[] = array( 'type' => 'img', 'html' => $image );
		}
	}
	$flush();
}

/** Returns array( html, plain text, is all monospace, image tags ). */
function wpmcp_cb_docx_runs( DOMNode $p, array &$ctx ) {
	$xp     = $ctx['xp'];
	$html   = '';
	$plain  = '';
	$images = array();
	$mono   = true;
	$parts  = array(); // array( href, open tags, text html ).
	foreach ( $xp->query( './/w:r[not(ancestor::mc:Fallback) and not(ancestor::w:del) and not(ancestor::w:txbxContent)]', $p ) as $run ) {
		$text = '';
		foreach ( $xp->query( 'w:t|w:br|w:cr|w:tab|w:noBreakHyphen', $run ) as $bit ) {
			$text .= 'w:t' === $bit->nodeName ? $bit->textContent : ( 'w:tab' === $bit->nodeName ? "\t" : ( 'w:noBreakHyphen' === $bit->nodeName ? '-' : "\n" ) );
		}
		foreach ( $xp->query( './/a:blip[not(ancestor::mc:Fallback)]', $run ) as $blip ) {
			$alt   = $xp->evaluate( 'string(ancestor::w:drawing//wp:docPr/@descr)', $blip );
			$image = ( $ctx['image'] )( $blip->getAttribute( 'r:embed' ), trim( $alt ) );
			if ( $image ) {
				$images[] = $image;
			}
		}
		if ( '' === $text ) {
			continue;
		}
		$plain .= $text;
		$on     = function ( $tag ) use ( $xp, $run ) {
			return $xp->query( "w:rPr/w:$tag" . '[not(@w:val) or not(@w:val="0" or @w:val="false" or @w:val="none")]', $run )->length > 0;
		};
		$is_mono = (bool) preg_match( '/courier|consolas|mono|menlo|source code/i', $xp->evaluate( 'string(w:rPr/w:rFonts/@w:ascii)', $run ) );
		if ( '' !== trim( $text ) && ! $is_mono ) {
			$mono = false;
		}
		$link = $xp->query( 'ancestor::w:hyperlink', $run )->item( 0 );
		$href = '';
		if ( $link ) {
			$href = $ctx['rels'][ $link->getAttribute( 'r:id' ) ] ?? '';
			// Google wraps links in a redirect.
			if ( preg_match( '#^https?://www\.google\.com/url\?#', $href ) ) {
				parse_str( (string) wp_parse_url( $href, PHP_URL_QUERY ), $query );
				$href = $query['q'] ?? $href;
			}
		}
		$tags = array_keys( array_filter( array( 'strong' => $on( 'b' ), 'em' => $on( 'i' ), 'code' => $is_mono ) ) );
		$last = count( $parts ) - 1;
		if ( $last >= 0 && $parts[ $last ][0] === $href && $parts[ $last ][1] === $tags ) {
			$parts[ $last ][2] .= $text;
		} else {
			$parts[] = array( $href, $tags, $text );
		}
	}
	$mono = $mono && '' !== trim( $plain );
	foreach ( $parts as list( $href, $tags, $text ) ) {
		$out = nl2br( esc_html( $text ), false );
		foreach ( '' === trim( $text ) ? array() : $tags as $tag ) {
			$out = "<$tag>$out</$tag>";
		}
		$html .= $href ? '<a href="' . esc_url( $href ) . '">' . $out . '</a>' : $out;
	}
	return array( str_replace( '</a><a ', '</a> <a ', $html ), $plain, $mono, $images );
}

/** Turn flat (level, tag, html) items into nested lists. */
function wpmcp_cb_nest_list( array $items ) {
	$build = function ( $i, $level ) use ( &$build, $items ) {
		$tag = $items[ $i ][1];
		$out = "<$tag>";
		while ( $i < count( $items ) && $items[ $i ][0] >= $level ) {
			$out .= '<li>' . $items[ $i ][2];
			$i++;
			while ( $i < count( $items ) && $items[ $i ][0] > $level ) {
				list( $child, $i ) = $build( $i, $items[ $i ][0] );
				$out .= $child;
			}
			$out .= '</li>';
		}
		return array( "$out</$tag>", $i );
	};
	$html = '';
	$i    = 0;
	while ( $i < count( $items ) ) {
		list( $part, $i ) = $build( $i, $items[ $i ][0] );
		$html .= $part;
	}
	return $html;
}
