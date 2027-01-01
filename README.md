# WordPress Page Post Builder

Turn a document, Jira ticket or pasted content into a WordPress page or post that follows your website's own structure.

Give Claude the content, and it:

- **Learns your site's structure** from its current pages and posts.
- **Matches the content to your existing blocks.** Each part goes into the block that suits its layout: FAQs into your FAQ block, cards into your cards block, a quote into your testimonial block.
- **Copies those blocks exactly**, with the same design, colors, fonts and spacing, and fills them with your text, links and images.
- **Fits the layout to the content**, for example by adding or removing cards to match the number of items.
- **Tests the result** and gives you an unpublished draft to review.

If no existing block is a close match, it uses the nearest one and tells you in the report. If the site has no page builder, blocks or reference item to copy, it adds the content as plain text for the classic editor.

This repository has two parts that work together:

- **The plugin** (`wordpress-mcp/`, version 0.2.5.1) connects Claude to your WordPress site. It is Automattic's [WordPress MCP](https://github.com/Automattic/wordpress-mcp) with extra endpoints for reading documents and for building and checking drafts.
- **The skill** (`skills/page-post-creation-sdlc/`) tells Claude how to use the plugin, from reading the content to reporting the result.

## Before you start

- **It creates drafts only.** Nothing is published without your explicit yes.
- **It reuses your site's design.** New pages are built from sections that already exist on your site, so the site needs some finished pages or posts to copy from. On a classic editor site it adds plain content instead. It does not design new layouts or write custom CSS.
- **It keeps your wording.** It does not write missing content. Gaps such as a missing author, featured image or SEO description are listed in the report.
- **Use a local or staging site first.** The skill stops and asks if the site looks live.
- **Use a clean document.** Use real headings, and include the slug, author, tags and SEO text if you have them.
- **Claude acts as the WordPress user you connect.** Setup needs an administrator, and a token created in the settings page has that administrator's rights, so keep it private.

## Where it works

| Page builder | Status |
|---|---|
| Gutenberg, including ACF blocks | **Tested** with pages and blog posts, on desktop and mobile. Recommended. |
| Elementor | **Tested** on a local site with Elementor 4.2.4 (section and column layouts): building, filling and repairing a draft, viewed on desktop and mobile. Also used successfully on a staging site. Layouts made with Flexbox containers or the Atomic Editor have not been tested separately. |
| Bricks, Beaver Builder, Breakdance, Oxygen, Divi, WPBakery | Detected only. The plugin cannot build drafts for these. |
| Classic editor (no blocks or page builder) | **Tested.** The content is saved as plain HTML: headings, paragraphs, lists and links, styled by your theme. See below. |

**How the format is chosen:** the plugin looks at the five newest published items of that type. If any use blocks or a page builder, Claude copies that structure. If none do, or nothing is published yet, it uses the classic editor format. For pages, it also looks for reusable sections across the site's other pages first.

**Classic editor drafts**

- The content goes in as it is: headings, paragraphs, lists, tables, links and images, in the document's order.
- Instructions in the document about the page or post, such as "use a hero banner" or "put this in three columns", are neither followed nor pasted. They are listed in the report.
- The title, slug, SEO text, tags and author from the document are still used in their own fields.
- The draft goes through the same tests as any other.

**Works best for:** blog posts, news, case studies, and landing or service pages on a site that already has similar content.

**Not suited to:** designed pages on new sites with nothing to copy from, brand-new designs, or sites mainly built with an unsupported page builder.

**Content it can read**

| Source | Notes |
|---|---|
| Google Doc, or `.docx` on Google Drive | Set sharing to "Anyone with the link", or connect Google Drive to Claude |
| Uploaded `.docx`, HTML or image (PNG, JPG, GIF, WebP) | SVG is not accepted |
| Public web page | Must open without signing in |
| PDF, Markdown, spreadsheet or pasted text | Claude converts it first |
| Jira ticket | Needs the Atlassian connector in Claude |

