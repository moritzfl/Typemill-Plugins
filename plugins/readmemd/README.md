# Readme MD — Typemill Plugin

Fills a page with a repository's readme, so the text is written once and lives where the code lives.
The repository stays the source of truth; the page follows it.

**GitHub is the forge it reads today.** The plugin is named after what it puts on a page rather than
after where it gets it, so Codeberg or GitLab can be added beside GitHub instead of around it. Only the
one class that speaks to a forge is named after GitHub.

## Installation

See [Installation in the project README](../../README.md#installation).

Activate **Readme MD**, then open any page in the editor and use the **readme** meta tab.

Coming from the older **GitHub Readme**? Pages keep working with their fields under the old tab, and
the stored copies are taken over from `data/githubreadme/` the first time a page is viewed. The plugin
settings are keyed by folder name, so copy `plugins.githubreadme` to `plugins.readmemd` in
`settings.yaml` (token, API address, freshness, link text) and activate **Readme MD**. Without that,
private-repository tokens and a GitHub Enterprise address fall back to the defaults. Disable the
old plugin after activating **Readme MD**. Keep the old data folder until every stored copy you
still need exists in `data/readmemd/`; each copy migrates on its own first use.

## Using it

Name the repository on the page and leave the page empty:

| Field | Meaning |
|-------|---------|
| **Repository** | `owner/name`, or the address from the browser — `https://github.com/owner/name`. Empty means the page behaves like any other. |
| **Branch** | Empty follows the repository's default branch. |
| **File** | Empty lets GitHub pick the readme, whatever it is called. Or name another file, such as `docs/usage.md`. |
| **This page's own content** | Replaced by the readme (default), before it, or after it. |
| **Opening heading** | Drop the readme's first heading, because the page already has a title. |
| **Link to the repository** | Above the readme (default), below it, or not at all. |

An address that carries a branch or a file works too — `github.com/owner/name/blob/main/docs/usage.md` —
and the two fields win over it when both are given.

## Fetching it now

The **readme** tab has a **Fetch the readme now** button. The stored copy is only checked now and then
— that is what keeps the page working when GitHub is unreachable — so a change you have just pushed
would otherwise wait for the freshness window to pass. The button ignores both that window and the
quiet minutes after a failure, and asks for the file unconditionally.

It reports what happened, and it cannot make things worse: a refresh that fails leaves the stored copy
exactly as it was, so a page that was complete stays complete. The button sends what the tab currently
holds, so you can check a repository you have typed but not saved yet.

Typemill's editor draws a meta tab with the Vue component named after it, and falls back to its own
generic form otherwise. The plugin registers `tab-readme`, which renders that same generic form inside
itself — so the fields are still drawn, validated and saved by Typemill, with only the button added.

## The link back to GitHub

A readme seldom links to its own repository — on github.com it is already there — so the plugin adds
the way back: **View on GitHub**, above the readme by default. Whether it appears, and at which end,
is set on the page, because it is the page that names a repository.

Its **wording** is the one part that lives in the plugin settings, because it reads the same
everywhere. It follows the site language. English and German ship with the plugin; another language is
another file beside `en.yaml`, with one line in it:

```yaml
READMEMD_VIEW_ON_GITHUB: "Voir sur GitHub"
```

Typemill loads a plugin's language files for the admin only, so the plugin reads them itself. The
**Link text** setting overrides the translation when you want your own words.

The link points at what the reader just read: the repository, the branch when one is named, or the
file when the page names a file.

## The page does not go empty

This is the part worth knowing. A fetched readme is written to `data/readmemd/` and that copy is
what the site serves whenever GitHub does not answer:

| Situation | What the reader gets |
|-----------|----------------------|
| Fetched within the freshness window | The stored copy, with no request to GitHub at all |
| Stored copy is older than that | A conditional request; unchanged means the stored copy is simply confirmed |
| GitHub unreachable, timing out, or refusing | **The stored copy**, however old |
| Rate limit reached (60 requests an hour without a token) | **The stored copy** |
| Repository renamed, made private, or deleted | **The stored copy** |
| None of the above and nothing stored yet | The page's own content, unchanged |

Nothing is ever deleted for being old. A readme fetched once keeps the page working for as long as the
site stands, and the only way to lose it is to delete the file.

After a failure GitHub is left alone for five minutes. Without that, a site being refused would spend
every single page view on a request that cannot succeed, and every visitor would wait for its timeout.

## Cost of a page view

A fresh stored copy (an hour by default) needs only a local file read. Once it is stale, a visit
checks the repository, branch and file using the stored ETag if available. Simultaneous visits can
start separate checks; a late failure or confirmation leaves a newer stored copy in place.

Requests are given five seconds. That is deliberately short: it happens while a visitor waits, and a
stored copy is a better answer than a slow one.

## Rate limits and private repositories

GitHub grants an unauthenticated server 60 requests an hour, shared by everything on that address.
With the default settings a site with a handful of readmes stays far below it.

A **token** is only needed to read a private repository, or to raise that allowance. A fine-grained
token with read access to contents is enough. It is stored in `settings.yaml` like every other plugin
setting, so it is only as protected as that file.

## What is done to the readme

The plugin caches **raw Markdown** and renders it locally with Parsedown. Task lists, the five
`[!NOTE]`-style alerts, Unicode emoji aliases, strikethrough, bare `www` links, heading permalinks,
and Markdown inside collapsible sections work without a forge-specific rendering service. Linked
images keep their destination; standalone screenshots link to the full-size image.

Equations use bundled KaTeX (native MathML); Mermaid fences use bundled Mermaid in a sandboxed
frame. These assets load only on pages that use them. Without JavaScript, or if rendering fails,
the source remains readable. External screenshots and badges still require their image hosts to
be allowed by the site's content security policy. To rebuild the bundled assets, run `npm ci`
and `npm run build` in `plugins/readmemd/`.

A readme is written to be read on github.com and is somebody else's HTML, so two things happen on the
way in:

- **Relative addresses are pointed back at GitHub.** Pictures come from `raw.githubusercontent.com`,
  which serves the file itself; links go to the file's page on `github.com`, which is where a reader of
  a readme expects to land. Anchors are left alone.
- **The markup is walked and limited.** Scripts, styles, frames, objects, forms, event handlers,
  inline `style` attributes and `javascript:`/`data:` addresses are removed. The badges, centred logos
  and `<details>` blocks that readmes are full of are kept, because that is what a readme looks like.
  Switching **Raw HTML** off restricts markup to basic formatting and native collapsible sections.

Markup that cannot be parsed is not rendered at all.

**A readme keeps its own shape.** A theme styles an article — pictures are photographs, one to a line
and as wide as the column; table cells read from the left — and a readme is not written like that. So
its pictures are put back to their natural size and stay in a row, and alignment written onto a cell,
a table or a paragraph is honoured. Markdown writes a column's `|:-:|` as a `style` attribute, which
is stripped; the alignment is carried over to an `align` attribute so it survives. Tables get the
`.tm-table` wrapper that Typemill's own renderer gives them, which is what themes hang horizontal
scrolling off, so a wide table scrolls in its column instead of pushing the page sideways.

## Settings

| Setting | Default | Meaning |
|---------|---------|---------|
| Check GitHub at most every | 60 minutes | How long a stored readme counts as current |
| Give up after | 5 seconds | How long to wait for GitHub |
| GitHub token | empty | For private repositories, or a higher allowance |
| API address | `https://api.github.com` | Change only for GitHub Enterprise |
| Link text | empty | Empty follows the site language |
| Raw HTML | on | Keep the HTML a readme contains, sanitised |

Nothing here is repeated on the page, and nothing on the page is repeated here. A setting belongs in
the plugin when it is about **this site's connection to GitHub** — the token, the address, how often to
ask, how long to wait, and how much of a readme's own HTML to trust. It belongs on the page when it is
about **that page** — which repository, which branch, which file, where the readme goes, and whether
the link is shown. The one thing that was in both places, the link's placement, is on the page now.

## API

| Method | Path | Purpose |
|--------|------|---------|
| `POST` | `/api/v1/readmemd/refresh` | Fetch a readme now for `repository`, with optional `branch` and `path`. What the button in the editor calls. |

Restricted to `content` / `update` — whoever may change what a page says may refetch what fills it.

## Limits

- The readme is rendered on the **frontend** only. The editor shows the page's own content, because
  that is what the page contains; what a visitor sees is the readme.
- Headings from the readme are not in Typemill's own content structure, so a theme's table of contents
  does not list them.
- A refresh is per page, from the editor. There is no "refresh everything" button; shorten the
  freshness window if a whole site needs to follow GitHub more closely.
- Why a stored copy is being served is written into the page source as an HTML comment and to the
  server log, not onto the page. On a public page a plugin can neither tell who is looking — Typemill
  starts a session only under `/tm`, `/api` and `/setup` — nor use its own translations, which are
  loaded for the admin only. A reader is not shown a message about a rate limit either way.
