/**
 * Browser smoke test for admin plugin pages (Files + Recycle Bin).
 *
 * Run inside the Typemill Docker container:
 *   npm run test:browser
 */
import puppeteer from 'puppeteer'
import { createHash } from 'node:crypto'
import { chmodSync, existsSync, lstatSync, mkdtempSync, readFileSync, rmSync, symlinkSync, writeFileSync } from 'node:fs'
import { basename, join } from 'node:path'

const BASE_URL = process.env.TM_BASE_URL || 'http://127.0.0.1:8080'
const USERNAME = process.env.TM_USER || 'admin'
const PASSWORD = process.env.TM_PASSWORD || 'Test1234!'

const pages = [
    {
        name: 'Files',
        path: '/tm/files',
        readySelector: '.tm-files',
        contentSelector: '.tm-files-content',
    },
    {
        name: 'Recycle Bin',
        path: '/tm/versions',
        readySelector: '.tm-trash',
        contentSelector: '.tm-trash-content',
    },
]

function assert(condition, message) {
    if (!condition) {
        throw new Error(message)
    }
}

async function login(page) {
    await page.goto(`${BASE_URL}/tm/login`, { waitUntil: 'networkidle2' })

    await page.waitForSelector('input[name="username"]', { timeout: 15000 })
    await page.type('input[name="username"]', USERNAME, { delay: 10 })
    await page.type('input[name="password"]', PASSWORD, { delay: 10 })

    const honeyField = await page.$('input[name="personal-honey-mail"]')
    if (honeyField) {
        await honeyField.type('', { delay: 0 })
    }

    await Promise.all([
        page.waitForNavigation({ waitUntil: 'networkidle2' }),
        page.click('button[type="submit"], input[type="submit"]'),
    ])

    const url = page.url()
    assert(!url.includes('/tm/login'), `Login failed, still on login page: ${url}`)
}

async function assertPageLoads(page, spec) {
    const consoleErrors = []
    const pageErrors = []

    page.on('console', (message) => {
        if (message.type() === 'error') {
            // Append the source URL so failed resource loads can be filtered precisely.
            const location = message.location()?.url || ''
            consoleErrors.push(`${message.text()} ${location}`.trim())
        }
    })
    page.on('pageerror', (error) => {
        pageErrors.push(error.message)
    })

    await page.goto(`${BASE_URL}${spec.path}`, { waitUntil: 'networkidle2' })
    await page.waitForSelector(spec.readySelector, { timeout: 15000 })
    await page.waitForSelector(spec.contentSelector, { timeout: 15000 })

    // Wait for the spinner to go rather than sampling the moment the container
    // appears: the list is fetched, so how long it takes depends on how much
    // there is to show, and a full recycle bin took longer than the sample.
    const loadingVisible = await page
        .waitForFunction((selector) => {
            const root = document.querySelector(selector)
            if (!root) {
                return false
            }
            const loading = root.querySelector('.tm-files-loading, .tm-trash-loading')
            return !loading || loading.offsetParent === null
        }, { timeout: 15000 }, spec.contentSelector)
        .then(() => false)
        .catch(() => true)

    assert(!loadingVisible, `${spec.name} stayed in loading state`)

    const hasMountedContent = await page.evaluate((selector) => {
        const root = document.querySelector(selector)
        if (!root) {
            return false
        }

        return Boolean(
            root.querySelector('.tm-files-table, .tm-files-empty, .tm-trash-table, .tm-trash-empty')
        )
    }, spec.contentSelector)

    assert(hasMountedContent, `${spec.name} did not render list/empty content`)

    // Only favicon load failures are harmless; any other failed resource load
    // (e.g. a missing plugin JS/CSS asset) must fail the smoke test.
    const criticalErrors = [...pageErrors, ...consoleErrors].filter((entry) => {
        if (/DevTools/i.test(entry)) return false
        if (/Failed to load resource/i.test(entry) && /favicon/i.test(entry)) return false
        return true
    })

    assert(criticalErrors.length === 0, `${spec.name} console errors:\n${criticalErrors.join('\n')}`)
}

/**
 * Find a real content page to open in the editor.
 *
 * Discovered from the editor's own navigation rather than hardcoded, so the
 * test does not depend on which demo content the instance was seeded with.
 */
async function findFirstEditablePage(page) {
    await page.goto(`${BASE_URL}/tm/content/visual`, { waitUntil: 'networkidle2' })
    await page.waitForSelector('#publisher', { timeout: 15000 })

    return page.evaluate(() => {
        const isPageLink = (href) =>
            href
            && href.includes('/tm/content/')
            && !/\/tm\/content\/(visual|raw)\/?(\?.*)?$/.test(href)

        const link = Array.from(document.querySelectorAll('a[href]'))
            .map((anchor) => anchor.getAttribute('href'))
            .find(isPageLink)

        if (!link) {
            return null
        }

        return link.startsWith('http') ? new URL(link).pathname : link
    })
}

