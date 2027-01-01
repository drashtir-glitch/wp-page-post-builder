<?php
/**
 * Builds a draft from sections the site already uses, then checks it.
 *
 * GET  /wpmcp/v1/content/start     Everything needed before building, in one call.
 * GET  /wpmcp/v1/content/sections  Which sections exist, and on which pages.
 * GET  /wpmcp/v1/content/section   The editable text, links and images of chosen sections.
 * POST /wpmcp/v1/content/build     Create a draft, or change one created here.
 * GET  /wpmcp/v1/content/check     Test a draft and return a pass/fail list plus a preview link.
 *
 * Supports Gutenberg (including ACF blocks), Elementor, and plain HTML for the classic editor.
 * Nothing here can publish.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

const WPMCP_CB_META = '_wpmcp_build';

add_action( 'rest_api_init', function () {
	$can    = function () { return current_user_can( 'edit_posts' ); };
	$routes = array(
		'start'    => array( 'GET', 'wpmcp_cb_start', array(
			'post_type' => array( 'type' => 'string', 'default' => 'post' ),
			'slug'      => array( 'type' => 'string' ),
		) ),
		'sections' => array( 'GET', 'wpmcp_cb_inventory', array(
			'post_type' => array( 'type' => 'string', 'default' => 'page', 'description' => 'One or more post types, separated by commas.' ),
			'limit'     => array( 'type' => 'integer', 'default' => 200, 'maximum' => 500, 'description' => 'Newest items to read per post type.' ),
			'search'    => array( 'type' => 'string', 'description' => 'Only sections containing this text or block name.' ),
		) ),
		'section'  => array( 'GET', 'wpmcp_cb_section_details', array(
			'ids' => array( 'type' => 'string', 'required' => true, 'description' => 'Section ids such as "653:2", separated by commas.' ),
		) ),
		'build'    => array( 'POST', 'wpmcp_cb_build', array() ),
		'check'    => array( 'GET', 'wpmcp_cb_check', array(
			'post_id' => array( 'type' => 'integer', 'required' => true ),
		) ),
	);
	foreach ( $routes as $name => list( $method, $callback, $args ) ) {
		register_rest_route( 'wpmcp/v1', '/content/' . $name, array(
			'methods'             => $method,
			'callback'            => $callback,
			'permission_callback' => $can,
			'args'                => $args,
		) );
	}
} );

/* ------------------------------------------------------------------- sections */

/** The top-level sections of a post: array( index => array( kind, node ) ). */
function wpmcp_cb_sections( $post_id ) {
	$out = array();
	if ( 'elementor' === lyt_pft_mode( $post_id ) ) {
		foreach ( (array) lyt_pft_get_data( $post_id ) as $node ) {
			$out[] = array( 'kind' => 'elementor', 'node' => $node );
		}
		return $out;
	}
	foreach ( parse_blocks( (string) get_post_field( 'post_content', $post_id ) ) as $block ) {
		if ( null !== $block['blockName'] ) {
			$out[] = array( 'kind' => 'gutenberg', 'node' => $block );
		}
	}
	return $out;
}

/** Load a section by "post:index". */
function wpmcp_cb_load_section( $id ) {
	if ( ! preg_match( '/^(\d+):(\d+)$/', (string) $id, $m ) ) {
		return new WP_Error( 'bad_section', "'$id' is not a section id. Use \"post_id:index\"." );
	}
	$post = get_post( (int) $m[1] );
	if ( ! $post || $post->post_password || ! current_user_can( 'publish' === $post->post_status ? 'read_post' : 'edit_post', $post->ID ) ) {
		return new WP_Error( 'bad_section', "Post {$m[1]} does not exist or cannot be read." );
	}
	$sections = wpmcp_cb_sections( $post->ID );
	if ( ! isset( $sections[ (int) $m[2] ] ) ) {
		return new WP_Error( 'bad_section', "Post {$m[1]} has sections 0 to " . ( count( $sections ) - 1 ) . ", not {$m[2]}." );
	}
	return $sections[ (int) $m[2] ] + array( 'post' => $post->ID );
}

/** What kind of value an ACF block field holds. "style" fields are never editable. */
function wpmcp_cb_acf_type( $name, $value, array $data ) {
	static $types = array();
	$key = $data[ '_' . $name ] ?? '';
	if ( is_string( $key ) && $key && ! isset( $types[ $key ] ) ) {
		$field         = function_exists( 'acf_get_field' ) ? acf_get_field( $key ) : false;
		$types[ $key ] = $field ? $field['type'] : '';
	}
	$type = is_string( $key ) && $key ? $types[ $key ] : '';
	$map  = array(
		'text' => 'text', 'textarea' => 'text', 'email' => 'text', 'number' => 'text', 'wysiwyg' => 'html',
		'link' => 'link', 'url' => 'url', 'oembed' => 'url', 'page_link' => 'url', 'image' => 'image', 'file' => 'file', 'repeater' => 'rows',
	);
	if ( $type ) {
		$out = $map[ $type ] ?? 'style';
		// Some text fields hold a color, class or size.
		return ( 'text' === $out && is_string( $value ) && preg_match( '/^(#[0-9a-f]{3,8}|rgba?\(.*\)|-?\d+(\.\d+)?(px|em|rem|vh|vw|%))$/i', $value ) ) ? 'style' : $out;
	}
	if ( is_array( $value ) ) {
		return isset( $value['url'] ) ? 'link' : 'style';
	}
	if ( isset( $data[ $name . '_0' ] ) || preg_grep( '/^' . preg_quote( $name, '/' ) . '_0_/', array_keys( $data ) ) ) {
		return 'rows';
	}
	if ( is_numeric( $value ) && preg_match( '/im(age|g)|icon|logo|photo/', $name ) ) {
		return 'image';
	}
	return ( is_string( $value ) && ! preg_match( '/colou?r|class|style|column|_bg|align|size/', $name ) && ! preg_match( '/^(#[0-9a-f]{3,8}|yes|no|\d*)$/i', $value ) )
		? ( $value !== wp_strip_all_tags( $value ) ? 'html' : 'text' ) : 'style';
}

/** Editable values of a section: path => array( type, value ). */
function wpmcp_cb_slots( array $section ) {
	$slots = array();
	if ( 'elementor' === $section['kind'] ) {
		wpmcp_cb_elementor_slots( $section['node'], '', $slots );
		return $slots;
	}
	$data = $section['node']['attrs']['data'] ?? array();
	foreach ( is_array( $data ) ? $data : array() as $name => $value ) {
		if ( '_' === $name[0] ) {
			continue;
		}
		$type = wpmcp_cb_acf_type( $name, $value, $data );
		if ( 'style' !== $type ) {
			$slots[ $name ] = array( 'type' => $type, 'value' => 'rows' === $type ? (int) $value : $value );
		}
	}
	if ( ! empty( $section['node']['innerBlocks'] ) ) {
		$slots['html'] = array( 'type' => 'inner', 'value' => wpmcp_cb_text( serialize_blocks( $section['node']['innerBlocks'] ) ) );
	}
	return $slots;
}

function wpmcp_cb_elementor_slots( $node, $path, array &$slots ) {
	foreach ( $node['settings'] ?? array() as $key => $value ) {
		wpmcp_cb_elementor_setting( (string) $key, $value, $path . 'settings.' . $key, $slots );
	}
	$children = $node['elements'] ?? array();
	if ( count( $children ) > 1 ) {
		$slots[ $path . 'elements' ] = array( 'type' => 'rows', 'value' => count( $children ) );
	}
	foreach ( $children as $i => $child ) {
		wpmcp_cb_elementor_slots( $child, $path . "elements.$i.", $slots );
	}
}

