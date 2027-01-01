# WordPress MCP Extended

An extended copy of Automattic's [WordPress MCP](https://github.com/Automattic/wordpress-mcp) plugin (based on 0.2.5), plus the Claude skills that use it. Together they turn a Google Doc, Word file, ticket or web page into a tested WordPress **draft** built from sections the site already uses.

## What is in this repository

| Path | What it is |
|---|---|
| `wordpress-mcp/` | The WordPress plugin, version 0.2.5.1, ready to install (`vendor/` is included, without development packages) |
| `wordpress-mcp/includes/extended/` | Everything added on top of Automattic's plugin |
| `wordpress-mcp/Readme.md` | Automattic's original plugin documentation |
| `skills/page-post-creation-sdlc/` | The current Claude skill, packaged as a Claude plugin |
| `post-creation-skill.txt` | Description of the older `post-creation` skill, still used as a fallback |

## Install the plugin

Requires WordPress 6.4+ and PHP 8.0+.

1. Copy the `wordpress-mcp` folder into `wp-content/plugins/`. If an older copy is there, replace the whole folder so that removed files do not stay behind.
2. Activate **WordPress MCP** in the WordPress admin.
3. In the plugin's settings, enable MCP and the REST API CRUD tools. The skill needs `run_api_function`, which is one of those tools.
4. Connect your MCP client as described in `wordpress-mcp/Readme.md`. Keep tokens out of this repository.

Delete operations can stay switched off: the skill does not need them.

## Install the skill

`skills/page-post-creation-sdlc/` is a complete Claude plugin folder (`.claude-plugin/plugin.json` and `skills/`). Add it to Claude as a plugin, or copy the inner `skills/page-post-creation-sdlc` folder to `~/.claude/skills/` for Claude Code.

Then give Claude a document link and the name of the connected site. The skill reads the content, matches it to existing sections, builds a draft, tests it and reports. It publishes only after an explicit yes.

## Content endpoints

Used by `page-post-creation-sdlc`. All are under `/wpmcp/v1/content/` and, except for the one-time upload link, need a signed-in user who can edit posts.

| Route | Purpose |
|---|---|
| `GET start` | Site, environment, page builder, recent items, slug state and taxonomy terms |
| `POST source` | Read a Google Doc, `.docx`, web page or HTML into numbered blocks |
| `POST upload-link` | Create a one-time link, valid for 15 minutes, for sending a local file |
| `GET sections` | List reusable sections and the pages that use them |
| `GET section` | Show the editable fields of chosen sections |
| `POST build` | Create a draft, or change one created by this endpoint |
| `GET check` | Test a draft and return a pass/fail list and a 2-hour preview link |

`build` supports Gutenberg (including ACF blocks) and Elementor, and cannot publish.

`POST /wpmcp/v1/media/upload-base64` adds a single image to the Media Library from base64 data. SVG files are refused.

### Known limits

- `build` converts body HTML to blocks itself. Do not send ready-made block markup (`<!-- wp:... -->`) in `html`: content can be lost.
- Tables are created with WordPress's "Fixed width table cells" setting on. Some themes stop such tables from wrapping; turn the setting off on the table block if columns are cut off.
- `check` compares text exactly, so writer labels in a document such as `H2:` or `CTA:` are reported as missing text.

---

## Endpoints used by the older `post-creation` skill

The `post-creation` skill relies on three bespoke WordPress REST routes under the `/custom/v1` namespace. They are part of this plugin: `post-template-profile` and `create-post-from-template` are in `includes/extended/post-templates.php`, and `direct-media-upload` is in `includes/extended/google-doc-images.php`. What follows describes how the skill calls and uses each one.

All three sit behind the standard WordPress REST authentication used by the rest of the skill (no separate auth scheme is implied anywhere in the skill).

---

## 1. `GET /custom/v1/post-template-profile`

