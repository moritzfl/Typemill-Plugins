import { createHighlighterCore } from 'shiki/core'
import { createJavaScriptRegexEngine } from 'shiki/engine/javascript'
import { createOnigurumaEngine } from 'shiki/engine/oniguruma'

// Resolve beside the shipped script, including on sites installed under a subpath.
const scriptUrl = document.currentScript.src

async function asset(path) {
    const response = await fetch(new URL(path, scriptUrl))
    if (!response.ok) throw new Error(`Syntax asset ${path}: HTTP ${response.status}`)
    return response
}

export function linguistLanguages(themes) {
    let catalog
    let highlighter
    const packs = new Map()

    async function init() {
        let engine
        try {
            const wasm = await asset('onig.wasm')
            engine = await createOnigurumaEngine(await wasm.arrayBuffer())
        } catch {
            // Strict CSP can disallow WebAssembly. Retain the rules that the JS
            // regex engine can translate rather than losing the whole grammar.
            engine = createJavaScriptRegexEngine({ forgiving: true })
        }
        return createHighlighterCore({ themes, langs: [], engine })
    }

    return {
        async resolve(flag) {
            catalog ??= asset('linguist/catalog.json').then(response => response.json())
            const { aliases, grammars } = await catalog
            const scope = Object.hasOwn(aliases, flag) && aliases[flag]
            if (!scope || scope === 'none') return null

            const needed = new Set()
            function visit(name) {
                if (needed.has(name)) return
                needed.add(name)
                for (const dependency of grammars[name].includes) visit(dependency)
            }
            visit(scope)
            const ids = new Set([...needed].map(name => grammars[name].pack))
            for (const id of ids) {
                if (!packs.has(id)) {
                    packs.set(id, asset(`linguist/${id}.json`).then(response => response.json()))
                }
            }
            highlighter ??= init()
            const [instance, ...chunks] = await Promise.all([highlighter, ...[...ids].map(id => packs.get(id))])
            if (!instance.getLoadedLanguages().includes(scope)) {
                await instance.loadLanguage(...chunks.flat().filter(grammar => needed.has(grammar.scopeName)))
            }
            return { highlighter: instance, lang: scope }
        },
        async dispose() {
            if (highlighter) (await highlighter).dispose()
        },
    }
}