function wpmcp_cb_elementor_setting( $key, $value, $path, array &$slots ) {
	if ( '_' === $key[0] || preg_match( '/colou?r|align|typography|shadow|border|background_|padding|margin|css|class|animation|_size|_tag$|html_tag|position|transform|overlay/', $key ) ) {
		return;
	}
	if ( is_array( $value ) ) {
		if ( isset( $value['url'] ) ) {
			$slots[ $path ] = array( 'type' => array_key_exists( 'id', $value ) ? 'image' : 'link', 'value' => $value );
		} elseif ( isset( $value[0] ) && is_array( $value[0] ) ) {
			$slots[ $path ] = array( 'type' => 'rows', 'value' => count( $value ) );
			foreach ( $value as $i => $row ) {
				foreach ( $row as $sub => $item ) {
					wpmcp_cb_elementor_setting( (string) $sub, $item, "$path.$i.$sub", $slots );
				}
			}
		}
	} elseif ( is_string( $value ) && '' !== $value && preg_match( '/(title|text|editor|content|description|caption|name|job|label|heading|html|number|subtitle|price|prefix|suffix)$/', $key ) ) {
		$slots[ $path ] = array( 'type' => $value !== wp_strip_all_tags( $value ) || 'editor' === $key ? 'html' : 'text', 'value' => $value );
	}
}

function wpmcp_cb_section_name( array $section ) {
	if ( 'elementor' === $section['kind'] ) {
		$types = array();
		array_walk_recursive( $section['node'], function ( $v, $k ) use ( &$types ) {
			if ( 'widgetType' === $k ) {
				$types[ $v ] = true;
			}
		} );
		$types = array_keys( $types );
		sort( $types );
		return 'elementor: ' . implode( '+', $types );
	}
	return $section['node']['blockName'];
}

/* ---------------------------------------------------------------------- start */

function wpmcp_cb_start( WP_REST_Request $request ) {
	$type = sanitize_key( $request['post_type'] );
	if ( ! post_type_exists( $type ) ) {
		return new WP_Error( 'bad_post_type', "'$type' is not a post type here.", array( 'status' => 400, 'available' => array_values( get_post_types( array( 'public' => true ) ) ) ) );
	}
	$recent = get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => 5, 'has_password' => false ) );
	$object = get_post_type_object( $type );
	$taxonomies = array();
	foreach ( lyt_pft_rest_taxonomies( $type ) as $tax ) {
		$terms = get_terms( array( 'taxonomy' => $tax, 'hide_empty' => false, 'number' => 60, 'orderby' => 'count', 'order' => 'DESC' ) );
		$taxonomies[ $tax ] = array(
			'total' => (int) wp_count_terms( array( 'taxonomy' => $tax, 'hide_empty' => false ) ),
			'terms' => is_wp_error( $terms ) ? array() : wp_list_pluck( $terms, 'name', 'term_id' ),
		);
	}
	$settings = get_option( 'wordpress_mcp_settings', array() );
	$builders = array_unique( array_map( function ( $p ) { return wpmcp_cb_builder( $p->ID ); }, $recent ) );
	return array(
		'site'        => array( 'url' => home_url( '/' ), 'environment' => wp_get_environment_type(), 'hidden_from_search' => ! get_option( 'blog_public' ) ),
		'post_type'   => $type,
		'can_create'  => current_user_can( $object->cap->create_posts ) && ! empty( $settings['enable_create_tools'] ),
		'post_types'  => array_values( get_post_types( array( 'public' => true, 'show_in_rest' => true ) ) ),
		// "classic": nothing published here has blocks or a page builder, so there is no layout to copy.
		'structure'   => array_diff( $builders, array( 'classic' ) ) ? 'sections' : 'classic',
		'recent'      => array_map( function ( $p ) {
			return array(
				'id'       => $p->ID,
				'title'    => $p->post_title,
				'url'      => get_permalink( $p ),
				'builder'  => wpmcp_cb_builder( $p->ID ),
				'sections' => array_map( function ( $s, $i ) use ( $p ) { return "{$p->ID}:$i " . wpmcp_cb_section_name( $s ); }, array_slice( wpmcp_cb_sections( $p->ID ), 0, 20 ), array_keys( array_slice( wpmcp_cb_sections( $p->ID ), 0, 20 ) ) ),
				'fields'   => array_keys( wpmcp_cb_filled_fields( $p->ID ) ),
				'template' => get_page_template_slug( $p->ID ),
			);
		}, $recent ),
		'slug'        => $request['slug'] ? wpmcp_cb_slug_state( sanitize_title( $request['slug'] ) ) : null,
		'taxonomies'  => $taxonomies,
		'seo'         => wpmcp_cb_seo_keys() ? true : false,
	);
}

/** Which builder a post really uses. A leftover flag without layout data does not count. */
function wpmcp_cb_builder( $id ) {
	$mode = lyt_pft_mode( $id );
	if ( 'classic' !== $mode ) {
		return $mode;
	}
	$content = (string) get_post_field( 'post_content', $id );
	foreach ( array( 'bricks' => '_bricks_page_content_2', 'beaver' => '_fl_builder_data', 'breakdance' => '_breakdance_data', 'oxygen' => 'ct_builder_shortcodes' ) as $name => $key ) {
		if ( get_post_meta( $id, $key, true ) ) {
			return $name;
		}
	}
	return false !== strpos( $content, '[et_pb_' ) ? 'divi' : ( false !== strpos( $content, '[vc_row' ) ? 'wpbakery' : 'classic' );
}

/** Everything already using a slug, in any type or status, including trash. */
function wpmcp_cb_slug_state( $slug, $except = 0 ) {
	global $wpdb;
	$rows = $wpdb->get_results( $wpdb->prepare(
		"SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} WHERE post_name IN (%s, %s) AND post_type NOT IN ('revision','nav_menu_item','attachment') AND ID <> %d",
		$slug,
		$slug . '__trashed',
		$except
	) );
	return array(
		'slug'  => $slug,
		'free'  => ! $rows,
		'users' => array_map( function ( $r ) {
			return array( 'id' => (int) $r->ID, 'type' => $r->post_type, 'status' => $r->post_status, 'title' => $r->post_title, 'built_here' => (bool) get_post_meta( $r->ID, WPMCP_CB_META, true ) );
		}, $rows ),
	);
}

function wpmcp_cb_seo_keys() {
	if ( defined( 'WPSEO_VERSION' ) ) {
		return array( 'title' => '_yoast_wpseo_title', 'description' => '_yoast_wpseo_metadesc', 'keyword' => '_yoast_wpseo_focuskw' );
	}
	if ( defined( 'RANK_MATH_VERSION' ) ) {
		return array( 'title' => 'rank_math_title', 'description' => 'rank_math_description', 'keyword' => 'rank_math_focus_keyword' );
	}
	return array();
}

/** Names and values of the ACF post fields that are filled in. */
function wpmcp_cb_filled_fields( $id ) {
	$objects = function_exists( 'get_field_objects' ) ? get_field_objects( $id, false ) : array();
	$out     = array();
	foreach ( is_array( $objects ) ? $objects : array() as $name => $field ) {
		if ( ! empty( $field['value'] ) && ! in_array( $field['type'], array( 'true_false', 'button_group', 'radio' ), true ) ) {
			$out[ $name ] = $field['type'];
		}
	}
	return $out;
}

/* ------------------------------------------------------------------ inventory */

