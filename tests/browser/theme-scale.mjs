/**
 * Every theme, against a post folder that kept growing.
 *
 * A club or a journal does not stay at three posts. Two faults only appear once
 * a folder is large, and both were present in five themes at two hundred:
 *
 *  - The folder page rendered every post. `/news/p/2` answered 200 and showed
 *    exactly the same list, because only the *homepage* blog mode paginated.
 *  - Every article became a link in the site menu, so the mobile drawer held
 *    over two hundred focus stops before the first line of content.
 *
 * Neither shows in a screenshot of a three-post fixture, so the folder is built
 * here at scale and each theme is held to the same contract.
 *
 * Run inside the Typemill Docker container:
 *   npm run test:browser
 */
import puppeteer from 'puppeteer'
import { execFileSync } from 'node:child_process'
import { existsSync, mkdirSync, readFileSync, readdirSync, rmSync, statSync, utimesSync, writeFileSync } from 'node:fs'
import { basename, join } from 'node:path'

const BASE_URL = process.env.TM_BASE_URL || 'http://127.0.0.1:8080'
const TM_ROOT = process.env.TM_ROOT || '/var/www/html'

const SETTINGS_FILE = join(TM_ROOT, 'settings', 'settings.yaml')
const NAV_CACHE = join(TM_ROOT, 'data', 'navigation')
const CONTENT_DIR = join(TM_ROOT, 'content')
const MEDIA_DIR = join(TM_ROOT, 'media', 'live')

const DIR = '95-scale-news'
const URL_PATH = '/scale-news'
const IMAGE_NAME = 'theme-scale-fixture.png'
const IMAGE_PATH = `media/live/${IMAGE_NAME}`
const POSTS = 200
const PAGE_SIZE = 12

const THEMES = ['atelier', 'court', 'legible', 'lucid', 'medium', 'prism', 'rueckenwind']

// What a pager may cost at two hundred posts: both ends, a window around the
// current page, and an ellipsis on either side.
const MAX_CONTROLS = 12

function assert(condition, message) {
    if (!condition) {
        throw new Error(message)
    }
}

function clearNavigationCache() {
    if (!existsSync(NAV_CACHE)) {
        return
    }
    for (const entry of readdirSync(NAV_CACHE)) {
        rmSync(join(NAV_CACHE, entry), { force: true, recursive: true })
    }
}

/** A 1x1 PNG, so Atelier's wall - which only shows pictures - has entries. */
function writeFixtureImage() {
    mkdirSync(MEDIA_DIR, { recursive: true })
    writeFileSync(
        join(MEDIA_DIR, IMAGE_NAME),
        Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==',
            'base64'
        )
    )
}

function writeFolder() {
    const folder = join(CONTENT_DIR, DIR)
    mkdirSync(folder, { recursive: true })
    writeFileSync(join(folder, 'index.md'), '# \n')
    writeFileSync(
        join(folder, 'index.yaml'),
        "meta:\n    navtitle: 'Scale news'\n    title: '   '\n    description: ''\n    contains: posts\n"
    )

    for (let i = 1; i <= POSTS; i++) {
        const number = String(i).padStart(3, '0')
        const name = `20260101-scale-post-${number}`
        writeFileSync(join(folder, `${name}.md`), `# Scale post ${number}\n\nBody ${number}.\n`)
        writeFileSync(
            join(folder, `${name}.yaml`),
            `meta:\n    title: 'Scale post ${number}'\n    description: 'Update ${number}.'\n`
                + (i % 5 ? `    heroimage: ${IMAGE_PATH}\n` : '') + "    manualdate: '2026-01-01'\n"
        )
    }

    clearNavigationCache()
}

function removeFixtures() {
    rmSync(join(CONTENT_DIR, DIR), { recursive: true, force: true })
    rmSync(join(MEDIA_DIR, IMAGE_NAME), { force: true })
    clearNavigationCache()
}