/**
 * The versions plugin replaces the core publisher's deleteArticle so deleted
 * pages are snapshotted into the recycle bin first. That override patches core
 * Vue internals, so it can break silently when core, Vue, or the Vue build
 * flavour changes - it already did once, in production Vue builds, where
 * app._instance is not assigned.
 *
 * The check is behavioural: tmaxios.delete is swapped for a spy that records
 * its arguments and returns a promise that never settles, so no request is ever
 * issued and no page is deleted.
 */
async function assertDeleteOverride(page, editorPath, label) {
    const consoleErrors = []
    const pageErrors = []
    const onConsole = (message) => {
        if (message.type() === 'error') {
            const location = message.location()?.url || ''
            consoleErrors.push(`${message.text()} ${location}`.trim())
        }
    }
    const onPageError = (error) => pageErrors.push(error.message)

    page.on('console', onConsole)
    page.on('pageerror', onPageError)

    try {
        await page.goto(`${BASE_URL}${editorPath}`, { waitUntil: 'networkidle2' })
        await page.waitForSelector('#publisher', { timeout: 15000 })

        // The override attaches on a timeout, so wait for it instead of sleeping.
        await page
            .waitForFunction(
                () => typeof publisher !== 'undefined'
                    && publisher
                    && publisher._versionsDeleteOverridden === true,
                { timeout: 10000 }
            )
            .catch(() => {
                throw new Error(`${label}: versions delete override was never attached`)
            })

        const result = await page.evaluate(() => {
            const instance = publisher._instance
                || (publisher._container && publisher._container._vnode
                    ? publisher._container._vnode.component
                    : null)

            if (!instance || !instance.ctx) {
                return { error: 'publisher instance could not be resolved' }
            }

            const deleteArticle = instance.ctx.deleteArticle
            if (typeof deleteArticle !== 'function') {
                return { error: 'deleteArticle is not a function' }
            }

            const originalDelete = tmaxios.delete
            const captured = []
            tmaxios.delete = function (url, config) {
                captured.push({ url: url, data: config && config.data ? config.data : null })
                return new Promise(function () {})
            }

            let threw = null
            try {
                deleteArticle.call(instance.proxy, false)
            } catch (error) {
                threw = String(error && error.message ? error.message : error)
            } finally {
                tmaxios.delete = originalDelete
            }

            return {
                threw: threw,
                calledUrl: captured.length ? captured[0].url : null,
                payloadKeys: captured.length && captured[0].data ? Object.keys(captured[0].data) : [],
            }
        })

        assert(!result.error, `${label}: ${result.error}`)
        assert(!result.threw, `${label}: deleteArticle threw: ${result.threw}`)
        assert(
            result.calledUrl === '/api/v1/versions/article',
            `${label}: deleteArticle called ${result.calledUrl}, expected /api/v1/versions/article`
        )
        assert(
            result.payloadKeys.includes('force_delete'),
            `${label}: delete payload lacks force_delete, so the snapshot-too-large `
                + `confirmation is unreachable (payload: ${result.payloadKeys.join(', ') || 'none'})`
        )

        const criticalErrors = [...pageErrors, ...consoleErrors].filter((entry) => {
            if (/DevTools/i.test(entry)) return false
            if (/Failed to load resource/i.test(entry) && /favicon/i.test(entry)) return false
            return true
        })

        assert(criticalErrors.length === 0, `${label} console errors:\n${criticalErrors.join('\n')}`)
    } finally {
        page.off('console', onConsole)
        page.off('pageerror', onPageError)
    }
}

/**
 * The core update page renders entirely from a plugin-supplied Vue template, so
 * a template or binding mistake would only show up in the browser.
 */