function wpmcp_cb_inventory( WP_REST_Request $request ) {
	$search = strtolower( trim( (string) $request['search'] ) );
	$groups = array();
	$pages  = 0;
	foreach ( array_filter( array_map( 'sanitize_key', explode( ',', $request['post_type'] ) ) ) as $type ) {
		if ( ! is_post_type_viewable( $type ) ) {
			continue;
		}
		$ids = get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'has_password' => false, 'numberposts' => max( 1, (int) $request['limit'] ), 'fields' => 'ids' ) );
		foreach ( array_chunk( $ids, 50 ) as $chunk ) {
			_prime_post_caches( $chunk, false, true );
			foreach ( $chunk as $id ) {
				$pages++;
				foreach ( wpmcp_cb_sections( $id ) as $i => $section ) {
					$name = wpmcp_cb_section_name( $section );
					// Loose paragraphs and headings are body text, not reusable sections.
					if ( preg_match( '#^core/(?!columns|group|media-text|cover|block)#', $name ) ) {
						continue;
					}
					$slots  = wpmcp_cb_slots( $section );
					$texts  = array();
					$shape  = array();
					$images = 0;
					$links  = 0;
					foreach ( $slots as $path => $slot ) {
						if ( 'rows' === $slot['type'] ) {
							if ( $slot['value'] && ! preg_match( '/[_.]\d+[_.]/', $path ) ) {
								$shape[ $path ] = $slot['value'];
							}
						} elseif ( 'image' === $slot['type'] ) {
							$images += $slot['value'] ? 1 : 0;
						} elseif ( 'link' === $slot['type'] ) {
							$links += ! empty( $slot['value']['url'] ) ? 1 : 0;
						} elseif ( is_string( $slot['value'] ) && 'url' !== $slot['type'] && '' !== trim( $slot['value'] ) ) {
							$texts[] = wpmcp_cb_text( $slot['value'] );
						}
					}
					if ( $search && false === strpos( strtolower( $name . ' ' . implode( ' ', $texts ) ), $search ) ) {
						continue;
					}
					$row = array( 'id' => "$id:$i", 'page' => wpmcp_cb_text( get_the_title( $id ) ), 'heading' => mb_substr( $texts[0] ?? '', 0, 80 ) );
					$row += array_filter( array( 'items' => $shape, 'images' => $images, 'links' => $links, 'words' => str_word_count( implode( ' ', $texts ) ), 'takes_html' => isset( $slots['html'] ) ) );
					$groups[ $name ]['uses']       = ( $groups[ $name ]['uses'] ?? 0 ) + 1;
					$groups[ $name ]['examples'][] = $row;
				}
			}
		}
	}
	uasort( $groups, function ( $a, $b ) { return $b['uses'] <=> $a['uses']; } );
	foreach ( $groups as $name => &$group ) {
		$block          = class_exists( 'WP_Block_Type_Registry' ) ? WP_Block_Type_Registry::get_instance()->get_registered( $name ) : null;
		$group['title'] = $block ? $block->title : '';
		// Show different layouts first, newest page first.
		$seen = array();
		$rest = array();
		foreach ( $group['examples'] as $row ) {
			$key = wp_json_encode( array( $row['items'] ?? 0, $row['images'] ?? 0, $row['links'] ?? 0 ) );
			if ( isset( $seen[ $key ] ) ) {
				$rest[] = $row;
			} else {
				$seen[ $key ] = $row;
			}
		}
		$group['examples'] = array_slice( array_merge( array_values( $seen ), $rest ), 0, $search ? 20 : 4 );
	}
	return array( 'items_read' => $pages, 'sections' => $groups );
}

function wpmcp_cb_section_details( WP_REST_Request $request ) {
	$out = array();
	foreach ( array_slice( array_filter( array_map( 'trim', explode( ',', $request['ids'] ) ) ), 0, 20 ) as $id ) {
		$section = wpmcp_cb_load_section( $id );
		if ( is_wp_error( $section ) ) {
			$out[ $id ] = array( 'error' => $section->get_error_message() );
			continue;
		}
		$slots = wpmcp_cb_slots( $section );
		if ( isset( $slots['html'] ) ) {
			$slots['html']['value'] = wp_trim_words( $slots['html']['value'], 40 );
		}
		$out[ $id ] = array( 'name' => wpmcp_cb_section_name( $section ), 'slots' => $slots );
	}
	return $out;
}

/* ----------------------------------------------------------- filling a section */

/** Replace {{src:5}} or {{src:5-7}} with the exact source text. */
function wpmcp_cb_fill_source( $value, $html, $ctx ) {
	return preg_replace_callback( '/\{\{src:([\d,\s-]+)\}\}/', function ( $m ) use ( $html, $ctx ) {
		$blocks = wpmcp_cb_source_range( $m[1], $ctx );
		return $html ? implode( "\n", array_column( $blocks, 'html' ) ) : implode( ' ', array_column( $blocks, 'text' ) );
	}, $value );
}

function wpmcp_cb_source_range( $range, $ctx ) {
	$out = array();
	foreach ( explode( ',', (string) $range ) as $part ) {
		$ends = array_map( 'intval', explode( '-', trim( $part ) ) );
		$last = $ends[1] ?? $ends[0];
		$hit  = array_filter( $ctx->source['blocks'] ?? array(), function ( $b ) use ( $ends, $last ) { return $b['n'] >= $ends[0] && $b['n'] <= $last && empty( $b['field'] ); } );
		if ( ! $hit ) {
			$ctx->problems[] = "Source blocks '$part' do not exist" . ( $ctx->source ? '.' : ' because source_id is missing or expired.' );
		}
		$out = array_merge( $out, $hit );
	}
	return $out;
}

/** Turn a client value into what a slot of this type stores. Returns null and records a problem if it does not fit. */
function wpmcp_cb_value( $type, $value, $old, $path, $ctx ) {
	$bad = function ( $why ) use ( $path, $ctx ) {
		$ctx->problems[] = "$path: $why";
		return null;
	};
	switch ( $type ) {
		case 'text':
		case 'html':
			if ( ! is_scalar( $value ) ) {
				return $bad( 'needs text.' );
			}
			$value = wpmcp_cb_fill_source( (string) $value, 'html' === $type, $ctx );
			return false === strpos( $value, '<' ) ? $value : wp_kses_post( $value );
		case 'url':
			return is_string( $value ) ? esc_url_raw( $value ) : $bad( 'needs a URL.' );
		case 'link':
			if ( '' === $value || array() === $value ) {
				return is_array( $old ) ? '' : $old;
			}
			if ( ! is_array( $value ) ) {
				return $bad( 'needs {"title": "...", "url": "..."}.' );
			}
			$new = array_merge( is_array( $old ) ? $old : array( 'title' => '', 'url' => '', 'target' => '' ), array_intersect_key( $value, array_flip( array( 'title', 'url', 'target' ) ) ) );
			$new['url'] = esc_url_raw( (string) $new['url'] );
			if ( isset( $new['title'] ) ) {
				$new['title'] = wp_strip_all_tags( wpmcp_cb_fill_source( (string) $new['title'], false, $ctx ) );
			}
			return $new;
		case 'image':
		case 'file':
			if ( ! $value ) {
				return is_array( $old ) ? array( 'id' => '', 'url' => '' ) : '';
			}
			if ( ! is_numeric( $value ) || 'attachment' !== get_post_type( (int) $value ) ) {
				return $bad( 'needs a Media Library id.' );
			}
			return is_array( $old ) ? array_merge( $old, array( 'id' => (int) $value, 'url' => wp_get_attachment_url( (int) $value ) ) ) : (int) $value;
	}
	return $bad( 'cannot be set directly.' );
}

/** Set flat ACF block data, where rows are stored as name_0_field. */
function wpmcp_cb_set_acf( array &$data, array $values, $prefix, array &$touched, $ctx ) {
	foreach ( $values as $name => $value ) {
		$path = $prefix . $name;
		if ( ! array_key_exists( $path, $data ) || '_' === $path[0] ) {
			$ctx->problems[] = "$path: this section has no such field.";
			continue;
		}
		$type = wpmcp_cb_acf_type( $path, $data[ $path ], $data );
		if ( 'style' === $type ) {
			$ctx->problems[] = "$path: this is a style or layout setting. Styles come from the site and are not changed.";
		} elseif ( 'rows' !== $type ) {
			$new = wpmcp_cb_value( $type, $value, $data[ $path ], $path, $ctx );
			if ( null !== $new ) {
				$data[ $path ]    = $new;
				$touched[ $path ] = true;
			}
		} elseif ( ! is_array( $value ) || ( $value && ! wp_is_numeric_array( $value ) ) ) {
			$ctx->problems[] = "$path: needs a list of rows.";
		} else {
			$count = (int) $data[ $path ];
			$rows  = array();
			foreach ( $data as $key => $item ) {
				if ( preg_match( '/^(_?)' . preg_quote( $path, '/' ) . '_(\d+)_(.+)$/', $key, $m ) ) {
					$rows[ (int) $m[2] ][ $m[1] . '|' . $m[3] ] = $item;
					unset( $data[ $key ] );
				}
			}
			if ( $value && ( ! $count || ! $rows ) ) {
				$ctx->problems[] = "$path: the copied section has no row to copy. Use an example that has at least one.";
				continue;
			}
			$data[ $path ]    = count( $value );
			$touched[ $path ] = true;
			foreach ( $value as $i => $row ) {
				foreach ( $rows[ $i ] ?? end( $rows ) as $key => $item ) {
					list( $hidden, $field ) = explode( '|', $key, 2 );
					$data[ "{$hidden}{$path}_{$i}_{$field}" ] = $item;
				}
				wpmcp_cb_set_acf( $data, (array) $row, "{$path}_{$i}_", $touched, $ctx );
			}
		}
	}
}