/** Point the site at one theme, with a known page size. */
function configure(theme, sitefiles = false, overrides = {}) {
    const options = { blog: false, blogpagesize: PAGE_SIZE, ...overrides }
    writeFileSync(SETTINGS_FILE, execFileSync('php', ['-r', `
        require '${TM_ROOT}/system/vendor/autoload.php';
        $settings = Symfony\\Component\\Yaml\\Yaml::parse(stream_get_contents(STDIN));
        $settings['plugins']['sitefiles']['active'] = ${sitefiles};
        $settings['theme'] = $argv[1];
        $settings['themes'][$argv[1]] = json_decode($argv[2], true, 512, JSON_THROW_ON_ERROR);
        echo Symfony\\Component\\Yaml\\Yaml::dump($settings, 12, 4);
    `, theme, JSON.stringify(options)], { input: readFileSync(SETTINGS_FILE) }))
    clearNavigationCache()
}

async function read(page, path) {
    const response = await page.goto(`${BASE_URL}${path}`, { waitUntil: 'domcontentloaded' })
    const status = response ? response.status() : 0

    const measured = await page.evaluate((urlPath) => {
        const main = document.querySelector('main') || document.body
        const chrome = Array.from(document.querySelectorAll('header, [data-nav], nav[aria-label]')).filter(
            (element) => !main.contains(element)
        )

        // Pager links live under the folder too - `/scale-news/p/2`, and the
        // previous/next pager of a folder page points at its first child - so
        // only links outside a <nav> count as posts on the page.
        const posts = new Set(
            Array.from(main.querySelectorAll(`a[href*="${urlPath}/"]`))
                .filter((a) => !a.closest('nav'))
                .map((a) => a.getAttribute('href'))
        )
        const menuPostLinks = chrome.reduce(
            (total, element) =>
                total
                + Array.from(element.querySelectorAll(`a[href*="${urlPath}/"]`)).filter(
                    (a) => !/\/p\/\d+$/.test(a.getAttribute('href') || '')
                ).length,
            0
        )
        const controls = main.querySelectorAll('a[href*="/p/"], [aria-current="page"]').length

        const graph = [...document.querySelectorAll('script[type="application/ld+json"]')]
            .flatMap(script => JSON.parse(script.textContent)['@graph'] || [])
        return {
            posts: [...posts], menuPostLinks, controls,
            canonical: document.querySelector('link[rel="canonical"]')?.href,
            social: [...document.querySelectorAll('[property="og:url"]')].map(node => node.content),
            schema: graph.find(node => node['@id']?.endsWith('#page'))?.url,
            robots: document.querySelector('meta[name=robots]')?.content,
            heading: main.querySelector('h1')?.textContent.trim(),
            title: document.title,
            socialTitle: document.querySelector('[property="og:title"]')?.content,
            description: document.querySelector('meta[name=description]')?.content,
        }
    }, URL_PATH)

    return { status, ...measured }
}

