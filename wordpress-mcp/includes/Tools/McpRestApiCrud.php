<?php //phpcs:ignore
/**
 * Class McpWordPressRestApi
 *
 * Registers generic MCP tools for CRUD actions on any WordPress REST API endpoint.
 *
 * @package Automattic\WordpressMcp\Tools
 */
declare( strict_types=1 );

namespace Automattic\WordpressMcp\Tools;

use Automattic\WordpressMcp\Core\RegisterMcpTool;
use WP_REST_Request;

/**
 * Class McpWordPressRestApi
 *
 * Registers generic MCP tools for CRUD actions on any WordPress REST API endpoint.
 *
 * @package Automattic\WordpressMcp\Tools
 */
class McpRestApiCrud {
	/**
	 * Constructor.
	 */
	public function __construct() {
		add_action( 'wordpress_mcp_init', array( $this, 'register_tools' ) );
	}

	/**
	 * Register generic CRUD tools for a given REST API endpoint.
	 *
	 * Example usage: You can extend this to register tools for any custom endpoint.
	 */
	public function register_tools(): void {
		// Check if REST API CRUD tools are enabled in settings.
		$settings = get_option( 'wordpress_mcp_settings', array() );
		if ( empty( $settings['enable_rest_api_crud_tools'] ) ) {
			return;
		}

		// Example: Register CRUD tools for a custom endpoint '/wp/v2/example'.
		// To use for other endpoints, duplicate and adjust the route/method/name/description as needed.

		new RegisterMcpTool(
			array(
				'name'                => 'list_api_functions',
				'description'         => 'List all available WordPress REST API endpoints that support CRUD operations (Create, Read, Update, Delete). Use this first to discover what API functions are available before inspecting or calling them.',
				'type'                => 'read',
				'inputSchema'         => array(
					'type'       => 'object',
				),
				'callback'            => array( $this, 'get_available_tools' ),
				'permission_callback' => '__return_true',
				'annotations'         => array(
					'title'         => 'List API Functions',
					'readOnlyHint'  => true,
					'openWorldHint' => false,
				),
			)
		);

		new RegisterMcpTool(
			array(
				'name'                => 'get_function_details',
				'description'         => 'Get detailed metadata for a specific WordPress REST API endpoint and HTTP method. Includes available parameters, required fields, authentication needs, and expected response structure. Use this to get the details of a specific function before calling it.',
				'type'                => 'read',
				'inputSchema'         => array(
					'type'       => 'object',
					'properties' => array(
						'route'  => array(
							'type'        => 'string',
							'description' => 'The REST API route (e.g., "/wp/v2/posts", "/wp/v2/users")',
						),
						'method' => array(
							'type'        => 'string',
							'enum'        => array( 'GET', 'POST', 'PATCH', 'DELETE' ),
							'description' => 'The HTTP method to retrieve metadata for',
						),
					),
					'required'   => array( 'route', 'method' ),
				),
				'callback'            => array( $this, 'get_tool_details' ),
				'permission_callback' => '__return_true',
				'annotations'         => array(
					'title'         => 'Get Function Details',
					'readOnlyHint'  => true,
					'openWorldHint' => false,
				),
			)
		);

		new RegisterMcpTool(
			array(
				'name'                => 'run_api_function',
				'description'         => 'Execute a specific WordPress REST API function by providing the endpoint route, HTTP method, and any required parameters or request body. Supports standard CRUD operations: GET (read), POST (create), PATCH (update), DELETE (remove). For GET requests, pagination parameters (per_page, page, offset) can be provided either in the "data" object or directly in the route query string (e.g., "/wp/v2/posts?per_page=100").',
				'type'                => 'action',
				'inputSchema'         => array(
					'type'       => 'object',
					'properties' => array(
						'route'  => array(
							'type'        => 'string',
							'description' => 'The REST API route (e.g., "/wp/v2/posts", "/wp/v2/users/123")',
						),
						'method' => array(
							'type'        => 'string',
							'enum'        => array( 'GET', 'POST', 'PATCH', 'DELETE' ),
							'description' => 'The HTTP method to use: GET, POST, PATCH, or DELETE',
						),
						'data'   => array(
							'type'        => 'object',
							'description' => 'For POST/PATCH requests: request body payload. For GET/DELETE requests: query parameters (e.g., {"per_page": 100, "page": 2}). Not required for GET or DELETE.',
						),
					),
					'required'   => array( 'route', 'method' ),
				),
				'callback'            => array( $this, 'handle_tool_run_request' ),
				'permission_callback' => '__return_true',
				'annotations'         => array(
					'title'           => 'Run API Function',
					'readOnlyHint'    => false,
					'destructiveHint' => true,
					'idempotentHint'  => false,
					'openWorldHint'   => false,
				),
			)
		);

		//create new tool same as run_api_function but only use /wp/v2/media endpoint and accept base64encoded data.
		new RegisterMcpTool(
			array(
				'name'                => 'upload_media',
				'description'         => 'Upload a media file to the WordPress REST API. For document processing flows, pass the Google Docs URL in google_doc_url (preferred) or in files.',
				'type'                => 'action',
				'inputSchema'         => array(
					'type'       => 'object',
					'properties' => array(
						'route'          => array(
							'type'        => 'string',
							'description' => 'The REST API route for media upload (e.g., "/wp/v2/media")',
						),
						'method'         => array(
							'type'        => 'string',
							'enum'        => array( 'POST' ),
							'description' => 'The HTTP method to use for media upload',
						),
						'data'           => array(
							'type'        => 'object',
							'description' => 'For POST requests: request body payload. Supports standard media upload fields and a google_doc_url property for document processing.',
						),
						'google_doc_url' => array(
							'type'        => 'string',
							'description' => 'Preferred Google Docs URL to download and process.',
						),
						'files'          => array(
							'type'        => 'string',
							'description' => 'Alias for google_doc_url. Accepts a direct URL string or a simple file object.',
						),
					),
					'required'   => array( 'route', 'method' ),
				),
				'callback'            => array( $this, 'handle_tool_run_request_2' ),
				'permission_callback' => '__return_true',
				'annotations'         => array(
					'title'           => 'Upload Media',
					'readOnlyHint'    => false,
					'destructiveHint' => true,
					'idempotentHint'  => false,
					'openWorldHint'   => false,
				),
			)
		);

	}