**Purpose:** Gives the skill a single, pre-digested summary of "how this site builds a post of this type," so it doesn't have to reverse-engineer the site's conventions from scratch on every run.

**Called:** Once, during Step 0 (Capability Probe), before anything else happens.

**Request:**
```
GET /custom/v1/post-template-profile?post_type={resolved_type}
GET /custom/v1/post-template-profile?post_type={resolved_type}&reference_post_id={id}
```
- `post_type` — the post type resolved from the document's URL Path (e.g. `blog`).
- `reference_post_id` (optional) — pins the profile to one specific existing post rather than whatever the endpoint would otherwise pick as its example.

**Response (consumed fields):**
- authoring mode (Elementor / Gutenberg / Classic HTML)
- heading levels/roles used for section vs. sub-section headings
- link domain and link attribute conventions
- CTA structure (which component/widget the site's CTAs use)
- FAQ structure (which component/widget the site's FAQs use)
- categories
- featured media convention
- taxonomies applicable to the post type
- the exact ACF conclusion field name (if the site stores conclusions in ACF)
- relevant meta flags

**Behavior implied by the skill:** this is effectively a "content model summary" endpoint — it appears to inspect an existing (or specified) post of the given type server-side and return a normalized description of its structure, so the skill can clone that structure faithfully rather than guessing. It's explicitly the *preferred* source of this information.

**Failure mode:** if it returns 404 (not implemented for this site/post type), the skill falls back to manually probing `/wp/v2/types`, `/wp/v2/taxonomies`, a raw ACF sample from `/wp/v2/posts`, and a full fetch of a recent published post to derive the same information by hand (Steps 0a–0f). So this endpoint is a shortcut/optimization over that manual probe sequence, not a hard dependency.

---

## 2. `POST /custom/v1/direct-media-upload`

**Purpose:** Extracts and uploads the images embedded in a **Google Doc** directly into the WordPress media library, server-side — without the images ever passing through the model as base64 data.

**Called:** Once during Step 4 (Extract and Upload Images), only when the source is a Google Doc and the document contains images.

**Request:**
```json
POST /custom/v1/direct-media-upload
{
  "google_doc_url": "https://docs.google.com/document/d/<id>/",
  "_fields": "extracted_images,success"
}
```
- The skill is explicit that this takes a `google_doc_url`, **not** a `files` upload payload.

**Response (consumed fields):**
- `extracted_images` — an array of uploaded images, each with:
  - `attachment_id`
  - `url`
  - `filename`
- `success`

**Behavior implied by the skill:** the endpoint must, server-side, open the given Google Doc, pull out each embedded image, and create a WordPress media attachment for each one directly (bypassing `/wp/v2/media`), returning the resulting attachment IDs/URLs/filenames. The skill explicitly does **not** trust the array's order to reflect the document's image order — it re-matches each returned image back to its position in the document by **filename stem**, using the placement map it built in Step 1 from the document's `document.xml`. This implies the endpoint's own internal ordering isn't guaranteed to match reading order, so ordering fidelity is the caller's responsibility, not the endpoint's.

**Failure modes documented by the skill:**
- `missing_url` — retry the same call with `google_doc_url` explicitly set.
- 404 — treated as "media bridge missing"; the skill reports the images as skipped rather than falling back to a different upload path.
- If the endpoint's text export reports no images, the skill does not trust that at face value — it independently checks `document.xml` before concluding there are none.

---

## 3. `POST /custom/v1/create-post-from-template`

**Purpose:** The main "build the post" endpoint. It takes structured content (title, body, CTA, FAQs, taxonomy IDs, etc.) plus a reference post ID, and produces a new WordPress draft that reuses that reference post's exact structural wrapper (Elementor sections, Gutenberg prefix/wrapper/suffix blocks, or classic HTML conventions) around the new content.

**Called:** Once during Step 6 (Create Draft) — this is the *preferred* path; native `/wp/v2/{rest_base}` POST is only used as a fallback.

**Request:**
```json
POST /custom/v1/create-post-from-template
{
  "reference_post_id": 123,
  "post_type": "post",
  "title": "...",
  "slug": "...",
  "excerpt": "...",
  "body_html": "...",
  "cta": {
    "heading": "...",
    "text_html": "<p>...</p>",
    "button_text": "...",
    "button_url": "..."
  },
  "faqs": [{ "q": "...", "a": "..." }],
  "categories": [1],
  "featured_media": 123,
  "heading_roles": { "section": "h3", "sub": "h4" },
  "conclusion_html": "...",
  "acf_conclusion_field": "...",
  "meta": {},
  "status": "draft",
  "_fields": "id,slug,slug_collision,status,authoring_mode,heading_roles,components,edit_url,elementor_url,warnings"
}
```

**What it does, based on the fields it accepts and returns:**
- Clones the reference post's structure — for Elementor this means the `_elementor_data` section/widget tree; for Gutenberg the prefix/wrapper/suffix block sequence; for classic sites, the heading/link/table conventions — and drops the supplied `body_html` into the article-content slot of that structure.
- Renders the CTA into whatever component the reference post actually uses for CTAs (a section/widget for Elementor, a specific block for Gutenberg), using the `cta` object's heading/body/button fields.
- Renders `faqs` into the reference post's FAQ component (an accordion for Elementor, the equivalent block for Gutenberg).
- Assigns `categories` and `featured_media` directly.
- Applies `heading_roles` to normalize section/sub-section heading levels to match the reference post's dialect.
- Places the conclusion either in the body (as part of `body_html`) or in the ACF field named by `acf_conclusion_field`, per whichever convention the reference post follows.
- Writes any `meta` (SEO fields) supplied.
- Always creates the post with `status: "draft"` — the skill never allows this endpoint to publish.
- Reports back `slug_collision`, `authoring_mode`, `components` (which CTA/FAQ/etc. components it actually used), and `warnings` — implying the endpoint does its own internal validation/decision-making about how to fit the content into the reference structure, and surfaces uncertainty through `warnings` rather than failing silently.

**Critical caveat the skill enforces:** the endpoint's own response is **not trusted** as proof of success. After calling it, the skill always re-fetches the saved post (`GET {rest_base}/{id}?context=edit&_fields=content`) and independently verifies:
- the block markup is genuinely structured Gutenberg (not plain/unwrapped HTML mislabeled as Gutenberg),
- the reference post's prefix/wrapper/suffix blocks and any required ACF blocks are actually present,
- `block_version` reflects the structured version,
- taxonomies reported as "inherited from reference post" were actually saved — a message alone is not accepted as proof.

This implies the endpoint can occasionally report a successful structured result while actually saving degraded plain-HTML content or incomplete taxonomy assignments — which is why the skill treats every call to it as "propose," with the follow-up GET as "confirm."

**Failure/fallback path:** if this endpoint 404s or otherwise isn't usable, the skill falls back to native REST — `POST {rest_base}` for the base post, followed by a `POST {rest_base}/{id}` meta update carrying `_elementor_data` for Elementor sites — rebuilding by hand what this endpoint would otherwise have done in one call.

---

## Summary

| Endpoint | Method | Role | Hard dependency? |
|---|---|---|---|
| `/custom/v1/post-template-profile` | GET | Summarizes the site's post structure/conventions | No — manual probe fallback exists |
| `/custom/v1/direct-media-upload` | POST | Extracts & uploads Google Doc images server-side | No documented fallback — treated as skip-and-report on failure |
| `/custom/v1/create-post-from-template` | POST | Builds the draft in the site's native structure | No — native REST + manual Elementor meta fallback exists |

All three exist to save the skill from re-deriving the site's exact authoring conventions and image-handling by hand on every run — but for all three, the skill independently re-verifies the result rather than trusting the endpoint's own success response.