/** Set values in an Elementor section by dotted path. */
function wpmcp_cb_set_elementor( array &$node, array $values, $prefix, array &$touched, $ctx ) {
	foreach ( $values as $name => $value ) {
		$path  = $prefix . $name;
		$slots = array();
		wpmcp_cb_elementor_slots( $node, '', $slots );
		if ( ! isset( $slots[ $path ] ) ) {
			$ctx->problems[] = "$path: this section has no such text, link, image or list.";
			continue;
		}
		$ref = &$node;
		foreach ( explode( '.', $path ) as $step ) {
			$ref = &$ref[ $step ];
		}
		if ( 'rows' !== $slots[ $path ]['type'] ) {
			$new = wpmcp_cb_value( $slots[ $path ]['type'], $value, $ref, $path, $ctx );
			if ( null !== $new ) {
				$ref              = $new;
				$touched[ $path ] = true;
			}
		} elseif ( ! is_array( $value ) || ! $value || ! wp_is_numeric_array( $value ) ) {
			$ctx->problems[] = "$path: needs a list of rows.";
		} else {
			$old = array_values( $ref );
			$ref = array();
			foreach ( $value as $i => $row ) {
				$ref[ $i ] = $old[ $i ] ?? end( $old );
			}
			$touched[ $path ] = true;
			unset( $ref );
			foreach ( $value as $i => $row ) {
				wpmcp_cb_set_elementor( $node, (array) $row, "$path.$i.", $touched, $ctx );
			}
		}
		unset( $ref );
	}
}

/** Convert HTML to blocks the way the site writes them. */
function wpmcp_cb_inner_blocks( $html ) {
	$dom  = wpmcp_cb_dom( $html );
	$used = array();
	$home = wp_parse_url( home_url(), PHP_URL_HOST );
	foreach ( ( new DOMXPath( $dom ) )->query( '//h2|//h3|//h4' ) as $h ) {
		$id = $base = 'h-' . sanitize_title( $h->textContent );
		for ( $n = 1; isset( $used[ $id ] ); $n++ ) {
			$id = "$base-$n";
		}
		$used[ $id ] = true;
		$h->setAttribute( 'id', $id );
	}
	foreach ( $dom->getElementsByTagName( 'a' ) as $a ) {
		$host = wp_parse_url( $a->getAttribute( 'href' ), PHP_URL_HOST );
		if ( $host && $host !== $home ) {
			$a->setAttribute( 'target', '_blank' );
			$a->setAttribute( 'rel', 'noreferrer noopener' );
		}
	}
	$body = $dom->getElementsByTagName( 'body' )->item( 0 );
	$out  = $body ? lyt_pft_html_to_blocks( lyt_pft_inner_html( $body ) ) : '';
	return array_values( array_filter( parse_blocks( $out ), function ( $b ) { return null !== $b['blockName']; } ) );
}

/** Plain HTML for the classic editor: the source as it is, with images marked the way WordPress marks them. */
function wpmcp_cb_classic_html( $html ) {
	$dom = wpmcp_cb_dom( $html );
	foreach ( $dom->getElementsByTagName( 'img' ) as $img ) {
		$media = (int) $img->getAttribute( 'data-id' );
		if ( $media ) {
			$img->setAttribute( 'class', "alignnone size-full wp-image-$media" );
			$img->removeAttribute( 'data-id' );
		}
	}
	$body = $dom->getElementsByTagName( 'body' )->item( 0 );
	return $body ? trim( lyt_pft_inner_html( $body ) ) : '';
}

/**
 * Make one new section from a client spec:
 *   { from: "653:2", set: { field: value }, keep: true }
 *   { from: "15528:1", html: "..." | source_blocks: "4-60" }   Fills a wrapper section's body.
 *   { html | source_blocks }                                   Plain body content.
 */
function wpmcp_cb_make_section( $spec, $label, $ctx ) {
	$start = count( $ctx->problems );
	$html  = null;
	if ( isset( $spec['source_blocks'] ) ) {
		$html = implode( "\n", array_column( wpmcp_cb_source_range( $spec['source_blocks'], $ctx ), 'html' ) );
	} elseif ( isset( $spec['html'] ) ) {
		$html = wp_kses_post( wpmcp_cb_fill_source( (string) $spec['html'], true, $ctx ) );
	}

	$made = array();
	if ( $ctx->classic ) {
		if ( ! empty( $spec['from'] ) || ! $html ) {
			$ctx->problems[] = 'classic format takes only "source_blocks" or "html".';
		} else {
			$made[] = array( 'kind' => 'classic', 'node' => wpmcp_cb_classic_html( $html ) );
		}
	} elseif ( empty( $spec['from'] ) ) {
		if ( ! $html ) {
			$ctx->problems[] = 'needs "from", "html" or "source_blocks".';
		} else {
			foreach ( wpmcp_cb_inner_blocks( $html ) as $block ) {
				$made[] = array( 'kind' => 'gutenberg', 'node' => $block );
			}
		}
	} else {
		$section = wpmcp_cb_load_section( $spec['from'] );
		if ( is_wp_error( $section ) ) {
			$ctx->problems[] = $section->get_error_message();
		} else {
			$touched = array();
			$set     = isset( $spec['set'] ) && is_array( $spec['set'] ) ? $spec['set'] : array();
			$before  = count( $ctx->problems );
			if ( 'elementor' === $section['kind'] ) {
				wpmcp_cb_set_elementor( $section['node'], $set, '', $touched, $ctx );
				if ( null !== $html ) {
					$ctx->problems[] = 'Elementor sections take text through "set", not "html" or "source_blocks". Use {{src:N}} in "set".';
				}
				$used = array();
				$list = array( $section['node'] );
				lyt_pft_reid( $list, $used );
				$section['node'] = $list[0];
			} else {
				if ( $set ) {
					$data = isset( $section['node']['attrs']['data'] ) && is_array( $section['node']['attrs']['data'] ) ? $section['node']['attrs']['data'] : array();
					wpmcp_cb_set_acf( $data, $set, '', $touched, $ctx );
					$section['node']['attrs']['data'] = $data;
				}
				// Block ids must be unique, and ACF makes a new one when it is missing.
				unset( $section['node']['attrs']['id'] );
				if ( null !== $html ) {
					$old = $section['node']['innerContent'];
					if ( ! $section['node']['innerBlocks'] ) {
						$ctx->problems[] = 'this section has no body area for "html" or "source_blocks". Use "set".';
					}
					$blocks  = wpmcp_cb_inner_blocks( $html );
					$content = array( is_string( $old[0] ?? null ) ? $old[0] : "\n" );
					foreach ( $blocks as $n => $block ) {
						if ( $n ) {
							$content[] = "\n\n";
						}
						$content[] = null;
					}
					$content[] = is_string( end( $old ) ) ? end( $old ) : "\n";
					$section['node']['innerBlocks']  = $blocks;
					$section['node']['innerContent'] = $content;
					$touched['html']                 = true;
				}
			}
			if ( count( $ctx->problems ) > $before ) {
				$ctx->available[ $spec['from'] ] = array_map( function ( $s ) { return $s['type']; }, wpmcp_cb_slots( wpmcp_cb_load_section( $spec['from'] ) ) );
			}
			// Anything not replaced still shows the copied page's content, so say so.
			if ( empty( $spec['keep'] ) && 0 !== strpos( $spec['from'], $ctx->self . ':' ) ) {
				foreach ( wpmcp_cb_slots( $section ) as $path => $slot ) {
					$value = 'link' === $slot['type'] ? trim( ( $slot['value']['title'] ?? '' ) . ' ' . ( $slot['value']['url'] ?? '' ) ) : $slot['value'];
					if ( isset( $touched[ $path ] ) || 'rows' === $slot['type'] || empty( $value ) ) {
						continue;
					}
					$ctx->leftover[] = array( 'section' => $label, 'field' => $path, 'type' => $slot['type'], 'value' => is_string( $value ) ? mb_substr( wpmcp_cb_text( $value ), 0, 100 ) : $value );
				}
			}
			// Editing a section of this draft: what was left over stays so until it is set.
			if ( empty( $spec['keep'] ) && 0 === strpos( $spec['from'], $ctx->self . ':' ) ) {
				foreach ( $ctx->before as $item ) {
					if ( "{$ctx->self}:{$item['section']}" === $spec['from'] && ! isset( $touched[ $item['field'] ] ) ) {
						$ctx->leftover[] = array( 'section' => $label ) + $item;
					}
				}
			}
			$made[] = $section;
		}
	}
	for ( $i = $start; $i < count( $ctx->problems ); $i++ ) {
		$ctx->problems[ $i ] = "Section $label: " . $ctx->problems[ $i ];
	}
	return $made;
}

