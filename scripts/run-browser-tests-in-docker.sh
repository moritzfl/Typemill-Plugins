#!/bin/sh
set -eu

ROOT="$(CDPATH= cd -- "$(dirname "$0")/.." && pwd)"
COMPOSE_FILE="$ROOT/docker-compose.typemill.yml"

docker compose -f "$COMPOSE_FILE" exec -T typemill sh -ec '
    set -eu
    export DEBIAN_FRONTEND=noninteractive

    if ! command -v chromium >/dev/null 2>&1; then
        apt-get update -qq
        apt-get install -y -qq chromium >/dev/null
    fi

    NODE_VERSION=26.x
    if ! node --version 2>/dev/null | grep -q "^v${NODE_VERSION%.x}\."; then
        apt-get update -qq
        apt-get install -y -qq ca-certificates curl gnupg >/dev/null
        curl -fsSL "https://deb.nodesource.com/setup_${NODE_VERSION}" | bash -
        apt-get install -y -qq nodejs >/dev/null
    fi

    cd /var/www/tests/browser
    PUPPETEER_SKIP_DOWNLOAD=true npm ci --no-audit --no-fund

    # Verify the distro chromium actually runs: Debian bug #1141488 makes
    # chromium 150.0.7871.46 SIGTRAP on startup. Fall back to the Playwright
    # chromium build until a fixed Debian package lands.
    # NB: this whole block is single-quoted on the host - no apostrophes here.
    BROWSER="$(command -v chromium || command -v chromium-browser || true)"
    if [ -z "$BROWSER" ] || ! "$BROWSER" --headless --no-sandbox --disable-gpu --dump-dom about:blank >/dev/null 2>&1; then
        echo "Distro chromium unusable, installing Playwright chromium..."
        ./node_modules/.bin/playwright install chromium --no-shell >/dev/null
        BROWSER="$(node --input-type=module -e "import { chromium } from \"playwright\"; console.log(chromium.executablePath());")"
    fi
    export PUPPETEER_EXECUTABLE_PATH="$BROWSER"
    export TM_BASE_URL="${TM_BASE_URL:-http://127.0.0.1}"

    if [ ! -x "$PUPPETEER_EXECUTABLE_PATH" ]; then
        echo "Chromium executable not found" >&2
        exit 1
    fi

    node admin-pages.mjs
    node theme-prose.mjs
    node blog-homepage.mjs
    node theme-language.mjs
    node theme-navigation.mjs
    node rueckenwind-ux.mjs
    node theme-polish.mjs
    node theme-contrast.mjs
    node theme-scale.mjs
    node court-club.mjs
    node court-homepage.mjs
    node plugin-readmemd.mjs
    node contactinbox.mjs
    node site-builder.mjs
    node designpanel-ux.mjs
    node site-authoring-ux.mjs
    node siteblocks-library.mjs
    node gitupdate-packages.mjs
'
