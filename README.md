# WordPress MCP Plugin Extensions

This document explains the custom extensions added to the WordPress MCP plugin:
1. The **`upload_media`** MCP tool (`handle_tool_run_request_2`).
2. The **`/custom/v1/direct-media-upload`** custom REST API endpoint for image processing/extraction from Word documents.

---

## 1. `upload_media` MCP Tool

### Overview
The `upload_media` tool extends the basic REST API toolset (`run_api_function`) by adding support for multipart form data (`multipart/form-data`) uploads. This allows MCP client interfaces (like Claude Desktop or VS Code extensions) to send actual files to the WordPress REST API (typically `/wp/v2/media`).

*   **Tool Name**: `upload_media`
*   **Callback Function**: [`handle_tool_run_request_2`](file:///Users/drashti.r/Local%20Sites/demo/app/public/wp-content/plugins/wordpress-mcp/includes/Tools/McpRestApiCrud.php#L256)
*   **Location**: [McpRestApiCrud.php](file:///Users/drashti.r/Local%20Sites/demo/app/public/wp-content/plugins/wordpress-mcp/includes/Tools/McpRestApiCrud.php#L131-L169)

### Input Schema
The tool accepts an object with the following properties:
*   `route` (string, **required**): The REST API route for media upload (e.g., `/wp/v2/media`).
*   `method` (string, **required**): HTTP method, which must be `POST`.
*   `data` (object, optional): A standard key-value payload representing the post parameters (e.g., description, title, caption, post ID to attach the media to).
*   `files` (object, optional): A mapping of multipart form field names to absolute local file paths (e.g., `{"file": "/path/to/your/image.jpg"}`).

### Implementation Details
*   **File Verification**: Checks if the specified file paths exist locally before attempting upload.
*   **MIME-Type Resolution**: Automatically determines the MIME type using `wp_check_filetype()` to provide accurate cURL file creation metadata.
*   **Auth Propagation**: Proxies the authorization headers (`Authorization: Bearer <token>`) passed from the MCP environment so that the requests are correctly authenticated against WordPress core.
*   **cURL Integration**: Uses PHP cURL with `CURLOPT_POSTFIELDS` and `curl_file_create` to send the payload to the WordPress REST API endpoint.
*   **JSON fallback**: If no `files` array is supplied, the tool falls back to the standard JSON body-based request handler.

---

## 2. Image Processing & Extraction REST Endpoint

### Overview
This is a custom, lightweight Must-Use (MU) plugin endpoint designed to accept uploaded documents (specifically Word files like `.doc`/`.docx`) and extract embedded images directly into the WordPress Media Library. Additionally, it automates WebP optimization for PNG and JPEG files on upload.

*   **Plugin Name**: `mcp-media-upload-bridge`
*   **REST Route**: `POST /wp-json/custom/v1/direct-media-upload`
*   **Callback Function**: [`handle_direct_multipart_upload`](file:///Users/drashti.r/Local%20Sites/demo/app/public/wp-content/plugins/wordpress-mcp/includes/mu-plugin-image-processing.php#L31)
*   **Location**: [mu-plugin-image-processing.php](file:///Users/drashti.r/Local%20Sites/demo/app/public/wp-content/plugins/wordpress-mcp/includes/mu-plugin-image-processing.php)
*   **Authentication**: Public endpoint (permission callback is `__return_true`).

### Key Capabilities

#### 1. Document Extraction (`.doc` / `.docx`)
When a file is uploaded to the `file` parameter, the endpoint checks if the file has a `.doc` or `.docx` extension:
*   It opens the document as a ZIP archive (`ZipArchive`).
*   It traverses the ZIP structure to identify media assets located in directories like `word/media/` or `media/` with valid image extensions (`png`, `jpg`, `jpeg`, `gif`, `webp`, `bmp`, `svg`, `tif`, `tiff`).
*   For each image found, it extracts the binary data, creates a temporary file, and registers it in the WordPress Media Library using `media_handle_sideload`.
*   Extracted images are assigned a custom description tracking their source: `Image extracted from <original_filename>`.

#### 2. Automatic WebP Conversion & Optimization
Before sideloading JPEGs or PNGs (either standalone or extracted from documents), the endpoint:
*   Detects if the file is of type `image/jpeg` or `image/png`.
*   Loads the image using GD library's `imagecreatefromstring`.
*   **Preserves Transparency**: Ensures alpha channels are kept intact for PNGs (`imagealphablending( $image, true )` and `imagesavealpha( $image, true )`).
*   **Conversion to WebP**: Converts and saves the image to a WebP temporary file at compression quality `82` (`imagewebp(..., 82)`).
*   Updates the PHP file array metadata to route the newly generated `.webp` file to the Media Library instead of the original, bulkier file.

### Response Format
On success, it returns:
```json
{
  "success": true,
  "extracted_images": [
    {
      "attachment_id": 1234,
      "url": "http://your-site.local/wp-content/uploads/2026/07/document-name-image1.webp",
      "filename": "document-name-image1.webp"
    }
  ]
}
```