/* ---------------------------------------------------------------------- build */

/**
 * Create a draft from "sections", or with "post_id" change a draft made here:
 * "sections" rebuilds it, "replace": { index: spec } swaps single sections, "remove": [index].
 * "format": "classic" saves plain HTML, for sites with no blocks or page builder to copy from.
 */
function wpmcp_cb_build( WP_REST_Request $request ) {
	$b   = $request->get_json_params();
	$b   = is_array( $b ) && $b ? $b : $request->get_params();
	$id  = (int) ( $b['post_id'] ?? 0 );
	$log = array();
	$ctx = (object) array( 'source' => null, 'problems' => array(), 'leftover' => array(), 'available' => array(), 'self' => $id, 'before' => array(), 'classic' => false );

	if ( $id ) {
		$old = get_post_meta( $id, WPMCP_CB_META, true );
		if ( ! $old || ! in_array( get_post_status( $id ), array( 'draft', 'pending' ), true ) || ! current_user_can( 'edit_post', $id ) ) {
			return new WP_Error( 'not_editable', "Post $id is not an unpublished draft made by this endpoint.", array( 'status' => 403 ) );
		}
		$type = get_post_type( $id );
	} else {
		$old  = array();
		$type = sanitize_key( $b['post_type'] ?? 'post' );
		if ( ! post_type_exists( $type ) || ! current_user_can( get_post_type_object( $type )->cap->create_posts ) ) {
			return new WP_Error( 'bad_post_type', "You cannot create '$type' items here.", array( 'status' => 400 ) );
		}
		if ( empty( $b['title'] ) || empty( $b['sections'] ) ) {
			return new WP_Error( 'missing', 'title and sections are required.', array( 'status' => 400 ) );
		}
	}

	$ctx->before  = $old['leftover'] ?? array();
	$ctx->classic = 'classic' === ( $b['format'] ?? $old['format'] ?? '' );
	if ( $id && $ctx->classic !== ( 'classic' === ( $old['format'] ?? '' ) ) ) {
		return new WP_Error( 'format_fixed', 'The format of an existing draft cannot be changed. Create a new draft.', array( 'status' => 400 ) );
	}
	if ( $ctx->classic && ( ! empty( $b['replace'] ) || ! empty( $b['remove'] ) ) ) {
		return new WP_Error( 'no_sections', 'A classic draft has no separate sections. Send all of "sections" again.', array( 'status' => 400 ) );
	}
	$source_id   = (string) ( $b['source_id'] ?? $old['source_id'] ?? '' );
	if ( $source_id ) {
		$ctx->source = wpmcp_cb_get_source( $source_id );
	}

	// Slug: never accept a silent "-2".
	$slug = isset( $b['slug'] ) || ! $id ? sanitize_title( basename( untrailingslashit( (string) ( $b['slug'] ?? $b['title'] ) ) ) ) : '';
	if ( $slug ) {
		$state = wpmcp_cb_slug_state( $slug, $id );
		if ( ! $state['free'] ) {
			return new WP_Error( 'slug_taken', "The slug '$slug' is already used. If it is a draft built_here, send its id as post_id to update it.", array( 'status' => 409, 'users' => $state['users'] ) );
		}
	}

	// Sections.
	$sections = null;
	if ( ! empty( $b['sections'] ) && is_array( $b['sections'] ) ) {
		$sections = array();
		foreach ( array_values( $b['sections'] ) as $i => $spec ) {
			$sections = array_merge( $sections, wpmcp_cb_make_section( (array) $spec, $i, $ctx ) );
		}
	} elseif ( $id && ( ! empty( $b['replace'] ) || ! empty( $b['remove'] ) ) ) {
		$sections = wpmcp_cb_sections( $id );
		$total    = count( $sections );
		$kept     = array_diff( array_column( $old['leftover'] ?? array(), 'section' ), array_keys( (array) ( $b['replace'] ?? array() ) ), (array) ( $b['remove'] ?? array() ) );
		foreach ( (array) ( $b['replace'] ?? array() ) as $i => $spec ) {
			if ( ! isset( $sections[ $i ] ) ) {
				$ctx->problems[] = "Section $i does not exist. The draft has 0 to " . ( $total - 1 ) . '.';
				continue;
			}
			$sections[ $i ] = wpmcp_cb_make_section( (array) $spec, $i, $ctx );
		}
		foreach ( (array) ( $b['remove'] ?? array() ) as $i ) {
			$sections[ (int) $i ] = array();
		}
		$flat = array();
		foreach ( $sections as $section ) {
			$flat = array_merge( $flat, isset( $section['kind'] ) ? array( $section ) : $section );
		}
		$ctx->leftover = array_merge( array_values( array_filter( $old['leftover'] ?? array(), function ( $l ) use ( $kept ) { return in_array( $l['section'], $kept, true ); } ) ), $ctx->leftover );
		$sections      = $flat;
	}
	$kinds = array_unique( array_column( $sections ?? array(), 'kind' ) );
	if ( count( $kinds ) > 1 ) {
		$ctx->problems[] = 'Gutenberg and Elementor sections cannot be mixed in one item.';
	}
	foreach ( array_merge( array( $b['featured_media'] ?? 0 ) ) as $media ) {
		if ( $media && ! wp_attachment_is_image( (int) $media ) ) {
			$ctx->problems[] = "featured_media $media is not an image in the Media Library.";
		}
	}
	if ( $ctx->problems ) {
		return new WP_Error( 'invalid_sections', 'Nothing was saved. Fix these and send again.', array( 'status' => 422, 'problems' => array_values( array_unique( $ctx->problems ) ), 'available_fields' => $ctx->available ) );
	}

	// Save. WordPress strips one level of slashes, so add it.
	$post = array( 'post_type' => $type, 'post_status' => $id ? get_post_status( $id ) : 'draft' );
	if ( $id ) {
		$post['ID'] = $id;
	}
	if ( isset( $b['title'] ) ) {
		$post['post_title'] = wp_strip_all_tags( wpmcp_cb_fill_source( (string) $b['title'], false, $ctx ) );
	}
	if ( $slug ) {
		$post['post_name'] = $slug;
	}
	if ( isset( $b['excerpt'] ) ) {
		$post['post_excerpt'] = wp_strip_all_tags( wpmcp_cb_fill_source( (string) $b['excerpt'], false, $ctx ) );
	}
	if ( isset( $b['parent'] ) && is_post_type_hierarchical( $type ) ) {
		$post['post_parent'] = (int) $b['parent'];
	}
	$elementor = array( 'elementor' ) === array_values( $kinds );
	if ( null !== $sections ) {
		$nodes = array_column( $sections, 'node' );
		$post['post_content'] = $elementor
			? implode( "\n", array_map( function ( $s ) { return implode( "\n", array_map( function ( $v ) { return in_array( $v['type'], array( 'text', 'html' ), true ) ? wpautop( $v['value'] ) : ''; }, wpmcp_cb_slots( $s ) ) ); }, $sections ) )
			: implode( "\n\n", $ctx->classic ? $nodes : array_map( 'serialize_block', $nodes ) );
	}
	$saved = $id ? wp_update_post( wp_slash( $post ), true ) : wp_insert_post( wp_slash( $post ), true );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	$id = (int) $saved;

	if ( $elementor ) {
		update_post_meta( $id, '_elementor_edit_mode', 'builder' );
		update_post_meta( $id, '_elementor_template_type', 'page' === $type ? 'wp-page' : 'wp-post' );
		update_post_meta( $id, '_elementor_version', defined( 'ELEMENTOR_VERSION' ) ? ELEMENTOR_VERSION : '3.0.0' );
		update_post_meta( $id, '_elementor_data', wp_slash( wp_json_encode( array_column( $sections, 'node' ) ) ) );
		delete_post_meta( $id, '_elementor_css' );
	}

	// Page template and small theme flags come from a reference item.
	$ref = (int) ( $b['reference_post_id'] ?? 0 );
	if ( $ref && get_post_type( $ref ) === $type && current_user_can( 'read_post', $ref ) ) {
		foreach ( array( '_wp_page_template', '_elementor_page_settings', 'ast-featured-img', 'site-post-title', 'ast-disable-related-posts' ) as $key ) {
			$value = get_post_meta( $ref, $key, true );
			if ( '' !== $value ) {
				update_post_meta( $id, $key, wp_slash( $value ) );
			}
		}
	}

	// Terms by id or name. New terms only when asked, because they show site-wide.
	$allowed = lyt_pft_rest_taxonomies( $type );
	foreach ( (array) ( $b['taxonomies'] ?? array() ) as $tax => $terms ) {
		if ( ! in_array( $tax, $allowed, true ) || ! current_user_can( get_taxonomy( $tax )->cap->assign_terms ) ) {
			$log[] = "Taxonomy '$tax' does not apply here and was skipped.";
			continue;
		}
		$ids = array();
		foreach ( (array) $terms as $term ) {
			$found = is_numeric( $term ) ? get_term( (int) $term, $tax ) : get_term_by( 'name', (string) $term, $tax );
			if ( ! $found && ! is_numeric( $term ) ) {
				$found = get_term_by( 'slug', sanitize_title( $term ), $tax );
			}
			if ( ! $found && ! empty( $b['create_terms'] ) && ! is_numeric( $term ) && current_user_can( get_taxonomy( $tax )->cap->manage_terms ) ) {
				$new   = wp_insert_term( wp_slash( sanitize_text_field( $term ) ), $tax );
				$found = is_wp_error( $new ) ? null : get_term( $new['term_id'], $tax );
			}
			if ( $found && ! is_wp_error( $found ) ) {
				$ids[] = (int) $found->term_id;
			} else {
				$log[] = "'$term' does not exist in '$tax'.";
			}
		}
		wp_set_object_terms( $id, $ids, $tax );
	}

	if ( isset( $b['featured_media'] ) ) {
		$b['featured_media'] ? set_post_thumbnail( $id, (int) $b['featured_media'] ) : delete_post_thumbnail( $id );
	}

	$keys = wpmcp_cb_seo_keys();
	foreach ( (array) ( $b['seo'] ?? array() ) as $name => $value ) {
		if ( isset( $keys[ $name ] ) ) {
			update_post_meta( $id, $keys[ $name ], wp_slash( sanitize_text_field( $value ) ) );
		} else {
			$log[] = "SEO '$name' was not saved: no supported SEO plugin field.";
		}
	}

	// Post-level ACF fields, only ones that exist for this post type.
	if ( ! empty( $b['acf'] ) && is_array( $b['acf'] ) && function_exists( 'acf_get_field_groups' ) ) {
		$known = array();
		foreach ( acf_get_field_groups( array( 'post_id' => $id, 'post_type' => $type ) ) as $group ) {
			foreach ( (array) acf_get_fields( $group ) as $field ) {
				$known[ $field['name'] ] = $field['key'];
			}
		}
		foreach ( $b['acf'] as $name => $value ) {
			if ( ! isset( $known[ $name ] ) ) {
				$log[] = "ACF field '$name' does not exist here. Available: " . implode( ', ', array_keys( $known ) );
				continue;
			}
			$clean = function ( $v ) use ( &$clean, $ctx ) {
				if ( is_array( $v ) ) {
					return array_map( $clean, $v );
				}
				if ( ! is_string( $v ) ) {
					return $v;
				}
				$v = wpmcp_cb_fill_source( $v, true, $ctx );
				return false === strpos( $v, '<' ) ? $v : wp_kses_post( $v );
			};
			update_field( $known[ $name ], wp_slash( $clean( $value ) ), $id );
		}
	}
	$log = array_merge( $log, $ctx->problems );

	update_post_meta( $id, WPMCP_CB_META, wp_slash( array(
		'source_id' => $source_id,
		'ignore'    => array_map( 'strval', (array) ( $b['ignore_source_blocks'] ?? $old['ignore'] ?? array() ) ),
		'slug'      => $slug ? $slug : ( $old['slug'] ?? '' ),
		'format'    => $ctx->classic ? 'classic' : '',
		'reference' => $ref ? $ref : ( $old['reference'] ?? 0 ),
		'leftover'  => null === $sections ? ( $old['leftover'] ?? array() ) : $ctx->leftover,
	) ) );

	return array(
		'id'       => $id,
		'status'   => get_post_status( $id ),
		'slug'     => get_post_field( 'post_name', $id ),
		'builder'  => wpmcp_cb_builder( $id ),
		'sections' => array_map( function ( $s, $i ) use ( $id ) { return "$id:$i " . wpmcp_cb_section_name( $s ); }, wpmcp_cb_sections( $id ), array_keys( wpmcp_cb_sections( $id ) ) ),
		'leftover' => null === $sections ? ( $old['leftover'] ?? array() ) : $ctx->leftover,
		'warnings' => $log,
		'edit_url' => admin_url( "post.php?post=$id&action=edit" ),
		'next'     => "GET /wpmcp/v1/content/check?post_id=$id",
	);
}