## Set up

### 1. Install the plugin

Requires WordPress 6.4+, PHP 8.0+ and the PHP `zip` extension.

1. Copy the `wordpress-mcp` folder to `wp-content/plugins/`. When updating, replace the whole folder.
2. Activate **WordPress MCP** under **Plugins**. You do not need to run Composer.

### 2. Turn on the settings

Go to **Settings > MCP** and turn on:

- Enable MCP functionality
- Enable REST API CRUD Tools
- Enable Create Tools
- Enable Update Tools

Leave **Enable Delete Tools** off. The skill does not need it.

### 3. Connect Claude

1. On the same settings page, open **Authentication Tokens**, choose how long the token should last and click **Generate New Token**. Copy it. When it expires, create a new one and update the config.
2. Add the site to your Claude Desktop config file, `claude_desktop_config.json`:

```json
{
  "mcpServers": {
    "wordpress-mcp": {
      "command": "npx",
      "args": ["-y", "@automattic/mcp-wordpress-remote@latest"],
      "env": {
        "WP_API_URL": "https://your-site.com/",
        "JWT_TOKEN": "your-token"
      }
    }
  }
}
```

3. Restart Claude. For more than one site, add one entry per site with a clear name.

This needs Node.js. An administrator's WordPress application password also works: use `WP_API_USERNAME` and `WP_API_PASSWORD` instead of `JWT_TOKEN`. Never commit tokens or passwords to this repository.

### 4. Install the skill

Add `skills/page-post-creation-sdlc/` to Claude as a plugin. For Claude Code, you can instead copy the inner `skills/page-post-creation-sdlc/skills/page-post-creation-sdlc/` folder to `~/.claude/skills/`.

## Use it

Give Claude the content and the site name:

> Create a page from this document on my staging site: https://docs.google.com/document/d/...

You can also say what type it is, which slug to use, or which existing page to match.

## How it works: the SDLC cycle

Every page or post goes through a full software development life cycle (SDLC): requirements, plan, build, test, fix, review and deploy. Claude runs the cycle up to review. Deployment waits for you.

```mermaid
flowchart LR
  A[1. Requirements] --> B[2. Plan] --> C[3. Build draft] --> D[4. Test]
  D -- problems found --> E[5. Fix]
  E -- up to 3 rounds --> D
  D -- passed --> F[6. Review]
  F -- changes wanted --> C
  F -- you say yes --> G[7. Deploy]
```

| Phase | What happens | Endpoint | Result |
|---|---|---|---|
| **1. Requirements** | Reads the document, link or Jira ticket. Separates page content from internal notes and lists gaps. Requirements in a ticket, such as the URL or due date, come first | `source`, `upload-link` | Numbered content blocks; images in the Media Library |
| **2. Plan** | Checks the environment, page builder and slug. Chooses the content type and matches each part of the document to an existing section | `start`, `sections`, `section` | A section plan |
| **3. Build** | Copies the chosen sections and fills them with the document's exact text | `build` | An unpublished draft |
| **4. Test** | Runs the automatic checks, then views the page on desktop and at 375 px mobile width beside an existing page | `check` | Pass, warning or fail for each check |
| **5. Fix** | Repairs only the sections with problems, then tests again, up to 3 rounds | `build` with `post_id` | An updated draft |
| **6. Review** | Reports what was matched, passed, fixed and not tested, and what needs a person | none | Edit link, preview link and report |
| **7. Deploy** | After your yes: confirms the draft has not changed and the slug is still free, publishes, then checks the public page on desktop and mobile. If something is wrong, sets it back to draft | WordPress core REST API | A published page |

**What the automatic test covers**

- **Content:** all source text and images are present, and nothing is left over from the copied pages
- **Page:** it loads without PHP errors, blocks are valid, there is one H1, and the header and footer match the site
- **Links and images:** links work and images have alt text
- **Details:** slug, SEO title and description, and fields that similar items have