	/**
	 * Handle a REST API request.
	 *
	 * @param array $data The request data.
	 * @return array The response data.
	 */
	public function handle_tool_run_request( array $data ): array {
		$route  = $data['route'];
		$method = $data['method'];
		$data   = $data['data'] ?? array();

		// Parse query parameters from route if they exist (e.g., /wp/v2/posts?per_page=100).
		$parsed_route  = $route;
		$query_params  = array();
		
		if ( strpos( $route, '?' ) !== false ) {
			$route_parts  = explode( '?', $route, 2 );
			$parsed_route = $route_parts[0];
			$query_string = $route_parts[1];
			
			// Parse query string into array.
			parse_str( $query_string, $query_params );
		}

		// Merge query params from route with data params for GET requests.
		if ( 'GET' === $method && ! empty( $data ) ) {
			$query_params = array_merge( $query_params, $data );
		}

		// Get settings to check if operations are enabled.
		$settings = get_option( 'wordpress_mcp_settings', array() );

		// Check if the method is allowed based on settings.
		switch ( $method ) {
			case 'DELETE':
				if ( empty( $settings['enable_delete_tools'] ) ) {
					return array(
						'error' => 'Delete operations are disabled in MCP settings.',
						'code'  => 'operation_disabled',
					);
				}
				break;
			case 'POST':
				if ( empty( $settings['enable_create_tools'] ) ) {
					return array(
						'error' => 'Create operations are disabled in MCP settings.',
						'code'  => 'operation_disabled',
					);
				}
				break;
			case 'PATCH':
			case 'PUT':
				if ( empty( $settings['enable_update_tools'] ) ) {
					return array(
						'error' => 'Update operations are disabled in MCP settings.',
						'code'  => 'operation_disabled',
					);
				}
				break;
		}

		// Create REST request with the cleaned route (without query params).
		$rest_request = new WP_REST_Request( $method, $parsed_route );

		// Set parameters based on HTTP method.
		if ( 'GET' === $method || 'DELETE' === $method ) {
			// For GET and DELETE requests, use query parameters.
			if ( ! empty( $query_params ) ) {
				$rest_request->set_query_params( $query_params );
			}
		} else {
			// For POST, PATCH, PUT requests, use body parameters.
			if ( ! empty( $data ) ) {
				$rest_request->set_body_params( $data );
			}
		}

		$response = rest_do_request( $rest_request );
		return $response->get_data();
	}

