# Typemill Plugins and Themes

Custom themes and plugins for [Typemill](https://typemill.net), a flat-file CMS.

---

## Themes

### `court` — Court

A sports-club theme for small Verein sites: navy court-band hero with CSS court lines, shuttle-lime
buttons, schedule tables that stay tables, compact top bar and news cards with a side stripe. Defaults
match a crest like SUS Sehnde’s navy; court and accent colours are overridable. Ships two readymades
(sports club, news homepage). Plain CSS, no build step.

→ See [`themes/court/README.md`](themes/court/README.md) for full documentation.

---

### `rueckenwind` — Rückenwind

A clean theme built with Tailwind CSS. Features a sticky top bar, collapsible sidebar navigation, automatic dark mode
with a Light / Dark / System toggle, an optional homepage hero, blog mode, per-page meta bar (author, date, edit link,
print button), customizable accent colors, and up to three Markdown footer columns. SVG images containing only
black/white/transparent colors are automatically inverted in dark mode. Ships four readymades (handbook, website,
blog, open source docs) that set the theme up in one click.

→ See [`themes/rueckenwind/README.md`](themes/rueckenwind/README.md) for full documentation.

---

### `lucid` — Lucid

A calm, spacious product-page theme: a translucent sticky header, full-bleed sections that alternate between white
and light grey, large tightly tracked headlines, fully rounded buttons, rounded section tiles, and automatic dark
mode. Ships no font files — the system font stack lets each platform render its own interface typeface. SVG images
using only black, white and transparent are inverted in dark mode. Ships three readymades (product page,
documentation, journal) that set the theme up in one click. Plain CSS with custom properties, so there is no build
step.

→ See [`themes/lucid/README.md`](themes/lucid/README.md) for full documentation.

---

### `prism` — Prism

A vivid, developer-facing product theme: an angled gradient hero with the navigation floating over
it, a saturated indigo accent, deep navy bands, blue-tinted greys, tight corner radii, layered
shadows and terminal-style code blocks. Numbered section cards and an optional dark call-to-action
band on the homepage. Ships no font files, and automatic dark mode deepens the navy palette and inverts monochrome
SVG images. Ships three readymades (developer product, documentation, changelog) that set the theme up in one
click. Plain CSS with custom properties, so there is no build step.

→ See [`themes/prism/README.md`](themes/prism/README.md) for full documentation.

---

### `medium` — Medium

A long-form reading theme: a serif column at 21px on a generous line-height, held to a narrow measure, near-black on
white, with the interface kept quiet so the article carries the page. Byline with an estimated reading time counted
from the article itself, tag pills, and a post feed with small thumbnails. Ships no font files, inverts monochrome SVG
images in dark mode, and ships three readymades (publication, single-author blog, bare essays).

→ See [`themes/medium/README.md`](themes/medium/README.md) for full documentation.

---

### `atelier` — Atelier

An image-led theme for portfolios, photo essays and studio sites: a full-bleed opening picture with
the navigation floating over it, and a wall of every page that carries a hero image below — as a
masonry wall that keeps each proportion, or a strict grid cropped to one. Captions sit below the
picture or over it. A full-screen image viewer walks the pictures of an article with the arrow keys
and is reachable by keyboard. Three surfaces (white, warm paper, dark gallery wall). Ships no font
files, inverts monochrome SVG images in dark mode, and ships three readymades (portfolio, exhibition,
photo journal). Plain CSS with custom properties, so there is no build step.

→ See [`themes/atelier/README.md`](themes/atelier/README.md) for full documentation.

---

### `legible` — Legible

An accessibility-first theme: large type on a short measure, colours measured against the WCAG AAA
ratio rather than AA, 44px targets, a focus ring that is never removed, and no meaning carried by
colour alone. Readers get three controls of their own — text size, spacing and contrast, including a
maximum-contrast mode and the letter and word spacing named in WCAG 1.4.12 — remembered between
visits and applied before the page is painted, so a stored preference never flashes. Two skip links,
no motion, and no font files. Ships three readymades (accessible site, easy read, long reads). Plain
CSS with custom properties, so there is no build step.

→ See [`themes/legible/README.md`](themes/legible/README.md) for full documentation.

---

## Plugins

### `contactinbox` — Contact Inbox

Saves every submission in a private online inbox. Each form can also send
SMTP notifications without publishing the mailbox address. Administrators
can grant read or handling access by role per destination. Open messages
stay visible even after email delivery. Includes encrypted storage,
custom fields and privacy notices, optional local CAPTCHA, delivery health
checks and automatic retries with or without cron. English and German forms.

→ See [`plugins/contactinbox/README.md`](plugins/contactinbox/README.md) for setup and the retry worker.

---

### `syntax` — Syntax

Highlights fenced code with [Shiki](https://shiki.style), including JSONC and languages loaded on demand from bundled
GitHub Linguist grammars. Tokens use a light/dark colour pair (GitHub High Contrast by default). Which side shows
follows the system colour scheme (or a theme that keeps a dark code panel in light mode). Optional copy button, line
numbers and word wrap. Themes own the panel chrome; the plugin owns only the tokens. Replaces Typemill's stock Highlight
plugin when both would fight over the same blocks.

→ See [`plugins/syntax/README.md`](plugins/syntax/README.md) for full documentation.

---

### `htmldeveloper` — HTML Developer Mode

Lets you embed raw HTML, CSS, and JavaScript directly in Typemill content pages using fenced code blocks tagged
`` rawhtml ``. Useful for custom components, iframes, interactive widgets, or any markup that Markdown alone can't
express. Includes a CSP setting to whitelist external domains used by embedded content.

→ See [`plugins/htmldeveloper/README.md`](plugins/htmldeveloper/README.md) for full documentation.

---

### `gitupdate` — Git Update

Updates installed plugins and themes from the configured git repository; every commit is a release.
Also browses missing packages for explicit installation, pins packages to commits and removes inactive packages
with settings retained for reinstallation. Bulk updates stay installed-only; content, media and Typemill core stay intact.

→ See [`plugins/gitupdate/README.md`](plugins/gitupdate/README.md) for full documentation.

### `siteblocks` — Site Blocks

Native visual-editor forms for portable hero/CTA bands, columns, galleries,
slideshows, masonry and tagged page collections. The content library publishes
reusable blocks for linked insertion and shared footers across maintained themes.
Includes focal-point crops, accessible lightboxes and an optional public page-JSON endpoint.

→ See [`plugins/siteblocks/README.md`](plugins/siteblocks/README.md) for the block schema and theme contract.

### `designpanel` — Design Panel

Live desktop/mobile previews of maintained themes' native options and readymades:
colors, base text scale, hero copy, homepage presentation and footer settings.
Previews stay private to the editor's session until explicitly saved.

→ See [`plugins/designpanel/README.md`](plugins/designpanel/README.md) for setup and scope.

---

### `typemillupdate` — Typemill Update

Updates Typemill itself from the dashboard instead of replacing the `system` folder over FTP by hand, and updates
plugins listed in the Typemill directory. Downloads the official release archive from typemill.net, verifies it, and
replaces **only** the `system` folder — content, media, settings, data, and themes are never touched. Directory plugins
are replaced one folder at a time. The previous core is kept so it can be restored, and an environment panel says up
front whether the installation is able to update itself at all.

→ See [`plugins/typemillupdate/README.md`](plugins/typemillupdate/README.md) for full documentation.

---

### `readmemd` — Readme MD

Fills a page with a GitHub repository's readme, so the text is written once and lives where the code lives. A page names
`owner/name` in its **readme** meta tab and stays empty; the readme is fetched on the frontend, its relative links and
pictures are pointed back at the repository, and its markup is limited to what belongs in an article. Every fetched
readme is kept on disk and that copy carries the page whenever the forge is unreachable, rate-limits the site, or the
repository goes away. GitHub-style alerts, collapsible sections, equations and Mermaid diagrams render locally.

→ See [`plugins/readmemd/README.md`](plugins/readmemd/README.md) for full documentation.

---

### `files` — File Manager

Adds a **Files** page to the Typemill system settings where you can upload files of any type to `media/files/`, browse
all uploads, move or copy files and folders (including drag-and-drop), copy internal paths or full public URLs,
download files, export folders as ZIP, and delete them. Solves the problem of getting non-image files (PDFs, audio,
playlists, archives, etc.) onto the server without FTP access.

→ See [`plugins/files/README.md`](plugins/files/README.md) for full documentation.

---

### `sitefiles` — Site Files

Adds two public frontend routes for search-engine facing site files: `robots.txt` and `sitemap.xml`. The plugin
generates a simple `robots.txt` from the current site URL and exposes Typemill's cached sitemap at the conventional
root path `/sitemap.xml`.

→ See [`plugins/sitefiles/README.md`](plugins/sitefiles/README.md) for full documentation.

---

### `linkicons` — Link Icons

Automatically prepends (or appends) small service icons to matching links in rendered HTML. Supports GitHub, GitLab,
Docker Hub, Codeberg, RSS/Atom links, and Mastodon profile URLs. You can toggle each icon type and choose icon position
in plugin settings.

→ See [`plugins/linkicons/README.md`](plugins/linkicons/README.md) for full documentation.

---

### `linkbuttons` — Link Buttons

Renders markdown links wrapped in outer square brackets as styled buttons.  
Syntax: `[[Button text](https://example.com)]`

→ See [`plugins/linkbuttons/README.md`](plugins/linkbuttons/README.md) for full documentation.

---

### `versions` — Versions

Records a full version history for every content page. Each save, publish, unpublish,
and discard is stored. A **Versions** tab in the page editor lets you browse the history,
compare any two states in a side-by-side diff viewer (Mergely), restore older versions,
and save manually merged content as a new draft. Deleted pages and assets are held in a
recycle bin under **System → Versions** where they can be previewed, restored, or
permanently removed.

→ See [`plugins/versions/README.md`](plugins/versions/README.md) for full documentation.

---

### `preview` — Preview

Shared in-admin preview for files and recycle-bin entries. When active, **System → Files**
and **System → Versions** let you click a previewable row to open a modal with rendered
Markdown, syntax-highlighted text, or inline media (images, audio, video, PDF).

→ See [`plugins/preview/README.md`](plugins/preview/README.md) for full documentation.

---

## Installation

### Themes

1. Copy the theme folder into Typemill's `themes/` directory.
2. Log in to the Typemill admin area.
3. Go to **Themes** and activate the theme.

### Plugins

1. Copy the plugin folder into Typemill's `plugins/` directory.
2. Log in to the Typemill admin area.
3. Go to **Plugins** and activate the plugin.

## Frontend Maintenance

From a clean checkout, install the locked root and Syntax dependencies, then rebuild
the tracked Rückenwind CSS, Syntax JavaScript and Oniguruma WASM:

```bash
npm run setup:frontend
npm run build
```

Readme MD ships its own assets. To refresh those separately, run:

```bash
npm ci --prefix plugins/readmemd
npm run build --prefix plugins/readmemd
```

Useful commands:

- `npm run build:rueckenwind` rebuilds `themes/rueckenwind/css/theme.css`
- `npm run build:syntax` rebuilds the Syntax bundle and WASM
- `npm run watch:rueckenwind` rebuilds the theme stylesheet on changes
- `npm run update:mergely` refreshes `plugins/versions/js/mergely.min.js` from the installed npm package
- `npm run sync:frontend` runs both the theme build and the Mergely sync

## Testing

Local test tooling lives in this repository:

- `npm run test:setup` — start the Docker Typemill instance and provision the test admin account
- `npm run test:php` — run PHP unit tests inside Docker
- `npm run test:api` — run API integration tests (Vitest)
- `npm run test` — run local PHP unit tests and API tests
- `npm run test:browser` — run the browser suites serially against Docker Typemill

See the [testing guide](README_TESTING.md) for setup and coverage, and
[`Agents.md`](Agents.md) for Docker URLs, login details, and API authentication notes.

## License

Plugins and themes in this repository (except where noted otherwise) are licensed under the
[GNU General Public License v2.0](LICENSE).

Bundled third-party components keep their own licenses — for example, the Versions plugin
ships [Mergely](https://mergely.com) under LGPL.
