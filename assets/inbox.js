import { api, badge, button, date, eventName, formData, initial, node, one, splitParameters, statusLabel } from './ui.js';

export class Inbox {
    constructor(workspace) {
        this.workspace = workspace;
        this.id = null;
        this.data = null;
        this.history = [];
        this.before = null;
        this.keys = new Map();
        this.known = new Map();
        this.openSequence = 0;
    }

    view(name) {
        one('[data-inbox]').dataset.view = name;
    }

    async refresh(params, quiet) {
        const length = this.workspace.sequence;
        const result = await api('/api/conversations?' + params);
        if (length !== this.workspace.sequence) return;
        this.workspace.pagination(result);
        const box = one('[data-conversation-list]');
        const selected = document.activeElement?.closest('[data-command="conversation"]')?.dataset.id;
        const rows = [];
        let newCount = 0;
        for (const item of result.rows) {
            const title = item.name || (item.phone ? '+' + item.phone : 'Contact WhatsApp');
            const control = node('button', null, { type: 'button', 'data-command': 'conversation', 'data-id': item.id,
                class: 'conversation-button', 'aria-current': Number(item.id) === this.id ? 'true' : null });
            const info = node('span', null, {class: 'conversation-content'});
            info.append(node('strong', title), node('small', item.body || (item.type ? eventName(item.type) : 'Aucun message')));
            control.append(node('span', initial(title), {class: 'contact-avatar'}), info);
            if (+item.unread) control.append(node('span', item.unread, {class: 'conversation-count', 'aria-label': item.unread + ' non lu(s)'}));
            if (quiet && this.known.size && +item.unread > (this.known.get(item.id) ?? 0)) newCount++;
            this.known.set(item.id, +item.unread);
            rows.push(control);
        }
        box.replaceChildren(...(rows.length ? rows : [node('p', 'Aucune conversation.', {class: 'empty-state'})]));
        if (selected) rows.find(item => item.dataset.id === selected)?.focus({ preventScroll: true });
        if (newCount) this.workspace.toast(newCount === 1 ? 'Nouveau message WhatsApp.' : 'Nouveaux messages WhatsApp.');
        if (this.id && quiet) await this.open(this.id, true);
    }

    async open(id, quiet = false) {
        const sequence = ++this.openSequence;
        if (!quiet) {
            this.id = id;
            this.history = [];
            this.before = null;
            this.data = null;
            one('[data-thread]').hidden = true;
            one('[data-inbox-empty]').hidden = false;
            one('[data-info]').hidden = true;
            one('[data-info-empty]').hidden = false;
            this.view('chat');
        }
        const result = await api('/api/conversations/' + id);
        if (sequence !== this.openSequence || id !== this.id) return;
        const isNew = this.data === null;
        this.data = result;
        this.before = this.history.length ? this.before : result.messages.before;
        const newMarkers = JSON.stringify(result.messages.rows.map(m => [m.id, m.status, m.error_code, m.body, m.order_alert_status]));
        if (isNew || this.marker !== newMarkers) {
            this.marker = newMarkers;
            this.renderMessages(isNew);
        }
        this.renderDetail(isNew);
        if (isNew) {
            for (const control of document.querySelectorAll('[data-command="conversation"]')) {
                if (+control.dataset.id === id) control.setAttribute('aria-current', 'true');
                else control.removeAttribute('aria-current');
            }
        }
    }