	// new extended function to process files
	public function handle_tool_run_request_2( array $data ): array {	

		$route  = $data['route'];
		$method = strtoupper( $data['method'] );
		$body   = $data['data'] ?? array();
		$files  = $data['files'] ?? '';

		// Parse query parameters from route.
		$parsed_route = $route;
		$query_params = array();

		if ( strpos( $route, '?' ) !== false ) {
			list( $parsed_route, $query_string ) = explode( '?', $route, 2 );
			parse_str( $query_string, $query_params );
		}

		if ( 'GET' === $method && ! empty( $body ) ) {
			$query_params = array_merge( $query_params, $body );
		}

		// Permission settings.
		$settings = get_option( 'wordpress_mcp_settings', array() );

		switch ( $method ) {
			case 'DELETE':
				if ( empty( $settings['enable_delete_tools'] ) ) {
					return array(
						'error' => 'Delete operations are disabled.',
						'code'  => 'operation_disabled',
					);
				}
				break;

			case 'POST':
				if ( empty( $settings['enable_create_tools'] ) ) {
					return array(
						'error' => 'Create operations are disabled.',
						'code'  => 'operation_disabled',
					);
				}
				break;

			case 'PUT':
			case 'PATCH':
				if ( empty( $settings['enable_update_tools'] ) ) {
					return array(
						'error' => 'Update operations are disabled.',
						'code'  => 'operation_disabled',
					);
				}
				break;
		}

		/**
		 * ----------------------------------------------------
		 * FILE UPLOAD MODE (multipart/form-data)
		 * ----------------------------------------------------
		 * 
		 */
		// if ( ! empty( $files ) ) {

		// 	$url = rest_url( ltrim( $parsed_route, '/' ) );

		// 	if ( ! empty( $query_params ) ) {
		// 		$url = add_query_arg( $query_params, $url );
		// 	}

		// 	$curl_files = array();
		// 	$temp_path  = '';

		// 	$remote_url = is_array( $files ) ? ( $files['file'] ?? '' ) : $files;
		// 	if ( ! is_string( $remote_url ) || '' === trim( $remote_url ) ) {
		// 		return array(
		// 			'error' => 'No valid remote file URL was provided.',
		// 			'code'  => 'file_not_found',
		// 		);
		// 	}

		// 	if ( preg_match( '#^https?://#i', $remote_url ) ) {
		// 		$file_contents = @file_get_contents( $remote_url );
		// 		if ( false === $file_contents ) {
		// 			return array(
		// 				'error' => 'Failed to download document from URL.',
		// 				'code'  => 'file_not_found',
		// 			);
		// 		}

		// 		$temp_dir  = sys_get_temp_dir();
		// 		$file_name = basename( parse_url( $remote_url, PHP_URL_PATH ) ) ?: 'document.docx';
		// 		$temp_path = $temp_dir . '/' . uniqid( 'mcp_doc_', true ) . '_' . $file_name;

		// 		if ( false === file_put_contents( $temp_path, $file_contents ) ) {
		// 			return array(
		// 				'error' => 'Failed to write downloaded document to a temporary file.',
		// 				'code'  => 'file_not_found',
		// 			);
		// 		}

		// 		$mime = mime_content_type( $temp_path );
		// 		$curl_files = array(
		// 			'file' => curl_file_create(
		// 				$temp_path,
		// 				$mime ?: 'application/octet-stream',
		// 				$file_name
		// 			),
		// 		);

		// 	} elseif ( file_exists( $remote_url ) ) {
		// 		$mime = wp_check_filetype( $remote_url )['type'];
		// 		$curl_files = array(
		// 			'file' => curl_file_create(
		// 				$remote_url,
		// 				$mime ?: 'application/octet-stream',
		// 				basename( $remote_url )
		// 			),
		// 		);
		// 	} else {
		// 		return array(
		// 			'error' => 'File path or URL was not readable.',
		// 			'code'  => 'file_not_found',
		// 		);
		// 	}

		// 	$post_fields = array_merge( $body, $curl_files );

		// 	$ch = curl_init();

		// 	$headers = array();
		// 	if ( ! empty( $_SERVER['HTTP_AUTHORIZATION'] ) ) {
		// 		$headers[] = 'Authorization: ' . $_SERVER['HTTP_AUTHORIZATION'];
		// 	}

		// 	curl_setopt_array(
		// 		$ch,
		// 		array(
		// 			CURLOPT_URL            => $url,
		// 			CURLOPT_POST           => true,
		// 			CURLOPT_RETURNTRANSFER => true,
		// 			CURLOPT_POSTFIELDS     => $post_fields,
		// 			CURLOPT_HTTPHEADER     => $headers,
		// 		)
		// 	);

		// 	$response = curl_exec( $ch );

		// 	if ( curl_errno( $ch ) ) {
		// 		return array(
		// 			'error' => curl_error( $ch ),
		// 			'code'  => 'curl_error',
		// 		);
		// 	}

		// 	curl_close( $ch );

		// 	return json_decode( $response, true );
		// }
		$file = '';
		if ( ! empty( $files ) ) {
			if ( is_string( $files ) ) {
				$file = $files;
			} elseif ( is_array( $files ) ) {
				$file = $files['file'] ?? $files['url'] ?? $files['google_doc_url'] ?? '';
				if ( ! is_string( $file ) && isset( $files[0] ) ) {
					$file = $files[0];
				}
			}
		}

		if ( '' === $file ) {
			if ( isset( $data['google_doc_url'] ) && is_string( $data['google_doc_url'] ) ) {
				$file = $data['google_doc_url'];
			} elseif ( isset( $data['file'] ) && is_string( $data['file'] ) ) {
				$file = $data['file'];
			} elseif ( isset( $data['url'] ) && is_string( $data['url'] ) ) {
				$file = $data['url'];
			} elseif ( isset( $body['google_doc_url'] ) && is_string( $body['google_doc_url'] ) ) {
				$file = $body['google_doc_url'];
			} elseif ( isset( $body['file'] ) && is_string( $body['file'] ) ) {
				$file = $body['file'];
			} elseif ( isset( $body['url'] ) && is_string( $body['url'] ) ) {
				$file = $body['url'];
			}
		}

		if ( '' === $file || ! is_string( $file ) ) {
			return array(
				'error' => 'Invalid file value.',
				'code'  => 'invalid_file',
			);
		}

		$body['google_doc_url'] = $file;

		/**
		 * ----------------------------------------------------
		 * NORMAL JSON REQUEST (existing behaviour)
		 * ----------------------------------------------------
		 */

		$rest_request = new WP_REST_Request(
			$method,
			$parsed_route
		);

		if ( in_array( $method, array( 'GET', 'DELETE' ), true ) ) {

			if ( ! empty( $query_params ) ) {
				$rest_request->set_query_params( $query_params );
			}

		} else {

			if ( ! empty( $body ) ) {
				$rest_request->set_body_params( $body );
			}
		}
		unset( $_COOKIE[ LOGGED_IN_COOKIE ] );
		$response = rest_do_request( $rest_request );

		return $response->get_data();
	}