async function assertThemeScales(page, theme, pageSize) {
    configure(theme)
    await page.setViewport({ width: 1280, height: 900 })

    const first = await read(page, URL_PATH)
    assert(first.status === 200, `${theme}: ${URL_PATH} answered with HTTP ${first.status}`)
    assert(first.heading && first.title.startsWith(first.heading) && first.socialTitle === first.heading && first.description,
        `${theme}: blank metadata fallback failed ${JSON.stringify(first)}`)
    assert(
        first.posts.length === pageSize,
        `${theme}: the folder page rendered ${first.posts.length} posts of ${POSTS}, expected ${pageSize}`
    )
    assert(
        first.menuPostLinks === 0,
        `${theme}: the menu holds ${first.menuPostLinks} links to single posts`
    )
    assert(
        first.controls <= MAX_CONTROLS,
        `${theme}: the pager rendered ${first.controls} controls for ${POSTS} posts`
    )

    const second = await read(page, `${URL_PATH}/p/2`)
    const url = `${BASE_URL}${URL_PATH}/p/2`
    assert(second.canonical === url && second.social.length === 1 && second.social[0] === url && !second.robots,
        `${theme}: wrong pagination metadata ${JSON.stringify(second)}`)
    assert(second.status === 200, `${theme}: ${URL_PATH}/p/2 answered with HTTP ${second.status}`)
    assert(
        second.posts.length === pageSize,
        `${theme}: page two rendered ${second.posts.length} posts, expected ${pageSize}`
    )
    assert(
        !second.posts.some((href) => first.posts.includes(href)),
        `${theme}: page two repeats the posts of page one, so the pager moves nothing`
    )
    assert(
        second.controls <= MAX_CONTROLS,
        `${theme}: page two rendered ${second.controls} pager controls`
    )

    configure(theme, true)
    const seo = await read(page, `${URL_PATH}/p/2`)
    assert(seo.schema === url && seo.social[0] === url && seo.canonical === url, `${theme}: Site Files mismatch ${JSON.stringify(seo)}`)

    // A page beyond the end must not fall back to the whole folder.
    const beyond = await read(page, `${URL_PATH}/p/999`)
    const last = Math.ceil((theme === 'atelier' ? POSTS * 0.8 : POSTS) / pageSize)
    assert(beyond.robots === 'noindex,follow' && beyond.canonical === `${BASE_URL}${URL_PATH}/p/${last}`
        && beyond.social[0] === beyond.canonical && beyond.schema === beyond.canonical, `${theme}: invalid page metadata ${JSON.stringify(beyond)}`)
    assert(beyond.status === 200, `${theme}: ${URL_PATH}/p/999 answered with HTTP ${beyond.status}`)
    assert(
        beyond.posts.length <= pageSize,
        `${theme}: an out-of-range page rendered ${beyond.posts.length} posts`
    )

    return first.controls
}

async function assertDrawerStaysShort(page, theme) {
    configure(theme)
    await page.setViewport({ width: 390, height: 800 })
    await page.goto(`${BASE_URL}${URL_PATH}`, { waitUntil: 'domcontentloaded' })

    const stops = await page.evaluate(() => {
        const toggle = document.querySelector('[data-nav-toggle], [data-nav] button, header button')
        if (toggle) toggle.click()
        const nav = document.querySelector('[data-nav]') || document.querySelector('header')
        return nav ? nav.querySelectorAll('a[href], button:not([disabled])').length : 0
    })

    // The site's own pages, the brand, the toggle and a little slack - never a
    // stop per article.
    assert(stops < 40, `${theme}: the mobile menu holds ${stops} focus stops with ${POSTS} posts`)
    return stops
}

