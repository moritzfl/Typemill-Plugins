const app = Vue.createApp({
    template: contactTemplate,
    data: () => ({
        state: null, pending: false, error: '', notice: '', busy: false, now: 0,
        draft: null, labels: { name: 'Name', email: 'Email', subject: 'Subject', message: 'Message', button: 'Submit button' },
    }),
    mounted() { this.load(); },
    methods: {
        t(text) { return this.$filters.translate(text); },
        date(seconds) { return new Date(seconds * 1000).toLocaleString(); },
        connection() {
            const health = this.state.health;
            if (!this.state.smtp) return this.t('Check SMTP settings');
            if (!health.checked) return this.t('SMTP not checked yet');
            if (health.stale) return this.t('SMTP check overdue');
            return this.t(health.connected ? 'SMTP connected' : 'SMTP connection failed');
        },
        changed(row) { return this.state.destinations[row.target]?.recipient !== row.recipient; },
        delivery(row) {
            if (row.accepted) return this.t('Accepted by SMTP');
            if (row.locked_until > this.now) return this.t('Sending…');
            if (this.changed(row)) return this.t('On hold');
            if (row.error === 'configuration') return this.t('Check SMTP settings');
            if (row.error?.startsWith('smtp')) return this.t('Pending') + ' · ' + row.error.toUpperCase();
            return this.t('Pending');
        },
        edit(target = '', recipient = '', original = null) {
            this.draft = { target, recipient, previous: recipient, original,
                form: structuredClone(Vue.toRaw(original || this.state.defaults)) };
            if (target) this.$refs.address.focus();
        },
        remove(target, previous, original) {
            if (confirm(this.t('Remove this destination? Its forms will stop accepting messages.') + '\n' + target)) {
                this.act({ action: 'remove', target, previous, original });
            }
        },
        discard(row) {
            if (confirm(this.t('Permanently delete this message and cancel any pending notification?') + '\n' + row.id)) {
                this.act({ action: 'delete', id: row.id });
            }
        },
        retry(row) {
            const recipient = this.state.destinations[row.target].recipient;
            if (this.changed(row) && !confirm(this.t('Send this message to the new recipient?') + '\n' + recipient)) return;
            this.act({ action: 'retry', id: row.id, recipient });
        },
        async load(page = this.state?.page || 1, pending = this.pending, action = null) {
            this.busy = true;
            this.error = this.notice = '';
            try {
                if (action) {
                    const { data } = await tmaxios.post('/api/v1/contactinbox/action', action, { timeout: 30000 });
                    if (data.error === 'conflict') this.error = this.t('Check the alias and email address. The entry may have changed.');
                    else if (data.error === 'form') this.error = this.t('Check the form settings. Privacy links must start with / or https://');
                    else if (data.error === 'retry') this.error = this.t('Notification still pending or already processed. Check the message status.');
                    else if (data.error) this.error = this.t('Test failed. Check SMTP settings.') + ' (' + data.error + ')';
                    else if (action.action === 'test') this.notice = this.t('Accepted by SMTP. Check the destination mailbox for the test.');
                    else if (['remove', 'save'].includes(action.action)) this.edit();
                }
                this.state = (await tmaxios.get('/api/v1/contactinbox/state', {
                    params: { page, pending: Number(pending) }, timeout: 15000,
                })).data;
                if (!this.draft) this.edit();
                this.pending = pending;
                this.now = Math.floor(Date.now() / 1000);
            } catch (error) {
                this.error = error.response?.data?.error === 'storage'
                    ? this.t('Inbox unavailable. Check the encryption key, sodium, PDO SQLite and storage permissions.')
                    : this.t('Could not confirm the result. Refresh to check the inbox.');
            } finally { this.busy = false; }
        },
        act(action) { return this.load(this.state.page, this.pending, action); },
    },
});
