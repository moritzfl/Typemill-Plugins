# Syntax

Highlights fenced code blocks with [Shiki](https://shiki.style) and paints the
tokens in a **light/dark colour pair**. Which side shows follows the system
colour scheme — no second stylesheet, no single-scheme trap.

Typemill's stock Highlight plugin loads one single-scheme stylesheet. Pick
light and dark mode is unreadable; pick dark and light mode is. Shiki's dual
theme output carries both palettes on every token as CSS variables, so one
build covers both.

## Install

1. Copy the `syntax` folder into your Typemill `plugins/` directory.
2. Activate **Syntax** under System → Plugins.
3. Deactivate the stock **Highlight** plugin if it is also installed — both
   would try to colour the same blocks.

The browser script is pre-built at `public/syntax.min.js`. To rebuild after
changing languages, pairs or the client:

```bash
cd plugins/syntax
npm install
npm run build
```

## Settings

| Setting | Default | Meaning |
|---------|---------|---------|
| Colour pair | GitHub High Contrast | Light + dark themes from the same family |
| Copy button | on | Control that copies the plain source |
| Line numbers | off | Gutter from Shiki's per-line spans |
| Word wrap | off | Break long lines instead of scrolling sideways |

### Colour pairs

Every option is a real light/dark pair — never a lone dark theme with no day
side. The default is GitHub High Contrast because a few tokens in GitHub's
regular prettylights sit under the WCAG AA floor on a light panel.

| Pair | Light | Dark | Character |
|------|-------|------|-----------|
| **GitHub High Contrast** | `github-light-high-contrast` | `github-dark-high-contrast` | Docs default; strongest contrast |
| **GitHub** | `github-light-default` | `github-dark-default` | Current github.com look |
| **One Light / One Dark Pro** | `one-light` | `one-dark-pro` | Atom / classic editor |
| **Catppuccin Latte / Mocha** | `catppuccin-latte` | `catppuccin-mocha` | Soft pastels |
| **Vitesse** | `vitesse-light` | `vitesse-dark` | Clean, Vue/Vite-adjacent |
| **Rosé Pine Dawn / Moon** | `rose-pine-dawn` | `rose-pine-moon` | Warm, muted |
| **Solarized** | `solarized-light` | `solarized-dark` | The classic |
| **Gruvbox** | `gruvbox-light-medium` | `gruvbox-dark-medium` | Retro earth tones |

Only these pairs are bundled. Adding another is a small change in
`src/client.js` plus a rebuild.

## How themes cooperate

The plugin colours **tokens only**. The surrounding panel (`pre` background,
padding, radius, border) stays with the theme.

Most themes need nothing else.

Themes whose code panel is **dark in both schemes** (terminal look, deep navy
block, …) should mark the document so the dark tokens stay on in light mode:

```html
<html data-code-tokens="dark">
```

or the same attribute on `<body>`. Class-based dark mode is also recognised
(`html.dark`). The reverse escape hatch is `data-code-tokens="light"`.

## Languages

GitHub Linguist supplies the fence names, aliases and TextMate grammars, including
embedded languages. Common languages such as JavaScript and JSONC are highlighted
directly by the main bundle. Other fences load their grammar packs from the
installed plugin; no CDN, GitHub request or token is needed. Unknown fences and
languages for which Linguist specifies no grammar stay plain.

The shipped catalog is generated from [Linguist v9.8.1](https://github.com/github-linguist/linguist/releases/tag/v9.8.1).
To update it, change the release and checksums in `scripts/update-grammars.mjs`,
then run `npm run update:grammars` and `npm run build`. Generation fails if a
language declares a grammar missing from the release archive.

## Why Shiki

- Dual themes are a first-class feature, not a CSS override fight.
- TextMate grammars (same family as VS Code) — more accurate than highlight.js
  for most languages.
- Common grammars use JavaScript regexes. Linguist grammars use a local Oniguruma
  WASM engine; when CSP blocks WASM, the JavaScript engine skips unsupported regex rules.
- Clear split: plugin owns tokens, theme owns the panel.

## License

Plugin code is GPL-2.0, same as the other plugins in this repository. Shiki is
MIT; bundled themes follow their upstream licenses.