/* ---------------------------------------------------------------- preview link */

/** A link that shows one draft without signing in, for two hours. */
function wpmcp_cb_preview_link( $id ) {
	$expires = time() + 2 * HOUR_IN_SECONDS;
	$args    = array( 'p' => $id, 'post_type' => get_post_type( $id ), 'wpmcp_preview' => $expires . '-' . wp_hash( "wpmcp_preview|$id|$expires" ) );
	if ( 'page' === $args['post_type'] ) {
		$args = array( 'page_id' => $id, 'wpmcp_preview' => $args['wpmcp_preview'] );
	}
	return add_query_arg( $args, home_url( '/' ) );
}

function wpmcp_cb_preview_allowed( $id ) {
	$token = isset( $_GET['wpmcp_preview'] ) ? sanitize_text_field( wp_unslash( $_GET['wpmcp_preview'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
	if ( ! preg_match( '/^(\d+)-([a-f0-9]+)$/', $token, $m ) || (int) $m[1] < time() ) {
		return false;
	}
	return hash_equals( wp_hash( "wpmcp_preview|$id|{$m[1]}" ), $m[2] )
		&& in_array( get_post_status( $id ), array( 'draft', 'pending' ), true )
		&& get_post_meta( $id, WPMCP_CB_META, true );
}

if ( isset( $_GET['wpmcp_preview'] ) && ! is_admin() ) { // phpcs:ignore WordPress.Security.NonceVerification
	defined( 'DONOTCACHEPAGE' ) || define( 'DONOTCACHEPAGE', true );

	// Let the main query, and only it, return the draft.
	add_filter( 'posts_results', function ( $posts, $query ) {
		if ( $query->is_main_query() && 1 === count( $posts ) && wpmcp_cb_preview_allowed( $posts[0]->ID ) ) {
			$status = get_post_status_object( $posts[0]->post_status );
			$was    = $status->public;
			$status->public = true;
			add_filter( 'the_posts', function ( $found ) use ( $status, $was ) {
				$status->public = $was;
				return $found;
			}, 0 );
			remove_action( 'template_redirect', 'redirect_canonical' );
			nocache_headers();
			header( 'X-Robots-Tag: noindex, nofollow' );
			header( 'Referrer-Policy: same-origin' );
		}
		return $posts;
	}, 10, 2 );
}

/* ---------------------------------------------------------------------- check */

/** Letters and digits only, so typography differences do not count as missing text. */
function wpmcp_cb_plain( $html ) {
	return preg_replace( '/[^\p{L}\p{N}]+/u', '', mb_strtolower( wpmcp_cb_text( $html ) ) );
}

function wpmcp_cb_check( WP_REST_Request $request ) {
	$id    = (int) $request['post_id'];
	$build = get_post_meta( $id, WPMCP_CB_META, true );
	if ( ! $build || ! current_user_can( 'edit_post', $id ) ) {
		return new WP_Error( 'not_built_here', "Post $id was not made by /content/build.", array( 'status' => 404 ) );
	}
	$post    = get_post( $id );
	$preview = wpmcp_cb_preview_link( $id );
	$checks  = array();
	$add     = function ( $name, $ok, $detail = null, $level = 'fail' ) use ( &$checks ) {
		$checks[] = array_filter( array( 'check' => $name, 'result' => $ok ? 'pass' : $level, 'detail' => $ok ? null : $detail ), function ( $v ) { return null !== $v; } );
	};

	$add( 'Is an unpublished draft', in_array( $post->post_status, array( 'draft', 'pending' ), true ), $post->post_status );
	$add( 'Slug is as requested and unique', $post->post_name === $build['slug'] && wpmcp_cb_slug_state( $post->post_name, $id )['free'], array( 'wanted' => $build['slug'], 'saved' => $post->post_name ) );

	// Layout.
	$builder = wpmcp_cb_builder( $id );
	$bad     = array();
	if ( 'gutenberg' === $builder ) {
		$walk = function ( $blocks ) use ( &$walk, &$bad ) {
			foreach ( $blocks as $block ) {
				if ( null === $block['blockName'] ) {
					if ( '' !== trim( $block['innerHTML'] ) ) {
						$bad[] = 'Text outside any block: ' . mb_substr( wpmcp_cb_text( $block['innerHTML'] ), 0, 80 );
					}
				} elseif ( ! WP_Block_Type_Registry::get_instance()->is_registered( $block['blockName'] ) ) {
					$bad[] = $block['blockName'] . ' is not registered.';
				}
				$walk( $block['innerBlocks'] );
			}
		};
		$walk( parse_blocks( $post->post_content ) );
	}
	$classic = 'classic' === ( $build['format'] ?? '' );
	if ( $classic ) {
		$add( 'Saved as plain HTML for the classic editor', 'classic' === $builder && '' !== trim( $post->post_content ), $builder );
	} else {
		$add( 'Layout blocks are valid', ! $bad && 'classic' !== $builder, $bad ? $bad : 'Saved as plain HTML, not blocks.' );
	}
	$recent = $build['reference'] ? $build['reference'] : ( get_posts( array( 'post_type' => $post->post_type, 'post_status' => 'publish', 'numberposts' => 1, 'fields' => 'ids' ) )[0] ?? 0 );
	if ( $recent ) {
		$add( 'Same builder as the reference', wpmcp_cb_builder( $recent ) === $builder, array( 'draft' => $builder, 'reference' => wpmcp_cb_builder( $recent ) ), $classic ? 'warn' : 'fail' );
	}

	// The real page, as a visitor would get it.
	$get  = function ( $url ) {
		$r = wp_remote_get( $url, array( 'timeout' => 30, 'redirection' => 3, 'sslverify' => 'local' !== wp_get_environment_type() ) );
		return is_wp_error( $r ) ? array( 0, $r->get_error_message() ) : array( wp_remote_retrieve_response_code( $r ), wp_remote_retrieve_body( $r ) );
	};
	list( $code, $page ) = $get( $preview );
	$add( 'Page loads', 200 === $code, $code ? "HTTP $code" : $page );
	if ( 200 === $code ) {
		preg_match_all( '#<b>(?:Warning|Notice|Deprecated|Fatal error|Parse error)</b>:.{0,250}|There has been a critical error#s', $page, $m );
		$add( 'No PHP errors on the page', ! $m[0], array_slice( array_unique( array_map( 'wpmcp_cb_text', $m[0] ) ), 0, 5 ) );

		$body = wpmcp_cb_dom( $page );
		$xp   = new DOMXPath( $body );
		foreach ( iterator_to_array( $xp->query( '//script|//style|//noscript|//template' ) ) as $node ) {
			$node->parentNode->removeChild( $node );
		}
		$text = wpmcp_cb_plain( $body->saveHTML( $body->getElementsByTagName( 'body' )->item( 0 ) ) );
		preg_match_all( '/\{\{[^}]{1,60}\}\}|\blorem ipsum\b|\[\/?[a-z][a-z0-9]*_[a-z0-9_]+[^\]]*\]/i', wpmcp_cb_text( $body->saveHTML( $body->getElementsByTagName( 'body' )->item( 0 ) ) ), $m );
		$add( 'No placeholders or raw shortcodes', ! $m[0], array_slice( array_unique( $m[0] ), 0, 10 ) );
		$h1 = array_map( function ( $n ) { return trim( $n->textContent ); }, iterator_to_array( $xp->query( '//h1' ) ) );
		$add( 'Exactly one H1', 1 === count( $h1 ), $h1, 'warn' );

		// Header and footer against a published item.
		if ( $recent ) {
			list( $ref_code, $ref_page ) = $get( get_permalink( $recent ) );
			if ( 200 === $ref_code ) {
				$rx   = new DOMXPath( wpmcp_cb_dom( $ref_page ) );
				$diff = array();
				foreach ( array( 'header', 'footer' ) as $tag ) {
					$a = $xp->query( "//$tag" );
					$b = $rx->query( "//$tag" );
					$a = $a->length ? wpmcp_cb_plain( $a->item( 'footer' === $tag ? $a->length - 1 : 0 )->textContent ) : '';
					$b = $b->length ? wpmcp_cb_plain( $b->item( 'footer' === $tag ? $b->length - 1 : 0 )->textContent ) : '';
					// Scripts and styles are stripped from the draft only, so compare how much is shared.
					if ( $a && $b && false === strpos( $b, mb_substr( $a, 0, 200 ) ) ) {
						$diff[] = $tag;
					} elseif ( ! $a && $b ) {
						$diff[] = "$tag is missing";
					}
				}
				$add( 'Header and footer match the reference', ! $diff, $diff, 'warn' );
			} else {
				$add( 'Header and footer match the reference', false, 'Not checked: the reference page did not load (' . ( $ref_code ? "HTTP $ref_code" : $ref_page ) . '). Run the check again.', 'warn' );
			}
		}

		// Every source line must be on the page.
		$source = $build['source_id'] ? wpmcp_cb_get_source( $build['source_id'] ) : null;
		if ( $source ) {
			$ignore = array();
			foreach ( $build['ignore'] as $range ) {
				$ends   = array_map( 'intval', explode( '-', $range ) );
				$ignore = array_merge( $ignore, range( $ends[0], $ends[1] ?? $ends[0] ) );
			}
			$known   = $text . wpmcp_cb_plain( $post->post_title . ' ' . $post->post_excerpt );
			$missing = array();
			foreach ( $source['blocks'] as $block ) {
				if ( ! empty( $block['field'] ) || in_array( $block['n'], $ignore, true ) ) {
					continue;
				}
				foreach ( preg_split( '#</(?:p|li|h[1-6]|t[dh]|blockquote)>|<br\s*/?>|<(?:ul|ol)[^>]*>#i', $block['html'] ) as $line ) {
					$plain = wpmcp_cb_plain( $line );
					if ( '' !== $plain && false === strpos( $known, $plain ) ) {
						$missing[] = array( 'n' => $block['n'], 'text' => mb_substr( wpmcp_cb_text( $line ), 0, 160 ) );
					}
				}
				preg_match_all( '/data-id="(\d+)"/', $block['html'], $imgs );
				foreach ( $imgs[1] as $img ) {
					$file = pathinfo( (string) wp_get_attachment_url( (int) $img ), PATHINFO_FILENAME );
					if ( $file && false === strpos( $page, $file ) ) {
						$missing[] = array( 'n' => $block['n'], 'image' => (int) $img );
					}
				}
			}
			$add( 'All source text and images are on the page', ! $missing, array_slice( $missing, 0, 40 ) );
		} else {
			$add( 'All source text and images are on the page', false, 'Not checked: the draft has no source_id, or it expired after a week.', 'warn' );
		}
	}
	// Copied text or links are wrong on a new page. Copied icons and images may be fine.
	$is_image = function ( $l ) { return in_array( $l['type'], array( 'image', 'file' ), true ); };
	$words    = array_values( array_filter( $build['leftover'], function ( $l ) use ( $is_image ) { return ! $is_image( $l ); } ) );
	$pictures = array_values( array_filter( $build['leftover'], $is_image ) );
	$add( 'No text or links left over from the copied pages', ! $words, $words );
	$add( 'Images reused from the copied pages suit this one', ! $pictures, $pictures, 'warn' );

	// Images and links inside the item itself.
	$html = $post->post_content;
	$prev = $GLOBALS['post'] ?? null;
	$GLOBALS['post'] = $post; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	setup_postdata( $post );
	ob_start();
	try {
		$html = 'elementor' === $builder && class_exists( '\Elementor\Plugin' ) ? \Elementor\Plugin::$instance->frontend->get_builder_content( $id ) : do_blocks( $post->post_content );
		$html = $html ? $html : $post->post_content;
	} catch ( Throwable $e ) {
		$add( 'Sections render', false, $e->getMessage() );
	}
	ob_end_clean();
	$GLOBALS['post'] = $prev; // phpcs:ignore WordPress.WP.GlobalVariablesOverride
	$prev ? setup_postdata( $prev ) : wp_reset_postdata();
	$xp     = new DOMXPath( wpmcp_cb_dom( $html ) );
	$no_alt = array();
	foreach ( $xp->query( '//img' ) as $img ) {
		if ( ! $img->hasAttribute( 'alt' ) || '' === trim( $img->getAttribute( 'alt' ) ) ) {
			$no_alt[] = basename( $img->getAttribute( 'src' ) );
		}
	}
	$add( 'Images have alt text', ! $no_alt, array_values( array_unique( $no_alt ) ), 'warn' );

	$links = array();
	$dead  = array();
	foreach ( $xp->query( '//a' ) as $a ) {
		$href = trim( $a->getAttribute( 'href' ) );
		if ( '' === $href || '#' === $href ) {
			$dead[] = 'No address: ' . mb_substr( trim( $a->textContent ), 0, 60 );
		} elseif ( preg_match( '#^(https?:)?//|^/#', $href ) && ! preg_match( '#(facebook|twitter|linkedin|whatsapp|x)\.com#', $href ) ) {
			$links[ WP_Http::make_absolute_url( $href, home_url( '/' ) ) ] = true;
		}
	}
	unset( $links[ get_permalink( $id ) ] );
	// Pages of this site are looked up directly instead of requested.
	foreach ( array_keys( $links ) as $url ) {
		if ( 0 === strpos( $url, home_url( '/' ) ) && ( untrailingslashit( strtok( $url, '?#' ) ) === untrailingslashit( home_url() ) || 'publish' === get_post_status( url_to_postid( $url ) ) ) ) {
			unset( $links[ $url ] );
		}
	}
	$requests = array();
	foreach ( array_slice( array_keys( $links ), 0, 40 ) as $url ) {
		if ( wp_http_validate_url( $url ) ) {
			$requests[] = array( 'url' => $url, 'type' => 'HEAD' );
		} else {
			$dead[] = "Not a valid address: $url";
		}
	}
	$unsure = array();
	if ( $requests ) {
		// All at once, so many links take no longer than one.
		$options = array( 'timeout' => 12, 'connect_timeout' => 8, 'follow_redirects' => false, 'verify' => 'local' === wp_get_environment_type() ? false : ABSPATH . WPINC . '/certificates/ca-bundle.crt' );
		foreach ( \WpOrg\Requests\Requests::request_multiple( $requests, $options ) as $i => $r ) {
			$status = $r instanceof \WpOrg\Requests\Response ? (int) $r->status_code : 0;
			if ( in_array( $status, array( 404, 410 ), true ) ) {
				$dead[] = "HTTP $status: " . $requests[ $i ]['url'];
			} elseif ( ! $status || $status >= 400 ) {
				$unsure[] = ( $status ? "HTTP $status" : 'No reply' ) . ': ' . $requests[ $i ]['url'];
			}
		}
	}
	$add( 'Links work', ! $dead, array_values( array_unique( $dead ) ) );
	$add( 'All links could be tested', ! $unsure && count( $links ) <= 40, $unsure ? $unsure : 'More than 40 links; only the first 40 were tested.', 'warn' );

	// Details other items of this type have.
	$keys = wpmcp_cb_seo_keys();
	if ( $keys ) {
		$empty = array_keys( array_filter( array( 'title' => ! get_post_meta( $id, $keys['title'], true ), 'description' => ! get_post_meta( $id, $keys['description'], true ) ) ) );
		$add( 'SEO title and description are set', ! $empty, $empty, 'warn' );
	}
	if ( $recent ) {
		$gaps = array();
		if ( has_post_thumbnail( $recent ) && ! has_post_thumbnail( $id ) ) {
			$gaps[] = 'featured image';
		}
		if ( has_excerpt( $recent ) && ! has_excerpt( $id ) ) {
			$gaps[] = 'excerpt';
		}
		foreach ( lyt_pft_rest_taxonomies( $post->post_type ) as $tax ) {
			if ( has_term( '', $tax, $recent ) && ! has_term( '', $tax, $id ) ) {
				$gaps[] = "taxonomy $tax";
			}
		}
		foreach ( array_diff_key( wpmcp_cb_filled_fields( $recent ), wpmcp_cb_filled_fields( $id ) ) as $name => $kind ) {
			$gaps[] = "ACF field $name ($kind)";
		}
		$add( 'Has every detail the reference has', ! $gaps, $gaps, 'warn' );
	}

	$count = array_count_values( array_column( $checks, 'result' ) );
	return array(
		'post_id'       => $id,
		'passed'        => empty( $count['fail'] ),
		'failed'        => $count['fail'] ?? 0,
		'warnings'      => $count['warn'] ?? 0,
		'checks'        => $checks,
		'preview_link'  => $preview,
		'reference_url' => $recent ? get_permalink( $recent ) : null,
		'note'          => 'preview_link works without signing in for 2 hours. This does not judge how the page looks: view it on desktop and mobile.',
	);
}