async function assertPublishedDates(page) {
    configure('lucid', true)
    await page.setCacheEnabled(false) // sitemap.xml advertises a five-minute cache lifetime
    const sitemap = join(TM_ROOT, 'cache/sitemap.xml')
    const original = existsSync(sitemap) ? readFileSync(sitemap) : null
    const home = ['index.md', 'index.yaml'].map(file => join(CONTENT_DIR, file))
    const times = home.map(file => statSync(file))
    const draft = join(CONTENT_DIR, DIR, 'index.txt')
    const dates = async () => {
        await page.goto(`${BASE_URL}/sitemap.xml`, { waitUntil: 'domcontentloaded' })
        return page.evaluate(() => Array.from(document.querySelectorAll('url'), node =>
            [node.querySelector('loc').textContent, node.querySelector('lastmod')?.textContent]))
    }
    try {
        const alternate = BASE_URL.replace('://', '://www.')
        writeFileSync(sitemap, `<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">
            <url><loc>${BASE_URL}/</loc></url><url><loc>${alternate}${URL_PATH}</loc></url></urlset>`)
        for (const file of home) utimesSync(file, new Date(), new Date('2024-01-02'))
        const before = await dates()
        assert(before[0]?.[1] === '2024-01-02' && before[1]?.[0] === BASE_URL + URL_PATH && before[1]?.[1],
            `Site Files: wrong public dates or alias ${JSON.stringify(before)}`)
        writeFileSync(draft, 'unpublished')
        utimesSync(draft, new Date(), new Date('2035-02-01'))
        clearNavigationCache()
        const after = await dates()
        assert(JSON.stringify(before) === JSON.stringify(after), 'A draft changed the sitemap')
        utimesSync(home[0], new Date(), new Date('2024-02-03'))
        assert((await dates())[0][1] === '2024-02-03', 'A homepage edit was missing from the sitemap')
        const featured = `${URL_PATH}/scale-post-001`
        utimesSync(join(CONTENT_DIR, DIR, '20260101-scale-post-001.md'), new Date(), new Date('2030-01-02'))
        for (const [theme, overrides] of [
            ['lucid', { featuredProjects: `${featured} | Web` }],
            ['prism', { cardPaths: featured }],
            ['medium', { blog: true, blogfolder: URL_PATH }],
        ]) {
            configure(theme, true, overrides)
            assert((await dates())[0][1] === '2030-01-02', `${theme}: published homepage dependency missing`)
        }
        configure('court', true, { blogfolder: URL_PATH, showNews: true })
        await page.goto(`${BASE_URL}/`, { waitUntil: 'domcontentloaded' })
        const news = await page.$$eval('.ct-home-news .ct-post__title a', links => links.map(link => link.pathname))
        assert(news.length === 3, 'Court: expected three news previews')
        const hidden = ['001', '002', '003', '004'].find(number => !news.includes(`${URL_PATH}/scale-post-${number}`))
        utimesSync(join(CONTENT_DIR, DIR, `20260101-${basename(news[0])}.md`), new Date(), new Date('2031-02-03'))
        utimesSync(join(CONTENT_DIR, DIR, `20260101-scale-post-${hidden}.md`), new Date(), new Date('2032-03-04'))
        assert((await dates())[0][1] === '2031-02-03', 'Court: homepage date must follow only visible news')
        configure('court', true, { blogfolder: URL_PATH, showNews: false })
        assert((await dates())[0][1] === '2024-02-03', 'Court: hidden news changed homepage date')
    } finally {
        home.forEach((file, i) => utimesSync(file, times[i].atime, times[i].mtime))
        rmSync(draft, { force: true })
        if (original) writeFileSync(sitemap, original)
        else rmSync(sitemap, { force: true })
    }
}

async function main() {
    if (!existsSync(SETTINGS_FILE)) {
        console.error(`settings.yaml not found at ${SETTINGS_FILE}; run npm run test:setup first`)
        process.exit(1)
    }

    const fixturePath = join(CONTENT_DIR, DIR)
    assert(!existsSync(fixturePath), `theme scale: fixture path already exists: ${fixturePath}`)

    const originalSettings = readFileSync(SETTINGS_FILE, 'utf8')
    const launchOptions = {
        headless: true,
        args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage'],
    }
    if (process.env.PUPPETEER_EXECUTABLE_PATH) {
        launchOptions.executablePath = process.env.PUPPETEER_EXECUTABLE_PATH
    }

    let browser = null

    try {
        writeFixtureImage()
        writeFolder()
        browser = await puppeteer.launch(launchOptions)
        const page = await browser.newPage()

        for (const name of THEMES) {
            const controls = await assertThemeScales(page, name, PAGE_SIZE)
            const stops = await assertDrawerStaysShort(page, name)
            console.log(`ok: theme scale (${name}, ${PAGE_SIZE} of ${POSTS} posts, ${controls} controls, ${stops} menu stops)`)
        }
        await assertPublishedDates(page)
        console.log('ok: Site Files public dates and canonical host')
    } finally {
        try {
            if (browser) await browser.close()
        } finally {
            writeFileSync(SETTINGS_FILE, originalSettings)
            removeFixtures()
        }
    }
}

main().catch((error) => {
    console.error(error.message || error)
    process.exit(1)
})
