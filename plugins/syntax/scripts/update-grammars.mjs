// Regenerate the shipped catalog from one matching Linguist release, not main.
import { execFileSync } from 'node:child_process'
import { createHash } from 'node:crypto'
import { mkdir, mkdtemp, readFile, readdir, rm, writeFile } from 'node:fs/promises'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { fileURLToPath } from 'node:url'
import { parse } from 'yaml'

const release = 'v9.8.1'
const upstream = 'https://github.com/github-linguist/linguist'
const output = fileURLToPath(new URL('../public/linguist/', import.meta.url))
const temporary = await mkdtemp(join(tmpdir(), 'syntax-linguist-'))

async function download(url, sha256) {
    const response = await fetch(url)
    if (!response.ok) throw new Error(`${url}: HTTP ${response.status}`)
    const bytes = Buffer.from(await response.arrayBuffer())
    if (sha256 && createHash('sha256').update(bytes).digest('hex') !== sha256) {
        throw new Error(`Checksum mismatch: ${url}`)
    }
    return bytes
}

// TextMate includes refer to a local rule (#rule), a whole scope, or scope#rule.
function dependencies(rule, scopes, found) {
    if (!rule || typeof rule !== 'object') return
    if (typeof rule.include === 'string') {
        const scope = rule.include.split('#')[0]
        if (scopes.has(scope)) found.add(scope)
    }
    for (const child of Object.values(rule)) dependencies(child, scopes, found)
}

try {
    const [archive, sourceArchive] = await Promise.all([
        download(`${upstream}/releases/download/${release}/linguist-grammars.tar.gz`, '1e36284d60147db866c9fde1cd21faba66905eaba65c3e04a9e0e1a21ed027dd'),
        download(`https://codeload.github.com/github-linguist/linguist/tar.gz/refs/tags/${release}`, '61c6c052d47c510e89883cf3007e3c8fe565d7a3c88b60eb0782d91024044ffd'),
    ])
    const archivePath = join(temporary, 'grammars.tgz')
    await writeFile(archivePath, archive)
    execFileSync('tar', ['-xzf', archivePath, '-C', temporary])
    const sourcePath = join(temporary, 'source.tgz')
    await writeFile(sourcePath, sourceArchive)
    const prefix = `linguist-${release.slice(1)}`
    execFileSync('tar', ['-xzf', sourcePath, '-C', temporary, ...[
        'lib/linguist/languages.yml', 'LICENSE', 'vendor/README.md', 'vendor/licenses/git_submodule',
    ].map(path => `${prefix}/${path}`)])
    const source = join(temporary, prefix)
    const directory = join(temporary, 'linguist-grammars')
    const files = (await readdir(directory)).filter(name => name.endsWith('.json')).sort()
    const scopes = new Set(files.map(file => file.slice(0, -5)))
    const aliases = Object.create(null)
    const languages = parse(await readFile(join(source, 'lib/linguist/languages.yml'), 'utf8'))
    for (const [name, language] of Object.entries(languages)) {
        const scope = language.tm_scope
        if (scope !== 'none' && !scopes.has(scope)) throw new Error(`Missing grammar: ${name} (${scope})`)
        for (const alias of [name.replace(/\s/g, '-'), ...(language.aliases || [])]) {
            aliases[alias.toLowerCase()] = scope
        }
    }

    await mkdir(output, { recursive: true })
    const grammars = Object.create(null)
    let pack = []
    let size = 0
    // Group small grammars to avoid shipping a thousand separate plugin files.
    async function flush() {
        if (!pack.length) return
        const json = JSON.stringify(pack)
        const id = createHash('sha256').update(json).digest('hex').slice(0, 16)
        for (const grammar of pack) grammars[grammar.scopeName].pack = id
        await writeFile(join(output, `${id}.json`), json)
        pack = []
        size = 0
    }
    for (const file of files) {
        const bytes = await readFile(join(directory, file))
        if (size + bytes.length > 256 * 1024) await flush()
        const grammar = JSON.parse(bytes)
        grammar.name = grammar.scopeName // Unique Shiki registration ID, including embedded grammars.
        const includes = new Set()
        dependencies(grammar, scopes, includes)
        includes.delete(grammar.scopeName)
        grammars[grammar.scopeName] = { includes: [...includes].sort() }
        pack.push(grammar)
        size += bytes.length
    }
    await flush()
    await writeFile(join(output, 'catalog.json'), JSON.stringify({ release, aliases, grammars }))
    await writeFile(join(output, 'LICENSE'), await readFile(join(source, 'LICENSE')))
    await writeFile(join(output, 'CREDITS.md'), await readFile(join(source, 'vendor/README.md')))
    const licenses = join(source, 'vendor/licenses/git_submodule')
    const notices = []
    for (const file of (await readdir(licenses)).sort()) {
        notices.push(await readFile(join(licenses, file), 'utf8'))
    }
    await writeFile(join(output, 'GRAMMAR-LICENSES.txt'), notices.join('\n'))
    const current = new Set(Object.values(grammars).map(grammar => `${grammar.pack}.json`))
    for (const name of await readdir(output)) {
        if (/^[0-9a-f]{16}\.json$/.test(name) && !current.has(name)) await rm(join(output, name))
    }
    console.log(`${release}: ${Object.keys(languages).length} languages, ${scopes.size} grammars, ${current.size} packs`)
} finally {
    await rm(temporary, { recursive: true, force: true })
}
