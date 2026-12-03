// Only loaded on pages with math or diagram markup. Source stays visible
// until a local renderer succeeds (also covers blocked scripts or invalid input).
(() => {
    const assets = new URL('../assets/', document.currentScript.src)
    const math = document.querySelectorAll('.readme-md :is(.readme-math, div.math)')
    if (math.length) {
        const script = document.createElement('script')
        script.src = new URL('katex.min.js', assets)
        script.onload = () => {
            for (const element of math) {
                const tex = element.classList.contains('math')
                    ? element.textContent.trim().slice(2, -2) : element.textContent
                const result = document.createElement('span')
                try {
                    window.katex.render(tex, result, {
                        output: 'mathml',
                        displayMode: element.tagName !== 'SPAN' || element.classList.contains('readme-math-display'),
                        trust: false,
                    })
                    element.replaceWith(result)
                } catch { /* Leave the author's source in place. */ }
            }
        }
        document.head.append(script)
    }

    for (const source of document.querySelectorAll('.readme-md pre.readme-mermaid')) {
        const frame = document.createElement('iframe')
        frame.className = 'readme-diagram'
        frame.title = 'Mermaid diagram'
        frame.setAttribute('sandbox', 'allow-scripts')
        frame.style.height = '0'
        frame.src = new URL('diagram.html', assets)
        const receive = event => {
            if (event.source !== frame.contentWindow) return
            if (event.data === 'ready') {
                frame.contentWindow.postMessage({ diagram: source.textContent }, '*')
            } else if (Number.isFinite(event.data?.height)) {
                frame.style.height = `${Math.max(1, Math.min(6000, event.data.height))}px`
                source.hidden = true
            } else if (event.data === 'error') {
                window.removeEventListener('message', receive)
                frame.remove()
            }
        }
        window.addEventListener('message', receive)
        source.after(frame)
    }
})()