**Safeguards**

- The build endpoint cannot publish, and it changes only unpublished drafts that it created.
- Header, footer, menus, templates and global styles are never changed.
- A check is reported as passed only if it ran and passed.

**When it stops to ask you:** it cannot read the content, the site is live or unclear, the slug is already used, or the same problem remains after 3 fix rounds.

**Classic editor sites** follow the same cycle. Planning has no sections to match, and a fix resends the whole content instead of one section.

## Known limits

- **Table columns cut off:** some themes stop tables from wrapping. Turn off "Fixed width table cells" on the table block.
- **"Source text missing" for labels:** the check compares text exactly, so writer labels such as `H2:` or `CTA:` are reported even when the real text is on the page.
- **Elementor page repeated in the footer:** this happens if the theme runs other text, such as the copyright line, through `apply_filters( 'the_content', ... )`. Fix it in the theme by using `wpautop()` or `wp_kses_post()` there instead.
- **Local sites:** Claude's browser may block a self-signed certificate. Trust the certificate to allow the desktop and mobile check.
- **Time limits:** preview links last 2 hours, upload links 15 minutes, and document data one week.

## Technical reference

### Content endpoints

Base: `/wp-json/wpmcp/v1/content`. The user must be able to edit posts.

| Method and route | Main parameters | Purpose |
|---|---|---|
| `GET /start` | `post_type`, `slug` | Site, environment, `structure` (`sections` or `classic`), page builder, recent items, slug state, taxonomy terms |
| `POST /source` | `url` or `html`, `images` | Read content into numbered blocks; returns `source_id` |
| `POST /upload-link` | none | Create a one-time link for sending a local file |
| `POST /upload/{token}` | multipart `file` | Receive that file. The token replaces sign-in and works once |
| `GET /sections` | `post_type`, `search`, `limit` | List reusable sections and where they are used |
| `GET /section` | `ids`, such as `653:2,10394:4` | Show the editable fields of sections |
| `POST /build` | `post_type`, `title`, `slug`, `source_id`, `sections`, `format` | Create a draft. Send `post_id` with `replace` or `remove` to change one |
| `GET /check` | `post_id` | Pass/fail list and preview link |

- `build` changes only unpublished drafts that it created. It writes Gutenberg or Elementor content, or plain HTML with `"format": "classic"`. The format of a draft cannot be changed later.
- `{{src:5}}` or `{{src:5-7}}` inserts the exact text of those source blocks.
- Do not send block markup (`<!-- wp:... -->`) in a section's `html`. Content can be lost. Send plain HTML or use `source_blocks`.
- SEO fields are supported for Yoast SEO and Rank Math.

The full `build` format is in [SKILL.md](skills/page-post-creation-sdlc/skills/page-post-creation-sdlc/SKILL.md).

### Media and template endpoints

Base: `/wp-json`.

| Method and route | Main parameters | Purpose |
|---|---|---|
| `POST /wpmcp/v1/media/upload-base64` | `filename`, `file_data`, `title`, `alt_text`, `caption`, `post_id` | Upload one image as base64, up to about 15 MB. SVG is refused |
| `POST /custom/v1/direct-media-upload` | `google_doc_url` | Import the images from a Google Doc, converting JPG and PNG to WebP |
| `GET /custom/v1/post-template-profile` | `post_type`, `reference_post_id` | Describe how existing posts of a type are built |
| `POST /custom/v1/create-post-from-template` | See `includes/extended/post-templates.php` | Create a draft modelled on an existing post, as Elementor, blocks or classic HTML |

### Files

| Path | Contents |
|---|---|
| `wordpress-mcp/includes/extended/` | All code added to Automattic's plugin |
| `wordpress-mcp/Readme.md` and `wordpress-mcp/docs/` | Automattic's original documentation |
| `skills/page-post-creation-sdlc/` | The skill |

## License

The plugin is GPL-2.0-or-later, by Automattic, with additions in `includes/extended/`.
