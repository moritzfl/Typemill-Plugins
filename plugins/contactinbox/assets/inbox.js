const app = Vue.createApp({
    template: contactTemplate,
    data: () => ({
        state: null, filter: 'all', error: '', notice: '', busy: false, checking: false, now: 0,
        draft: null, labels: { name: 'Name', email: 'Email', subject: 'Subject', message: 'Message', button: 'Submit button' },
    }),
    mounted() { this.refresh(); },
    methods: {
        t(text) { return this.$filters.translate(text); },
        date(seconds) { return new Date(seconds * 1000).toLocaleString(); },
        connection() {
            const health = this.state.health;
            if (!this.state.smtp) return this.t('Check SMTP settings');
            if (!health.checked) return this.t('SMTP not checked yet');
            if (health.connected === 0 && !health.retrying) return this.t('SMTP connection failed');
            if (health.stale) return this.t(health.scheduled ? 'SMTP check overdue' : 'SMTP check due');
            if (health.retrying) return this.t('SMTP check retrying');
            return this.t('SMTP connected');
        },
        async refresh() {
            await this.load();
            const state = this.state;
            if (this.checking || this.error || !state?.probeDue) return;
            // Let the admin use the inbox while SMTP responds. The server checks
            // the deadline and claims the probe even if several tabs open together.
            this.checking = true;
            try {
                await tmaxios.post('/api/v1/contactinbox/action', { action: 'probe', ifDue: true }, { timeout: 30000 });
                if (state === this.state && !this.busy) await this.load();
            } catch (error) {
                // A failed HTTP request says nothing about SMTP. Recheck access if the session changed.
                if ([401, 403].includes(error.response?.status) && state === this.state) await this.load();
            } finally { this.checking = false; }
        },
        changed(row) { return row.detached || this.state.destinations[row.target]?.recipient !== row.recipient; },
        delivery(row) {
            if (row.accepted) return this.t('Accepted by SMTP');
            if (row.locked_until > this.now) return this.t('Sending…');
            if (this.changed(row)) return this.t('On hold');
            if (row.error === 'configuration') return this.t('Check SMTP settings');
            if (row.error?.startsWith('smtp')) return this.t('Pending') + ' · ' + row.error.toUpperCase();
            return this.t('Pending');
        },
        accessLabel(access) {
            const roles = Object.keys(access).filter(role => access[role]).map(role => this.t(role));
            return roles.length ? this.t('Administrators') + ' + ' + roles.join(', ') : this.t('Administrators only');
        },
        edit(target = '', original = null) {
            this.draft = { target, original, notify: !!original?.recipient, recipient: original?.recipient || '',
                access: Object.fromEntries(this.state.roles.map(role => [role, original?.access[role] || ''])),
                form: structuredClone(Vue.toRaw(original?.form || this.state.defaults)) };
            if (target) this.$nextTick(() => this.$refs.notify.focus());
        },
        save() {
            const { target, original, notify, recipient, form, access } = this.draft;
            this.act({ action: 'save', target, original, recipient: notify ? recipient : '', form,
                access: Object.fromEntries(Object.entries(access).filter(([, value]) => value)) });
        },
        remove(target, original) {
            if (confirm(this.t('Remove this destination? Its forms will stop accepting messages. Pending emails will be canceled. Only administrators will retain access to its messages.') + '\n' + target)) {
                this.act({ action: 'remove', target, original });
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
        mark(row) {
            this.act({ action: 'mark', id: row.id, handled: !row.handled });
        },
        async load(page = this.state?.page || 1, filter = this.filter, action = null) {
            if (this.busy) return;
            this.busy = true;
            this.error = this.notice = '';
            try {
                if (action) {
                    const endpoint = action.action === 'mark' ? 'mark' : 'action';
                    const { data } = await tmaxios.post('/api/v1/contactinbox/' + endpoint, action, { timeout: 30000 });
                    if (data.error === 'conflict') this.error = this.t('Check the alias and email address. The entry may have changed.');
                    else if (data.error === 'form') this.error = this.t('Check the form settings. Privacy links must start with / or https://');
                    else if (data.error === 'retry') this.error = this.t('Notification still pending or already processed. Check the message status.');
                    else if (data.error) this.error = this.t('Test failed. Check SMTP settings.') + ' (' + data.error + ')';
                    else if (action.action === 'test') this.notice = this.t('Accepted by SMTP. Check the destination mailbox for the test.');
                    else if (action.action === 'mark') this.notice = this.t(action.handled ? 'Message marked handled.' : 'Message reopened.');
                    else if (['remove', 'save'].includes(action.action)) {
                        this.edit();
                        this.notice = this.t(action.action === 'save' ? 'Destination saved.' : 'Destination removed.');
                    }
                }
                this.state = (await tmaxios.get('/api/v1/contactinbox/state', {
                    params: { page, pending: Number(filter === 'pending'), attention: Number(filter === 'attention') }, timeout: 15000,
                })).data;
                if (!this.state.admin) this.draft = null;
                else if (!this.draft) this.edit();
                if (filter === 'pending' && !this.state.admin) filter = 'all';
                this.filter = filter;
                this.now = Math.floor(Date.now() / 1000);
                const menu = Vue.reactive(data.systemnavi).Contactinbox;
                if (menu) menu.title = this.state.menuTitle;
            } catch (error) {
                if ([401, 403].includes(error.response?.status)) {
                    this.state = this.draft = null;
                    this.error = this.t('Access denied or session expired. Reload the page.');
                    return;
                }
                this.error = error.response?.data?.error === 'storage'
                    ? this.t('Inbox unavailable. Check the encryption key, sodium, PDO SQLite and storage permissions.')
                    : this.t('Could not confirm the result. Refresh to check the inbox.');
            } finally { this.busy = false; }
        },
        act(action) { return this.load(this.state.page, this.filter, action); },
    },
});
