/** Real Typemill, two private destinations and an authenticated, local TLS relay. */
import assert from 'node:assert/strict'
import { execFile, execFileSync } from 'node:child_process'
import { randomBytes } from 'node:crypto'
import { copyFileSync, existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs'
import { createServer as tcpServer } from 'node:net'
import { join } from 'node:path'
import { createServer, createSecureContext, TLSSocket } from 'node:tls'
import { promisify } from 'node:util'
import puppeteer from 'puppeteer'

const root = process.env.TM_ROOT || '/var/www/html'
const base = process.env.TM_BASE_URL || 'http://127.0.0.1'
const settings = join(root, 'settings/settings.yaml')
const secrets = join(root, 'settings/secrets.yaml')
assert(!process.env.TYPEMILL_CONTACTINBOX_DIR, 'Run in the disposable Typemill test container with the default data directory')
const inbox = join(root, 'data/contactinbox')
assert(!process.env.TYPEMILL_CONTACTINBOX_KEY_FILE)
const keyFile = join(root, 'settings/.contactinbox.key')
const fixture = join(root, 'content/98-contact-fixture.md')
const meta = join(root, 'content/98-contact-fixture.yaml')
const ca = '/usr/local/share/ca-certificates/contactinbox-fixture.crt'
const username = 'inbox' + randomBytes(5).toString('hex')
const user = join(root, `settings/users/${username}.yaml`)
const delegate = username + 'staff'
const staffFile = join(root, `settings/users/${delegate}.yaml`)
const password = randomBytes(16).toString('hex')
const original = readFileSync(settings)
const originalSecrets = existsSync(secrets) ? readFileSync(secrets) : null
for (const path of [inbox, keyFile, fixture, meta, user, staffFile, ca]) assert(!existsSync(path), 'Fixture path already in use: ' + path)
const temp = mkdtempSync('/var/www/tests/contact-fixture-')
const php = (code, input) => execFileSync('php', ['-r', `require '${root}/system/vendor/autoload.php'; ${code}`], { input })
const sql = query => php(`(new PDO('sqlite:${inbox}/.inbox.sqlite'))->exec(stream_get_contents(STDIN));`, query)
const checkWorker = () => {
    try {
        return { status: 0, report: JSON.parse(execFileSync('php', [join(root, 'plugins/contactinbox/worker.php'), '--check'])) }
    } catch (error) {
        return { status: error.status, report: JSON.parse(error.stdout) }
    }
}
const clear = () => {
    for (const name of readdirSync(join(root, 'data/navigation'))) rmSync(join(root, 'data/navigation', name), { recursive: true, force: true })
}
const messages = [], errors = []
let browser, server, startTls, reject = false
let authenticated = 0

// Keep the full SMTP envelope as well as DATA: checking To alone would miss
// accidental extra recipients. Never talk to an external server.
function relay(socket, greet = true) {
    let buffer = '', body = null, auth = '', authorized = false
    const envelope = []
    const line = text => socket.write(text + '\r\n')
    socket.setEncoding('utf8')
    socket.on('error', () => {})
    if (greet) line('220 localhost')
    socket.on('data', chunk => {
        buffer += chunk
        while (buffer.includes('\r\n')) {
            const text = buffer.slice(0, buffer.indexOf('\r\n'))
            buffer = buffer.slice(text.length + 2)
            if (body !== null) {
                if (text !== '.') { body += text + '\r\n'; continue }
                messages.push({ body, envelope, reject })
                body = null
                line(reject ? '451 Temporary failure for private@example.org' : '250 OK')
            } else if (text.startsWith('EHLO ')) line('250-localhost\r\n250 AUTH LOGIN')
            else if (text === 'AUTH LOGIN') { auth = 'user'; line('334 VXNlcm5hbWU6') }
            else if (auth === 'user' && Buffer.from(text, 'base64').toString() === username) {
                auth = 'password'; line('334 UGFzc3dvcmQ6')
            } else if (auth === 'password' && Buffer.from(text, 'base64').toString() === password) {
                auth = ''; authorized = true; authenticated++; line('235 OK')
            } else if (text === 'QUIT') socket.end('221 Bye\r\n')
            else if (!authorized) line('535 Authentication required')
            else if (/^(MAIL FROM|RCPT TO):/.test(text)) { envelope.push(text); line('250 OK') }
            else if (text === 'DATA') { body = ''; line('354 OK') }
            else line('500 Unexpected command')
        }
    })
}

function configure(language, secure = 'ssl') {
    const config = { language, theme: 'court', pageaccess: false, access: false, mailsmtp: true, mailhost: '127.0.0.1',
        mailport: (secure === 'tls' ? startTls : server).address().port, mailsmtpsecure: secure, mailsmtpauth: true, mailusername: username,
        mailfrom: 'site@example.org', mailfromname: 'Fixture' }
    php(`use Symfony\\Component\\Yaml\\Yaml;
        $s = array_replace(Yaml::parseFile('${settings}'), json_decode(stream_get_contents(STDIN), true));
        $s['plugins']['contactinbox'] = ['active' => true];
        file_put_contents('${settings}', Yaml::dump($s, 12, 4));`, JSON.stringify(config))
}

function observe(page) {
    page.on('pageerror', error => errors.push(error.message))
    page.on('console', message => {
        const url = message.location().url
        if (message.type() === 'error' && !/favicon|contactinbox\/submit/.test(url)) errors.push(`${url}: ${message.text()}`)
    })
    page.setDefaultTimeout(15000)
}

try {
    execFileSync('openssl', ['req', '-x509', '-newkey', 'rsa:2048', '-nodes', '-keyout', temp + '/key', '-out', temp + '/cert',
        '-days', '1', '-subj', '/CN=localhost', '-addext', 'subjectAltName=IP:127.0.0.1'], { stdio: 'pipe' })
    const tls = { key: readFileSync(temp + '/key'), cert: readFileSync(temp + '/cert') }
    server = createServer(tls, relay)
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve))
    const hash = php('echo password_hash(stream_get_contents(STDIN), PASSWORD_DEFAULT);', password)
    writeFileSync(user, `username: ${username}\nemail: fixture@example.org\nuserrole: administrator\npassword: ${hash}\n`)
    writeFileSync(secrets, `mailpassword: '${password}'\n`)
    configure('en')
    writeFileSync(fixture, '# Contact\n\n[:contactinbox target="team":]\n\n[:contactinbox target="press":]\n\n[:contactinbox target="unknown":]\n')
    writeFileSync(meta, 'meta:\n    title: Contact\n    hide: true\n    noindex: true\n')
    clear()
    browser = await puppeteer.launch({ headless: true, args: ['--no-sandbox', '--disable-dev-shm-usage'],
        executablePath: process.env.PUPPETEER_EXECUTABLE_PATH || '/usr/bin/chromium' })
    const admin = await browser.newPage()
    observe(admin)
    await admin.goto(base + '/tm/login')
    await admin.type('[name=username]', username)
    await admin.type('[name=password]', password)
    await Promise.all([admin.waitForNavigation(), admin.click('[type=submit]')])
    assert(!admin.url().includes('/tm/login'))
    const open = async () => {
        await admin.goto(base + '/tm/contactinbox')
        await admin.waitForSelector('.ci-targets')
    }
    const click = async selector => {
        const done = admin.waitForResponse(res => res.url().includes('/contactinbox/state'))
        await admin.click(selector)
        await done
        await admin.waitForSelector('.ci[aria-busy=false]')
    }
    await open()
    for (const target of ['team', 'press']) {
        await admin.$eval('.ci-targets', node => { node.open = true })
        await admin.type('.ci [name=target]', target)
        await admin.click('.ci [name=notify]')
        await admin.type('.ci [name=recipient]', `private-${target}@example.org`)
        await click('.ci-targets .ci-primary')
        assert.match(await admin.$eval('.ci-targets', node => node.textContent), new RegExp(`target="${target}"`))
    }
    await admin.$eval('.ci-targets', node => { node.open = true })
    await click('.ci-target button')
    assert.match(await admin.$eval('.ci [role=alert]', node => node.textContent), /Test failed/)
    assert.equal(messages.length, 0, 'Untrusted certificate accepted')
    await admin.click('.ci-health summary')
    await click('.ci-health button')
    assert.match(await admin.$eval('.ci-health summary', el => el.innerText), /SMTP check retrying/)
    assert.equal(await admin.$eval('.ci-health', el => el.classList.contains('ci-warning')), false)
    await admin.$eval('.ci-health', node => { node.open = true })
    await click('.ci-health button')
    assert.match(await admin.$eval('.ci-health summary', el => el.innerText), /SMTP connection failed/)
    assert.equal(await admin.$eval('.ci-health', el => el.classList.contains('ci-warning')), true)
    assert.equal(authenticated, 0)
    copyFileSync(temp + '/cert', ca)
    execFileSync('update-ca-certificates', [], { stdio: 'pipe' })
    await click('.ci-target button')
    assert.match(await admin.$eval('.ci [role=status]', node => node.textContent), /Accepted by SMTP/)
    assert.match(await admin.$eval('.ci-health summary', el => el.innerText), /SMTP connected/)
    assert.equal(await admin.$('.ci-health.ci-warning'), null)
    assert.equal(messages.length, 1)
    console.log('ok: private destinations, TLS trust and authenticated test notification')

    const visitor = await (await browser.createBrowserContext()).newPage()
    observe(visitor)
    await visitor.setViewport({ width: 360, height: 800 })
    const visit = async () => {
        const page = await visitor.goto(base + '/contact-fixture')
        assert.match(page.headers()['cache-control'], /no-store/)
        assert.doesNotMatch(await page.text(), /private-(team|press)@|site@example\.org/)
        assert.equal((await visitor.$$('.ci-form')).length, 2)
        assert(await visitor.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
    }
    await visit()
    assert.equal(authenticated, 1, 'A successful send already verified SMTP')
    sql('UPDATE meta SET next_probe = 0')
    await visit()
    assert.equal(authenticated, 2, 'Expected exactly one test send and one automatic SMTP check')
    assert.equal(messages.length, 1)
    await open()
    assert.match(await admin.$eval('.ci-health', el => el.textContent), /SMTP connected/)
    assert.match(await admin.$eval('.ci-health', el => el.textContent), /Page visits run retries/)
    sql('UPDATE meta SET checked = 1, next_probe = 0')
    assert.equal(checkWorker().report.warning, false, 'A quiet day alone should never warn without cron')
    assert.equal(checkWorker().status, 1, 'The cron watchdog still requires a heartbeat')
    await open()
    await admin.waitForFunction(() => document.querySelector('.ci-health summary').innerText.includes('SMTP connected'))
    assert.equal(authenticated, 3, 'Opening the admin inbox should catch up without cron')
    assert.equal(await admin.$('.ci-health.ci-warning'), null)
    assert.doesNotMatch(await admin.$eval('#systemNavigation', node => node.textContent), /\(!\)/)
    await click('.ci header button')
    assert.equal(authenticated, 3, 'Refresh ignored the next probe deadline')
    // Some web servers change the working directory before running shutdown callbacks.
    sql('UPDATE meta SET next_probe = 0')
    await promisify(execFile)('php', ['-r', String.raw`
        error_reporting(E_ALL & ~E_DEPRECATED);
        require 'system/vendor/autoload.php';
        $container = new DI\Container();
        $container->set('urlinfo', ['route' => '/']);
        $container->set('settings', (new Typemill\Models\Settings())->getUserSettings());
        (new Plugins\contactinbox\contactinbox($container))->onPageReady(null);
        if (!chdir($argv[1])) { exit(1); }
    `, temp], { cwd: root })
    assert.equal(authenticated, 4, 'The shutdown check lost access to the configured login')
    assert.equal(messages.length, 1)
    console.log('ok: no-cron health monitoring, TLS failure and recovery without sending extra mail')
    assert.equal((await fetch(base + '/api/v1/contactinbox/state')).status, 401)
    const database = await fetch(base + '/data/contactinbox/.inbox.sqlite')
    assert([403, 404].includes(database.status))
    assert([403, 404].includes((await fetch(base + '/settings/.contactinbox.key')).status))
    const text = 'Grüße!\n<img src=x onerror=alert(1)>'
    const fill = async form => {
        await (await form.$('[name=user_name]')).type('Ada Test')
        await (await form.$('[name=user_email]')).type('visitor@example.org')
        await (await form.$('textarea')).type(text)
    }
    const post = overrides => visitor.evaluate(async overrides => {
        const form = document.querySelector('.ci-form')
        const body = new URLSearchParams(new FormData(form))
        for (const [key, value] of Object.entries(overrides)) body.set(key, value)
        const res = await fetch(form.action, { method: 'POST', body, headers: { Accept: 'application/json' } })
        return { status: res.status, ...await res.json() }
    }, overrides)
    const [team, press] = await visitor.$$('.ci-form')
    await fill(team)
    assert.equal((await post({ target: 'press' })).status, 403)
    assert.equal((await post({ token: '' })).status, 403)
    assert.equal((await post({ user_email: 'x@example.org\nBcc: other@example.org' })).status, 422)
    sql("CREATE TRIGGER broken BEFORE INSERT ON messages BEGIN SELECT RAISE(FAIL, 'disk error'); END;")
    await (await team.$('button')).click()
    await visitor.waitForFunction(() => document.querySelector('.ci-form [role=status]').textContent.includes('Could not save'))
    assert.equal(await team.$eval('textarea', node => node.value), text)
    sql('DROP TRIGGER broken')
    assert.equal(messages.length, 1)
    reject = true
    const saved = await post({ recipient: 'other@example.org' })
    assert.match(saved.reference, /^[0-9a-f]{24}$/)
    const bytes = readFileSync(join(inbox, '.inbox.sqlite'))
    for (const value of ['visitor@example.org', 'Ada Test', 'private-team@example.org', 'Grüße!']) assert(!bytes.includes(value))
    await (await team.$('button')).click()
    await visitor.waitForFunction(id => document.querySelector('.ci-form [role=status]').textContent.includes(id), {}, saved.reference)
    assert.equal(messages.length, 2, 'Retry after lost response delivered twice')
    await open()
    await admin.click('.ci-row summary')
    assert.equal(await admin.$eval('.ci-message', node => node.textContent), text)
    assert.equal(await admin.$('.ci-message img'), null)
    assert.match(await admin.$eval('.ci-row', node => node.textContent), /Pending/)
    assert.match(await admin.$eval('.ci-attention', node => node.innerText), /Needs attention \(1\)/)
    assert.match(await admin.$eval('#systemNavigation', node => node.textContent), /1 pending/)
    assert.match(await admin.$eval('.ci-health summary', el => el.innerText), /Failed notifications: 1/)
    reject = false
    sql('UPDATE messages SET due = 0')
    const worker = await promisify(execFile)('php', [join(root, 'plugins/contactinbox/worker.php')])
    assert.equal(worker.stdout + worker.stderr, '')
    const healthy = checkWorker()
    assert.equal(healthy.status, 0)
    assert.equal(healthy.report.scheduled, true)
    assert.equal(healthy.report.warning, false)
    assert.equal(healthy.report.pending, 0)
    assert.equal(healthy.report.connected, 1)
    sql(`UPDATE meta SET connected = 0, probe_failures = 1, checked = ${Math.floor(Date.now() / 1000)}`)
    const retrying = checkWorker()
    assert.equal(retrying.status, 0)
    assert.equal(retrying.report.connected, 0)
    assert.equal(retrying.report.failures, 1)
    assert.equal(retrying.report.retrying, true)
    assert.equal(retrying.report.warning, false)
    sql(`UPDATE meta SET connected = 0, probe_failures = 2, checked = ${Math.floor(Date.now() / 1000)}`)
    const failed = checkWorker()
    assert.equal(failed.status, 1)
    assert.equal(failed.report.connected, 0)
    assert.equal(failed.report.failures, 2)
    assert.equal(failed.report.retrying, false)
    assert.equal(failed.report.warning, true)
    sql('UPDATE meta SET next_probe = 0')
    await promisify(execFile)('php', [join(root, 'plugins/contactinbox/worker.php')])
    assert.equal(checkWorker().status, 0)
    await open()
    assert.match(await admin.$eval('.ci-row', node => node.textContent), /Accepted by SMTP/)
    assert.match(await admin.$eval('.ci-attention', node => node.innerText), /Needs attention \(1\)/)
    assert.equal(messages.length, 3)
    assert.deepEqual(messages[2].envelope, ['MAIL FROM:<site@example.org>', 'RCPT TO:<private-team@example.org>'])
    assert.match(messages[2].body, /Reply-To: visitor@example.org/)
    assert.match(messages[2].body, new RegExp(`Message-ID: <contact\\.${saved.reference}@example.org>`))
    assert(Buffer.from(messages[2].body.split('\r\n\r\n')[1], 'base64').toString().replaceAll('\r', '').includes(text))
    console.log('ok: validation, storage failure, duplicate submit, relay rejection, administrator recovery and CLI retry')

    await fill(press)
    await (await press.$('button')).click()
    await press.waitForSelector('fieldset', { hidden: true })
    assert.deepEqual(messages.at(-1).envelope, ['MAIL FROM:<site@example.org>', 'RCPT TO:<private-press@example.org>'])
    configure('de', '')
    await visit()
    const german = await visitor.$('.ci-form')
    assert.equal(await german.$eval('button', node => node.textContent), 'Nachricht senden')
    await fill(german)
    const held = await post({})
    assert.match(held.message, /gespeichert/)
    assert.equal(messages.length, 4, 'Plaintext SMTP must never be attempted')
    await admin.setViewport({ width: 390, height: 850 })
    await open()
    assert.equal(await admin.$eval('.ci h1', node => node.textContent), 'Kontaktpostfach')
    assert(await admin.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
    configure('de')
    await admin.click('.ci-row summary')
    await click('.ci-row .ci-primary')
    assert.equal(messages.length, 5)
    assert.match(await admin.$eval('.ci-row', node => node.textContent), /Vom SMTP-Server angenommen/)

    startTls = tcpServer(socket => {
        socket.write('220 localhost\r\n')
        socket.once('data', hello => {
            assert.match(hello.toString(), /^EHLO /)
            socket.write('250-localhost\r\n250 STARTTLS\r\n')
            socket.once('data', request => {
                assert.equal(request.toString(), 'STARTTLS\r\n')
                socket.write('220 Ready\r\n')
                relay(new TLSSocket(socket, { isServer: true, secureContext: createSecureContext(tls) }), false)
            })
        })
    })
    await new Promise(resolve => startTls.listen(0, '127.0.0.1', resolve))
    configure('en', 'tls')
    await visitor.setJavaScriptEnabled(false)
    await visit()
    const native = await visitor.$('.ci-form')
    await fill(native)
    reject = true
    const [receipt] = await Promise.all([visitor.waitForNavigation(), (await native.$('button')).click()])
    assert.match(await receipt.text(), /Your message was saved\. Reference: [0-9a-f]{24}/)
    assert.equal(messages.length, 6)
    reject = false
    sql('UPDATE messages SET due = 0 WHERE accepted IS NULL')
    await visit()
    assert.equal(messages.length, 7)
    assert.equal(messages[5].body.match(/Message-ID:.+/)[0], messages[6].body.match(/Message-ID:.+/)[0])
    console.log('ok: native form without JavaScript, STARTTLS, page-triggered retry with stable Message-ID')

    await visitor.setJavaScriptEnabled(true)
    await visit()
    await open()
    await admin.$eval('.ci-targets', el => { el.open = true })
    await admin.click('.ci-target:nth-of-type(2) button:nth-child(2)')
    await admin.click('.ci-fields summary')
    await admin.select('.ci-options [name=nameMode]', 'hidden')
    await admin.select('.ci-options [name=subjectMode]', 'required')
    await admin.type('.ci-options [name=subject]', 'Question about')
    await admin.type('.ci-options [name=notice]', 'Details <b>stay private</b>')
    await admin.type('.ci-options [name=policy]', '/privacy')
    await admin.type('.ci-options [name=consent]', 'I have read the notice')
    await admin.select('[name=challenge]', 'math')
    await admin.click('.ci-add')
    await admin.type('[name=extraLabel]', 'Club')
    await admin.click('[name=extraRequired]')
    await click('.ci-targets .ci-primary')
    assert.equal((await post({})).status, 403, 'A stale version of the form was accepted')
    await visit()
    const customized = await visitor.$('.ci-form')
    assert.equal(await customized.$('[name=user_name]'), null)
    assert.equal(await customized.$('small b'), null)
    assert.match(await customized.evaluate(node => node.textContent), /Question about/)
    assert.equal(await customized.$eval('small a', el => el.getAttribute('href')), '/privacy')
    const fields = { user_email: 'person@example.org', user_message: text, user_subject: 'Membership', user_extra_0: 'Club A' }
    const wrong = await post({ ...fields, user_consent: 'yes', user_challenge: 'wrong' })
    assert.equal(wrong.status, 422)
    assert.match(wrong.message, /spam protection/)
    const [, a, b] = (await customized.$eval('.ci-challenge', el => el.innerText)).match(/(\d+) \+ (\d+)/)
    fields.user_challenge = String(Number(a) + Number(b))
    assert.equal((await post(fields)).status, 422, 'Missing confirmation accepted')
    const custom = await post({ ...fields, user_consent: 'yes' })
    assert.equal(custom.status, 200)
    assert.match(Buffer.from(messages.at(-1).body.split('\r\n\r\n')[1], 'base64').toString(), /Club: Club A/)
    await open()
    await admin.click('.ci-row summary')
    assert.match(await admin.$eval('.ci-row', el => el.innerText), /I have read the notice/)
    assert.match(await admin.$eval('.ci-extra', el => el.innerText), /Club: Club A/)
    console.log('ok: per-form fields, safe notice, stale form rejection and required confirmation')

    await admin.$eval('.ci-targets', el => { el.open = true })
    await admin.click('.ci-target:nth-of-type(2) button:nth-child(2)')
    await admin.click('.ci-fields summary')
    await admin.select('[name=challenge]', 'image')
    await click('.ci-targets .ci-primary')
    await visit()
    assert(await visitor.$eval('.ci-challenge img', img => img.src.startsWith('data:image/') && img.naturalWidth === 210))
    for (let i = 0; i < 5; i++) {
        assert.equal((await post({ ...fields, user_consent: 'yes', user_challenge: 'wrong' })).status, 422)
    }
    assert.equal((await post({})).status, 403)
    console.log('ok: local text and image CAPTCHA, wrong-answer limits')

    const api = (page, endpoint, body) => page.evaluate(async (endpoint, body) => {
        const response = await fetch('/api/v1/contactinbox/' + endpoint, {
            method: body ? 'POST' : 'GET', body: JSON.stringify(body),
            headers: { 'X-Session-Auth': 'true', 'Content-Type': 'application/json', Accept: 'application/json' },
        })
        return { status: response.status, data: await response.json() }
    }, endpoint, body)
    const edit = async target => {
        await admin.$eval('.ci-targets', el => { el.open = true })
        await admin.$$eval('.ci-target', (rows, target) => rows.find(el => el.querySelector('code').textContent.includes(`"${target}"`))
            .querySelector('.ci-edit').click(), target)
        await admin.waitForFunction(target => document.querySelector('.ci [name=target]').value === target, {}, target)
    }
    const asRole = role => writeFileSync(staffFile,
        `username: ${delegate}\nemail: staff@example.org\nuserrole: ${role}\npassword: ${hash}\ndarkmode: true\n`)
    asRole('member')
    const staff = await (await browser.createBrowserContext()).newPage()
    staff.on('pageerror', e => errors.push(e.message))
    await staff.setViewport({ width: 360, height: 780 })
    await staff.goto(base + '/tm/login')
    await staff.type('[name=username]', delegate)
    await staff.type('[name=password]', password)
    await Promise.all([staff.waitForNavigation(), staff.click('[type=submit]')])
    assert(!staff.url().includes('/tm/login'))
    assert.equal((await api(staff, 'state')).status, 403)
    assert.equal((await staff.goto(base + '/tm/contactinbox')).status(), 403)
    await edit('press')
    await admin.click('.ci-access summary')
    await admin.select('[name=access-member]', 'read')
    await admin.select('[name=access-editor]', 'handle')
    await click('.ci-targets .ci-primary')
    await staff.goto(base + '/tm/account')
    await staff.waitForSelector('#systemNavigation a[href$="/tm/contactinbox"]')
    assert.match(await staff.$eval('#systemNavigation', el => el.textContent), /1 open/)
    await staff.click('#systemNavigation button')
    await Promise.all([staff.waitForNavigation(), staff.click('#systemNavigation a[href$="/tm/contactinbox"]')])
    await staff.waitForSelector('.ci-row')
    assert(await staff.evaluate(() => document.documentElement.scrollWidth <= innerWidth && !data.settings))
    const scoped = (await api(staff, 'state?pending=1&target=team')).data
    assert.deepEqual(scoped.rows.map(row => row.target), ['press'])
    assert.doesNotMatch(JSON.stringify(scoped), /private-|recipient|destinations|worker|health|attempts|smtp|team/i)
    const id = scoped.rows[0].id
    await staff.click('.ci-row summary')
    assert.equal(await staff.$('.ci-targets, .ci-health, .ci-row button'), null)
    assert.equal((await api(staff, 'mark', { id, handled: true })).status, 403)
    assert.equal((await api(staff, 'action', { action: 'delete', id })).status, 403)
    asRole('editor')
    assert.equal((await api(staff, 'mark', { id: saved.reference, handled: true })).status, 403)
    await staff.reload()
    await staff.waitForSelector('.ci-attention')
    await staff.click('.ci-attention')
    await staff.waitForSelector('.ci-attention[aria-pressed=true]')
    await staff.click('.ci-row summary')
    await staff.click('.ci-mark')
    await staff.waitForSelector('.ci-empty')
    assert.equal((await api(staff, 'state')).data.attention, 0)
    assert.doesNotMatch(await staff.$eval('#systemNavigation', node => node.textContent), /1 open/)
    const marked = (await api(admin, 'state')).data
    assert(marked.rows.find(row => row.id === id).handled)
    assert.equal(marked.attention, marked.rows.length - 1)
    assert.equal((await api(staff, 'mark', { id, handled: false })).status, 200)
    await edit('press')
    await admin.$eval('.ci-access', el => { el.open = true })
    await admin.select('[name=access-editor]', '')
    await click('.ci-targets .ci-primary')
    assert.equal((await api(staff, 'state')).status, 403)
    assert.equal((await api(staff, 'mark', { id, handled: true })).status, 403)
    await staff.goto(base + '/tm/account')
    await staff.waitForSelector('#systemNavigation a')
    assert.equal(await staff.$('#systemNavigation a[href$="/tm/contactinbox"]'), null)
    console.log('ok: real account navigation, exact role grants, shared handling, scoped counts, forbidden actions and revocation')

    await admin.$eval('.ci-targets', node => { node.open = true })
    await admin.type('.ci [name=target]', 'unknown')
    assert.equal(await admin.$('.ci [name=recipient]'), null)
    await click('.ci-targets .ci-primary')
    const authBefore = authenticated
    sql('UPDATE receipts SET source = NULL')
    const submitLocal = async message => {
        await visitor.goto(base + '/contact-fixture')
        const forms = await visitor.$$('.ci-form')
        assert.equal(forms.length, 3)
        await fill(forms[2])
        await (await forms[2].$('textarea')).type(message)
        await (await forms[2].$('button')).click()
        await visitor.waitForFunction(form => !form.querySelector('fieldset') || !form.querySelector('fieldset').disabled,
            { timeout: 35000 }, forms[2])
        assert.match(await forms[2].$eval('[role=status]', el => el.innerText), /Reference: [0-9a-f]{24}/)
    }
    await submitLocal('Local and SMTP side by side')
    await open()
    await admin.click('.ci-row summary')
    assert.match(await admin.$eval('.ci-message', el => el.textContent), /Local and SMTP/)
    assert.equal(await admin.$('.ci-row .ci-primary'), null)
    assert.equal((await api(admin, 'state')).data.pending, 0)
    for (const target of ['press', 'team']) {
        await edit(target)
        await admin.click('.ci [name=notify]')
        await click('.ci-targets .ci-primary')
    }
    sql('UPDATE meta SET next_probe = 0, connected = 0, checked = 1')
    await submitLocal('Inbox without mail')
    execFileSync('php', [join(root, 'plugins/contactinbox/worker.php')])
    const local = JSON.parse(execFileSync('php', [join(root, 'plugins/contactinbox/worker.php'), '--check']))
    assert.equal(local.enabled, false)
    assert.equal(local.warning, false)
    assert.equal(local.pending, 0)
    assert.equal(local.attention, 7)
    assert.equal(authenticated, authBefore, 'Unexpected SMTP activity for local messages or checks')
    configure('de', '')
    await open()
    assert.equal(await admin.$('.ci-health, .ci-warning'), null)
    assert.match(await admin.$eval('.ci-attention', el => el.innerText), /Offen \(7\)/)
    assert.match(await admin.$eval('#systemNavigation', el => el.textContent), /Kontaktpostfach \(7 offen\)/)
    await admin.click('.ci-targets summary')
    await admin.click('.ci-access summary')
    assert(await admin.evaluate(() => document.documentElement.scrollWidth <= innerWidth))
    assert.match(await admin.$eval('.ci-access', el => el.innerText), /Nur Administratoren/)
    assert.match(await admin.$eval('.ci-access', el => el.innerText), /Mitglied/)
    await admin.click('.ci-row summary')
    assert.match(await admin.$eval('.ci-row .ci-mark', el => el.innerText), /Als erledigt markieren/)
    await click('.ci-row .ci-mark')
    assert.match(await admin.$eval('.ci-attention', el => el.innerText), /Offen \(6\)/)
    assert.match(await admin.$eval('#systemNavigation', el => el.textContent), /Kontaktpostfach \(6 offen\)/)
    console.log('ok: inbox only, coexistence with SMTP, German status and no mail probes or warnings')

    writeFileSync(user, readFileSync(user, 'utf8').replace('userrole: administrator', 'userrole: manager'))
    assert.equal(await admin.evaluate(async () => (await fetch('/api/v1/contactinbox/state', { headers: { 'X-Session-Auth': 'true' } })).status), 403)
    assert.deepEqual(errors.filter(error => !/contactinbox\/state: .*403/.test(error)), [])
    console.log('ok: alias routing, German, mobile, manual retry, no implicit manager access')
} finally {
    await browser?.close()
    server?.close()
    startTls?.close()
    writeFileSync(settings, original)
    if (originalSecrets) writeFileSync(secrets, originalSecrets)
    else rmSync(secrets, { force: true })
    if (existsSync(ca)) {
        rmSync(ca)
        execFileSync('update-ca-certificates', ['--fresh'], { stdio: 'pipe' })
    }
    for (const path of [user, staffFile, fixture, meta, inbox, keyFile, temp]) {
        rmSync(path, { recursive: true, force: true, maxRetries: 5 })
    }
    clear()
}
