for (const form of document.querySelectorAll('form.ci-form')) {
    form.addEventListener('submit', async event => {
        event.preventDefault();
        const fields = form.querySelector('fieldset');
        if (fields.disabled) return;
        const status = form.querySelector('[role=status]');
        const body = new URLSearchParams(new FormData(form));
        fields.disabled = true;
        status.textContent = form.dataset.busy;
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 30000);
        try {
            const response = await fetch(form.action, {
                method: 'POST', body, headers: { Accept: 'application/json' },
                mode: 'same-origin', redirect: 'error', signal: controller.signal,
            });
            const result = await response.json();
            if (response.ok && result.reference === body.get('token').split('.')[0] && result.message) {
                fields.remove();
                status.textContent = result.message;
            } else {
                status.textContent = !response.ok && result.message || form.dataset.failure;
            }
        } catch {
            status.textContent = form.dataset.failure;
        } finally {
            clearTimeout(timer);
            fields.disabled = false;
            status.focus();
        }
    });
}