    renderDetail(isNew) {
        const { conversation: chat, notes, agents } = this.data;
        const contact = chat.contact_name || (chat.phone ? '+' + chat.phone : chat.wa_id);
        for (const key of ['thread', 'info']) {
            one('[data-' + key + '-name]').textContent = contact;
            one('[data-' + key + '-avatar]').textContent = initial(contact);
        }
        one('[data-info-phone]').textContent = chat.phone ? '+' + chat.phone : chat.wa_id;
        const open = chat.last_inbound_at && new Date(chat.last_inbound_at.replace(' ', 'T') + 'Z').valueOf() > Date.now() - 86400000;
        this.windowOpen = !!open;
        one('[data-thread-window]').replaceChildren(badge(open ? 'success' : 'pending', open ? 'Fenêtre de service ouverte' : 'Modèle approuvé requis'));
        const assistant = one('[data-command="conversation-assistant"]');
        const paused = chat.mode === 'human';
        assistant.hidden = !this.data.assistantEnabled;
        assistant.textContent = paused ? 'Réactiver' : 'Reprendre la main';
        one('[data-conversation-assistant]').replaceChildren(this.data.assistantEnabled
            ? badge(paused ? 'pending' : 'active', paused ? 'En pause' : 'Activé')
            : badge('disabled'));
        one('[data-command="read"]').disabled = !+chat.unread;
        one('[data-thread]').hidden = false;
        one('[data-inbox-empty]').hidden = true;
        one('[data-info]').hidden = false;
        one('[data-info-empty]').hidden = true;
        if (isNew || !one('[data-form="assignment"]').contains(document.activeElement)) {
            const choices = one('[data-assignees]');
            choices.replaceChildren(node('option', 'Non attribuée', {value: ''}), ...agents.map(actor => node('option', actor.name, {value: actor.id})));
            choices.value = chat.assignee_id ?? '';
            one('[data-form="assignment"] [name="status"]').value = chat.status;
        }
        const list = one('[data-notes]');
        list.replaceChildren(...notes.map(note => {
            const card = node('article', null, {class: 'note'});
            card.append(node('p', note.body), node('small', (note.author ?? 'Compte supprimé') + ' · ' + date(note.created_at)));
            return card;
        }));
        if (isNew) {
            const composer = one('[data-form="message"]');
            composer.reset();
            composer.elements.type.value = open ? 'text' : 'template';
            this.composer();
        }
    }

    composer() {
        const form = one('[data-form="message"]');
        const type = form.elements.type.value;
        const showTemplate = type === 'template';
        one('[data-template-fields]').hidden = !showTemplate;
        one('[data-file-field]').hidden = type !== 'media';
        one('[data-form="message"] [data-command="templates"]').hidden = !showTemplate;
        form.elements.template.required = showTemplate;
        form.elements.language.required = showTemplate;
        form.elements.file.required = type === 'media';
        form.elements.text.required = type === 'text';
        form.elements.text.hidden = showTemplate;
        form.elements.text.placeholder = type === 'media' ? 'Légende facultative…' : 'Écrivez votre message…';
        form.elements.text.maxLength = type === 'media' ? 1024 : 4096;
        one('[data-consent-field]').hidden = !showTemplate || this.windowOpen;
        form.elements.optInConfirmed.required = showTemplate && !this.windowOpen;
        form.querySelector('button[type="submit"]').disabled = !this.windowOpen && !showTemplate;
    }

    renderMessages(forceBottom = false, preserve = false) {
        const scroll = one('[data-thread-scroll]');
        const priorHeight = scroll.scrollHeight;
        const priorTop = scroll.scrollTop;
        const nearBottom = priorHeight - scroll.clientHeight - priorTop < 55;
        const items = new Map(this.history.map(message => [Number(message.id), message]));
        for (const message of this.data.messages.rows) items.set(Number(message.id), message);
        const container = one('[data-messages]');
        const current = new Map([...container.children].filter(element => element.dataset.messageId).map(element => [+element.dataset.messageId, element]));
        const expected = [...items.values()].sort((a, b) => a.id - b.id);
        const elements = expected.map(message => {
            const existing = current.get(Number(message.id));
            const signature = JSON.stringify(message);
            if (existing?.dataset.signature === signature) return existing;
            const bubble = this.bubble(message);
            bubble.dataset.messageId = message.id;
            bubble.dataset.signature = signature;
            return bubble;
        });
        if (!elements.length) elements.push(node('p', 'Aucun message dans cette conversation.', {class: 'empty-state'}));
        for (const [index, item] of elements.entries()) {
            if (container.children[index] !== item) container.insertBefore(item, container.children[index] ?? null);
        }
        while (container.children.length > elements.length) container.lastElementChild.remove();
        one('[data-command="older"]').hidden = this.before === null;
        if (preserve) scroll.scrollTop = priorTop + scroll.scrollHeight - priorHeight;
        else if (forceBottom || nearBottom) scroll.scrollTop = scroll.scrollHeight;
    }

