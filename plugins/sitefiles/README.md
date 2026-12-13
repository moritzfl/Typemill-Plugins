# Site Files — Typemill Plugin

A Typemill plugin that serves a public `robots.txt`, exposes the generated sitemap at `/sitemap.xml`, and adds
reliable social metadata plus `schema.org` output based on existing Typemill page metadata.

## Installation

See [Installation in the project README](../../README.md#installation).

## What It Does

The plugin registers two public frontend routes and augments frontend pages with SEO metadata:

| Feature        | Output                                                                 |
|----------------|------------------------------------------------------------------------|
| `/robots.txt`  | A plain-text robots file generated from the current site base URL      |
| `/sitemap.xml` | The Typemill sitemap XML served from the root path instead of `/cache` |
| Social tags    | Open Graph and Twitter-compatible tags for title, description, and image |
| `schema.org`   | JSON-LD for `WebSite`, publisher, breadcrumb, and page/article data    |

This is useful because Typemill itself generates the sitemap in `cache/sitemap.xml`, but many crawlers, tools, and
hosting setups expect the sitemap at `/sitemap.xml`.

The metadata layer reuses Typemill's existing page fields like `title`, `description`, `heroimage`, `heroimagealt`,
`manualdate`, and `author` instead of introducing a second set of page-level SEO inputs.

## Usage

Activate the plugin in **Plugins**. No further setup is required.

After activation, the following URLs should work immediately:

```text
https://yoursite.com/robots.txt
https://yoursite.com/sitemap.xml
```

On content pages, the plugin also emits:

- Open Graph title, description, URL, and image tags.
- Twitter-compatible title, description, card, and image tags.
- JSON-LD for the website, publisher, breadcrumbs, and either `WebPage`, `CollectionPage`, or `Article`.

Image selection follows this fallback order:

1. Current page `heroimage`
2. A suitable image from the next higher site section
3. First inline content image
4. Configured default share image
5. Homepage hero image or site logo

## Robots.txt Output

The generated `robots.txt` contains:

```text
User-agent: *
Allow: /
Disallow: /tm/

Sitemap: https://yoursite.com/sitemap.xml
```

`Disallow` paths come from the **Disallowed paths** plugin setting (one path per line). `/tm/` is the default. You can also paste lines in the form `Disallow: /private/` — the prefix is stripped automatically.

The sitemap URL is derived from Typemill's current `baseurl`, so it follows the active site domain automatically.

## Configuration

The plugin provides the following settings:

| Setting               | Purpose                                                                     |
|-----------------------|-----------------------------------------------------------------------------|
| `disallow_paths`      | Path prefixes for `Disallow` lines in `robots.txt` (one per line)           |
| `extra_rules`         | Additional raw lines after the Disallow rules (e.g. `Crawl-delay`)          |
| `site_description`    | Fallback site description for schema and social metadata                    |
| `default_share_image` | Global fallback image for social previews                                   |
| `publisher_type`      | Schema publisher type (`Organization` or `Person`)                          |
| `publisher_name`      | Optional override for the schema publisher name                             |
| `publisher_logo`      | Optional logo or portrait for the schema publisher                          |
| `same_as`             | One absolute URL per line for publisher profile links in `schema.org` data  |

Example `disallow_paths` value:

```text
/tm/
/private/
/api/
```

Example `extra_rules` value:

```text
Crawl-delay: 10
```

Each non-empty line in `extra_rules` is appended verbatim after the generated Disallow lines.

## Metadata Behavior

The plugin supplements Typemill's existing frontend metadata instead of replacing the content model:

- It reuses existing page `title` and `description`.
- It reuses `heroimage` and `heroimagealt` for social previews.
- It can use an image from the next higher site section when the page itself has none.
- It classifies pages inside `contains: posts` folders as `Article` in JSON-LD.
- It leaves 404 pages alone and only augments real content pages.

## Sitemap Behavior

The plugin does not replace Typemill's sitemap generator. Instead it:

1. Tries to read the existing sitemap from Typemill's cache folder.
2. If the sitemap file is missing, it triggers Typemill's own sitemap generation once.
3. Adds a `<lastmod>` element to each URL when the corresponding content files exist on disk.
4. Returns the enriched XML at `/sitemap.xml`.

`lastmod` uses the latest modification time of the published `.md` and `.yaml` files under `content/`, ignoring `.txt` drafts. The homepage uses its own index files and indexed content from its configured blog, Court news previews, Lucid featured projects or Prism selected cards. Dates use `YYYY-MM-DD` (UTC).

This keeps the sitemap URL list aligned with Typemill core while exposing crawler-friendly metadata at a standard public URL.

## Checking a live installation

1. Choose one HTTPS origin. Redirect the alternate `www` or bare host permanently
   at the web server or proxy, preserving paths and query strings. Rebuild Typemill's
   navigation and sitemap caches on the preferred host. Site Files normalizes known
   public URLs cached with the other alias, but the host redirect belongs to the server.
2. Set the site language and HTML language (`langattr`) to match the public content.
   Check for saved theme, footer and plugin labels that override translations.
3. Give each folder an explicit title and description. For pages that embed a
   README, describe what the project does in the page metadata. Check the browser
   title, heading, description and social preview while signed out.
4. Compare the canonical link, `og:url` and JSON-LD page URL with each URL in
   `/sitemap.xml`. Check a second page of posts separately: it should point to its
   own `/p/2` URL. An out-of-range page should use `noindex,follow`.

## Notes

- The plugin does not add new page-editing fields; it relies on Typemill core metadata and only adds global plugin settings where Typemill has no equivalent.
- Responses are served with a short public cache header (`max-age=300`).
- `Article` schema is inferred from Typemill structure: pages inside folders with `contains: posts` become `Article`; other pages stay `WebPage` or `CollectionPage`.
- The plugin supplements existing `<title>`, `<meta name="description">`, and canonical tags with social tags and structured data; it does not replace theme-defined head tags.