	/**
	 * Get all routes and methods from the WordPress REST API.
	 *
	 * @return array The routes and methods.
	 */
	public function get_available_tools(): array {
		$exact_ignore_routes       = array(
			'/',
			'/batch/v1',
		);
		$containing_ignore_strings = array(
			'oembed',
			'autosaves',
			'revisions',
			'jwt-auth',
		);
		// Get all routes and methods from the WordPress REST API.
		$routes = rest_get_server()->get_routes();
		$result = array();
		foreach ( $routes as $route => $methods ) {
			// Skip if route exactly matches any ignore route.
			if ( in_array( $route, $exact_ignore_routes, true ) ) {
				continue;
			}
			// Skip if route contains any of the ignore strings.
			foreach ( $containing_ignore_strings as $ignore_string ) {
				if ( strpos( $route, $ignore_string ) !== false ) {
					continue 2;
				}
			}
			foreach ( $methods as $the_methods ) {
				$result[] = array(
					'route'  => $route,
					'method' => key( $the_methods['methods'] ),
				);
			}
		}
		return $result;
	}

	/**
	 * Get details of a WordPress REST API tool.
	 *
	 * @param array $data The request data.
	 * @return array|null The response data.
	 */
	public function get_tool_details( array $data ): array {
		$route  = $data['route'];
		$method = $data['method'];

		$routes = rest_get_server()->get_routes();
		foreach ( $routes as $route => $methods ) {
			foreach ( $methods as $method => $args ) {
				if ( $route === $route && $method === $method ) {
					return $args;
				}
			}
		}
		return array();
	}
}
