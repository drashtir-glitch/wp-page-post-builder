<?php
/**
 * The upload_media MCP tool, added to WordPress MCP.
 */

use Automattic\WordpressMcp\Core\RegisterMcpTool;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Wpmcp_Ext_Upload_Tool {

	public function register_tool(): void {
		$settings = get_option( 'wordpress_mcp_settings', array() );
		if ( empty( $settings['enable_rest_api_crud_tools'] ) ) {
			return;
		}

		new RegisterMcpTool(
			array(
				'name'                => 'upload_media',
				'description'         => 'Import the images from a Google Doc into the WordPress Media Library. Set route to "/custom/v1/direct-media-upload" and pass the document URL in google_doc_url. The document must be viewable by anyone with the link. This tool cannot upload a file directly: to upload a single image, use run_api_function with POST "/wpmcp/v1/media/upload-base64".',
				'type'                => 'action',
				'inputSchema'         => array(
					'type'       => 'object',
					'properties' => array(
						'route'          => array(
							'type'        => 'string',
							'description' => 'The REST API route that processes the document: "/custom/v1/direct-media-upload". "/wp/v2/media" does not work with this tool.',
						),
						'method'         => array(
							'type'        => 'string',
							'enum'        => array( 'POST' ),
							'description' => 'The HTTP method. Always POST.',
						),
						'data'           => array(
							'type'        => 'object',
							'description' => 'Optional request body. May carry google_doc_url instead of the top-level property.',
						),
						'google_doc_url' => array(
							'type'        => 'string',
							'description' => 'Google Docs URL to import images from (e.g., "https://docs.google.com/document/d/DOC_ID/edit").',
						),
						'files'          => array(
							'type'        => 'string',
							'description' => 'Alias for google_doc_url. Accepts a Google Docs URL string.',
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
	 * Run the upload request.
	 */
	public function handle_tool_run_request_2( array $data ): array {

		$route  = $data['route'];
		$method = strtoupper( $data['method'] );
		if ( 'POST' !== $method ) {
			return array( 'error' => 'Only POST is supported.', 'code' => 'invalid_method' );
		}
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
}