    bubble(message) {
        const bubble = node('article', null, {class: 'message-bubble ' + message.direction});
        if (message.media) {
            const src = '/api/conversations/media/' + message.id;
            if (['image', 'sticker'].includes(message.type)) {
                const link = node('a', null, {href: src, target: '_blank', rel: 'noopener', 'aria-label': 'Ouvrir l’image'});
                link.append(node('img', null, {class: 'message-media', src, loading: 'lazy', alt: message.media.filename || 'Image WhatsApp'}));
                bubble.append(link);
            } else if (['audio', 'video'].includes(message.type)) {
                bubble.append(node(message.type, null, {class: 'message-media', src, controls: true, preload: 'none'}));
            } else {
                bubble.append(node('a', message.media.filename || 'Télécharger la pièce jointe', {href: src, download: true}));
            }
        }
        const inboundVoice = message.type === 'audio' && message.direction === 'inbound';
        if (inboundVoice && message.body) {
            bubble.append(node('small', 'Transcription', {class: 'd-block muted'}));
        }
        if (message.body || !message.media) bubble.append(node('p', message.body || eventName(message.type)));
        const footer = node('footer', date(message.created_at));
        if (message.direction === 'outbound') footer.append(badge(message.status));
        if (inboundVoice && message.error_code === 'transcription_failed') {
            footer.append(badge('error', 'Transcription indisponible'));
        }
        if (message.order_alert_status) {
            const sent = message.order_alert_status === 'sent';
            footer.append(badge(sent ? 'success' : 'pending', sent ? 'Équipe informée par e-mail' : 'Envoi du mail à confirmer'));
        }
        if (message.error_code) footer.title = 'Code de traitement ' + message.error_code;
        bubble.append(footer);
        return bubble;
    }

    async older() {
        if (this.before === null || !this.id) return;
        const id = this.id;
        const result = await api('/api/conversations/' + id + '?before=' + this.before);
        if (id !== this.id) return;
        this.history = [...result.messages.rows, ...this.history];
        this.before = result.messages.before;
        this.renderMessages(false, true);
    }

    async read() {
        const last = this.data?.messages.rows.at(-1)?.id;
        if (last) await api('/api/conversations/' + this.id + '/read', {method: 'POST', body: {through: Number(last)}});
    }

    async toggleAssistant() {
        const id = this.id;
        const paused = this.data.conversation.mode !== 'human';
        const control = one('[data-command="conversation-assistant"]');
        control.disabled = true;
        try {
            await api('/api/conversations/' + id + '/assistant', {method: 'PUT', body: {paused}});
            if (id === this.id) await this.open(id, true);
            this.workspace.toast(paused ? 'Vous avez repris la main.' : 'Agent IA réactivé pour la conversation.');
        } finally {
            control.disabled = false;
        }
    }

    async submit(form) {
        const id = this.id;
        const data = formData(form);
        if (form.dataset.form === 'assignment') {
            await api('/api/conversations/' + id, {method: 'PATCH', body: {status: data.status, assignee: data.assignee ? +data.assignee : null}});
            this.workspace.toast('Conversation mise à jour.');
        } else if (form.dataset.form === 'note') {
            await api('/api/conversations/' + id + '/notes', {method: 'POST', body: {body: data.body}});
            form.reset();
            this.workspace.toast('Note ajoutée.');
        } else {
            const signature = JSON.stringify([data.type, data.text, data.template, data.language, data.parameters, data.optInConfirmed, data.file?.name, data.file?.size, data.file?.lastModified]);
            const reservation = this.keys.get(id);
            const key = reservation?.signature === signature ? reservation.key : crypto.randomUUID();
            this.keys.set(id, { signature, key });
            const request = data.type === 'media'
                ? new FormData(form)
                : { key, type: data.type, text: data.type === 'text' ? data.text : '', template: data.template, language: data.language, parameters: splitParameters(data.parameters), optInConfirmed: data.optInConfirmed === 'on' };
            if (request instanceof FormData) {
                request.set('key', key);
                request.delete('parameters');
                request.delete('template');
                request.delete('language');
                request.delete('optInConfirmed');
            }
            let result;
            try {
                result = await api('/api/conversations/' + id + '/messages', {method: 'POST', body: request});
            } catch (error) {
                if (error.uncertain === false || error.status === 422) this.keys.delete(id);
                throw error;
            }
            if (result.status === 'failed') this.keys.delete(id);
            if (['sent', 'delivered', 'read'].includes(result.status)) {
                this.keys.delete(id);
                const type = form.elements.type.value;
                form.reset();
                form.elements.type.value = type;
                this.composer();
            }
            this.workspace.toast('Envoi · ' + statusLabel(result.status));
        }
        if (this.id === id) await this.open(id, true);
        await this.workspace.refresh(true);
    }
}