async function assertTypemillUpdatePage(page) {
    const consoleErrors = []
    const pageErrors = []
    const onConsole = (message) => {
        if (message.type() === 'error') {
            const location = message.location()?.url || ''
            consoleErrors.push(`${message.text()} ${location}`.trim())
        }
    }
    const onPageError = (error) => pageErrors.push(error.message)

    page.on('console', onConsole)
    page.on('pageerror', onPageError)

    try {
        await page.goto(`${BASE_URL}/tm/typemillupdate`, { waitUntil: 'networkidle2' })
        await page.waitForSelector('.tm-cu', { timeout: 15000 })

        // The status request also asks typemill.net for the current release, so
        // wait for the rendered result rather than a fixed delay.
        await page
            .waitForFunction(
                () => {
                    const value = document.querySelector('.tm-cu-version__value')
                    return Boolean(value && value.textContent.trim().length > 0)
                },
                { timeout: 30000 }
            )
            .catch(() => {
                throw new Error('Typemill Update: status never rendered')
            })

        const info = await page.evaluate(() => ({
            versions: Array.from(document.querySelectorAll('.tm-cu-version__value')).map((el) => el.textContent.trim()),
            checks: document.querySelectorAll('.tm-cu-check').length,
            uploadControl: Boolean(document.querySelector('input.tm-cu-file[type="file"]')),
            pluginsSection: Boolean(document.querySelector('.tm-cu-plugins')),
            unresolvedBindings: document.querySelector('.tm-cu').textContent.includes('{{'),
        }))

        assert(
            /^\d+\.\d+\.\d+$/.test(info.versions[0] || ''),
            `Typemill Update: installed version not rendered (got "${info.versions[0]}")`
        )
        assert(info.checks > 0, 'Typemill Update: no environment checks rendered')
        assert(info.uploadControl, 'Typemill Update: the archive upload control is missing')
        assert(info.pluginsSection, 'Typemill Update: the plugins section is missing')
        assert(!info.unresolvedBindings, 'Typemill Update: template left unrendered {{ }} bindings')

        const criticalErrors = [...pageErrors, ...consoleErrors].filter((entry) => {
            if (/DevTools/i.test(entry)) return false
            if (/Failed to load resource/i.test(entry) && /favicon/i.test(entry)) return false
            return true
        })

        assert(criticalErrors.length === 0, `Typemill Update console errors:\n${criticalErrors.join('\n')}`)
    } finally {
        page.off('console', onConsole)
        page.off('pageerror', onPageError)
    }
}

async function assertIncompleteBackupStopsDelete(page) {
    const root = process.env.TM_ROOT || '/var/www/html'
    const folder = mkdtempSync(join(root, 'media/files/trash-test-'))
    const name = basename(folder)
    const id = createHash('sha1').update(`asset|mediafiles|${name}`).digest('hex')
    const record = join(root, 'data/versions/assets', `${id}.json`)
    const snapshots = join(root, 'data/versions/snapshots', id)
    try {
        // A dangling link is unreadable even on Docker mounts that ignore chmod.
        chmodSync(folder, 0o777)
        writeFileSync(join(folder, 'a.txt'), 'readable')
        symlinkSync('missing.txt', join(folder, 'b.txt'))
        const status = await page.evaluate(async path => {
            const response = await fetch('/api/v1/files/entry', {
                method: 'DELETE', headers: { 'Content-Type': 'application/json', 'X-Session-Auth': 'true' },
                body: JSON.stringify({ path }),
            })
            return response.status
        }, name)
        assert(status === 500, `Incomplete snapshot: expected delete refusal, got HTTP ${status}`)
        assert(readFileSync(join(folder, 'a.txt'), 'utf8') === 'readable' && lstatSync(join(folder, 'b.txt')).isSymbolicLink(),
            'Incomplete snapshot allowed a partial delete')
        assert(!existsSync(record) && !existsSync(snapshots), 'Incomplete snapshot left a record or staged bytes')
    } finally {
        rmSync(folder, { recursive: true, force: true })
    }
}

async function main() {
    const launchOptions = {
        headless: true,
        args: ['--no-sandbox', '--disable-setuid-sandbox', '--disable-dev-shm-usage'],
    }

    if (process.env.PUPPETEER_EXECUTABLE_PATH) {
        launchOptions.executablePath = process.env.PUPPETEER_EXECUTABLE_PATH
    }

    const browser = await puppeteer.launch(launchOptions)

    try {
        const page = await browser.newPage()
        await login(page)

        for (const spec of pages) {
            await assertPageLoads(page, spec)
            console.log(`ok: ${spec.name}`)
        }

        await assertIncompleteBackupStopsDelete(page)
        console.log('ok: unreadable member prevents folder deletion')
        await assertTypemillUpdatePage(page)
        console.log('ok: Typemill Update')

        const editorPath = await findFirstEditablePage(page)
        assert(editorPath, 'Could not find a content page link in the editor navigation')

        for (const editor of ['visual', 'raw']) {
            const path = editorPath.replace(/\/tm\/content\/(visual|raw)\//, `/tm/content/${editor}/`)
            await assertDeleteOverride(page, path, `Editor delete override (${editor})`)
            console.log(`ok: Editor delete override (${editor})`)
        }
    } finally {
        await browser.close()
    }
}

main().catch((error) => {
    console.error(error.message || error)
    process.exit(1)
})
