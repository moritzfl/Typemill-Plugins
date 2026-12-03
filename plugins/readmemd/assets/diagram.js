window.addEventListener('message', async event => {
    if (event.source !== parent || typeof event.data?.diagram !== 'string') return
    try {
        mermaid.initialize({ startOnLoad: false, securityLevel: 'strict', suppressErrorRendering: true })
        const { svg } = await mermaid.render('diagram', event.data.diagram)
        const main = document.querySelector('main')
        main.innerHTML = svg
        new ResizeObserver(() => {
            parent.postMessage({ height: Math.ceil(main.getBoundingClientRect().height) }, '*')
        }).observe(main)
    } catch {
        parent.postMessage('error', '*')
    }
}, { once: true })
parent.postMessage('ready', '*')
