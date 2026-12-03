import { actions, api, badge, button, date, detailGrid, direction, emptyRow, eventName, formData, initial, input, label, node, number, one, row, select } from './ui.js';

const columns = {
    app_events: 8, app_contacts: 5, app_admin: 5,
};
const endpoints = {
    app_events: '/api/events', app_contacts: '/api/contacts', app_admin: '/api/admin/users', app_logs: '/api/logs',
};
const empty = {
    app_events: 'Aucun événement pour ces filtres.', app_contacts: 'Aucun contact à afficher.',
    app_admin: 'Aucun compte à afficher.', app_logs: 'Aucune entrée enregistrée.',
};

export class ListPages {
    constructor(workspace) {
        this.workspace = workspace;
        this.page = workspace.page;
    }

    async refresh(params, signal) {
        const data = await api(endpoints[this.page] + '?' + params, {signal});
        this.rows = data.rows;
        this.workspace.pagination(data);
        let width = columns[this.page];
        if (this.page === 'app_events') {
            const field = one('[data-event-types]');
            const chosen = field.value;
            field.replaceChildren(node('option', 'Tous les types', {value: ''}), ...data.types.map(type => node('option', eventName(type), {value: type})));
            field.value = chosen;
        } else if (this.page === 'app_logs') {
            this.audit = params.get('kind') === 'audit';
            const headings = this.audit ? ['Date', 'Collaborateur', 'Action', 'Ressource']
                : ['Date', 'Méthode', 'Endpoint', 'HTTP', 'Statut', 'Durée', 'Corrélation'];
            const tr = node('tr');
            tr.append(...headings.map(title => node('th', title, { scope: 'col' })));
            one('[data-table-head]').replaceChildren(tr);
            width = headings.length;
        }
        const body = one('[data-table]');
        const focused = document.activeElement?.closest('[data-command][data-id]');
        body.replaceChildren(...(data.rows.length ? data.rows.map(item => this.render(item)) : [emptyRow(width, empty[this.page])]));
        if (focused && !focused.isConnected) {
            [...body.querySelectorAll('[data-command][data-id]')].find(item => item.dataset.id === focused.dataset.id && item.dataset.command === focused.dataset.command)?.focus({ preventScroll: true });
        }
    }

    render(item) {
        switch (this.page) {
            case 'app_events': {
                const controls = [button('Détails', 'event', item.id)];
                if (this.workspace.admin && item.status === 'failed') controls.push(button('Retraiter', 'retry', item.id));
                return row(date(item.received_at), eventName(item.event_type), direction(item.direction),
                    node('span', item.external_id ? item.external_id.slice(0, 17) + (item.external_id.length > 17 ? '…' : '') : '#' + item.id,
                        {class: 'mono', title: item.external_id ?? null}),
                    badge(item.status), item.duration_ms === null ? '—' : number(item.duration_ms) + ' ms', item.attempts, actions(...controls));
            }
            case 'app_contacts': {
                const controls = [button('Modifier', 'edit-contact', item.id)];
                if (item.conversation_id) controls.unshift(node('a', 'Conversation', {class: 'btn btn-outline-secondary btn-sm', href: '/messagerie?conversation=' + item.conversation_id}));
                if (this.workspace.admin) controls.push(button('Effacer', 'erase-contact', item.id, 'btn btn-outline-danger btn-sm'));
                return row(this.contact(item.name || 'Contact WhatsApp'), item.phone ? '+' + item.phone : item.wa_id,
                    date(item.last_activity), date(item.created_at), actions(...controls));
            }
            case 'app_admin':
                return row(this.contact(item.name, item.email), item.role === 'ROLE_ADMIN' ? 'Administrateur' : 'Collaborateur',
                    badge(+item.active ? 'active' : 'disabled'), date(item.last_login_at), button('Modifier', 'edit-user', item.id));
            default:
                return this.audit ? row(date(item.created_at), item.actor || 'Système', item.action, item.resource)
                    : row(date(item.created_at), item.method, item.endpoint, +item.http_code || '—', badge(item.status),
                        number(item.duration_ms) + ' ms', node('code', item.correlation, {class: 'mono'}));
        }
    }

    contact(name, extra = null) {
        const box = node('div', null, {class: 'table-contact'});
        const text = node('div');
        text.append(node('strong', name));
        if (extra) text.append(node('small', extra));
        box.append(node('span', initial(name), {class: 'contact-avatar'}), text);
        return box;
    }

    async event(id) {
        const holder = this.workspace.dialog('Détail de l’événement', node('div', null, {class: 'skeleton-line'}));
        const result = await api('/api/events/' + id);
        if (!holder.isConnected) return;
        const grid = detailGrid([
            ['Identifiant', result.external_id ?? '#' + result.id], ['Type', eventName(result.event_type)],
            ['Direction', direction(result.direction)], ['Statut', result.status && badge(result.status).textContent],
            ['Reçu le', date(result.received_at)], ['Traité le', date(result.processed_at)],
            ['Durée', result.duration_ms === null ? '—' : number(result.duration_ms) + ' ms'],
            ['Corrélation', result.correlation], ['Erreur', result.error], ['Tentatives', result.attempts],
        ]);
        const history = node('ul', null, {class: 'mt-2 mb-3'});
        for (const attempt of result.history) {
            const li = node('li', '#' + attempt.attempt + ' · ' + date(attempt.started_at) + ' ');
            li.append(badge(attempt.status));
            if (attempt.duration_ms !== null) li.append(' · ' + number(attempt.duration_ms) + ' ms');
            if (attempt.error) li.append(' · ' + attempt.error);
            history.append(li);
        }
        if (!result.history.length) history.append(node('li', 'Aucune tentative.'));
        holder.replaceWith(grid, node('h3', 'Historique des tentatives'), history, node('h3', 'Payload expurgé'),
            node('pre', JSON.stringify(result.payload, null, 2), {class: 'mt-2'}));
        if (this.workspace.admin && result.status === 'failed') one('[data-dialog-body]').append(button('Retraiter', 'retry', id, 'btn btn-primary'));
    }

    async export(params) {
        const file = await api('/api/events/export?' + params, {method: 'POST', blob: true});
        const link = node('a', null, {href: URL.createObjectURL(file), download: 'hopic-evenements.csv'});
        document.body.append(link);
        link.click();
        setTimeout(() => { URL.revokeObjectURL(link.href); link.remove(); }, 1000);
        this.workspace.toast('Export prêt. Jusqu’à 10 000 événements.');
    }

    contactForm(id = null) {
        const item = this.rows?.find(record => +record.id === id);
        const form = this.workspace.makeForm('contact', id);
        form.append(label('Nom du contact', input('name', {value: item?.name ?? '', maxlength: 190})));
        if (!id) form.append(label('Numéro international', input('phone', {type: 'tel', placeholder: '+33…', required: true, maxlength: 32})));
        form.append(node('button', id ? 'Enregistrer' : 'Créer le contact', {type: 'submit', class: 'btn btn-primary align-self-start'}));
        this.workspace.dialog(id ? 'Modifier le contact' : 'Nouveau contact', form);
    }

    erase(id) {
        const form = this.workspace.makeForm('erase', id);
        form.append(node('p', 'L’effacement supprime ce contact, sa conversation et les données associées conservées par Hopic.'));
        form.append(node('button', 'Effacer définitivement', {type: 'submit', class: 'btn btn-danger align-self-start'}));
        this.workspace.dialog('Effacer le contact', form);
    }

    user(id = null) {
        const item = this.rows?.find(record => +record.id === id);
        const form = this.workspace.makeForm('user', id);
        form.append(
            label('Nom', input('name', {value: item?.name ?? '', required: true, maxlength: 120})),
            label('Adresse e-mail', input('email', {type: 'email', value: item?.email ?? '', required: true, maxlength: 190})),
            label('Rôle', select('role', [['ROLE_AGENT', 'Collaborateur'], ['ROLE_ADMIN', 'Administrateur']], item?.role ?? 'ROLE_AGENT')),
            label('Mot de passe' + (id ? ' (laisser vide pour le conserver)' : ''), input('password', {
                type: 'password', minlength: 14, maxlength: 128, autocomplete: 'new-password', required: !id,
            })),
            label('Statut', select('active', [['1', 'Actif'], ['0', 'Désactivé']], id && !+item?.active ? '0' : '1')),
            node('button', 'Enregistrer le compte', {type: 'submit', class: 'btn btn-primary align-self-start'}),
        );
        this.workspace.dialog(id ? 'Modifier le compte' : 'Ajouter un compte', form);
    }

    async submit(form) {
        const id = form.dataset.id;
        const data = formData(form);
        let result;
        if (form.dataset.form === 'user') {
            result = await api('/api/admin/users' + (id ? '/' + id : ''), {method: id ? 'PATCH' : 'POST', body: {...data, active: data.active === '1'}});
        } else if (form.dataset.form === 'erase') {
            result = await api('/api/contacts/' + id, {method: 'DELETE'});
        } else {
            result = await api('/api/contacts' + (id ? '/' + id : ''), {method: id ? 'PATCH' : 'POST', body: data});
        }
        this.workspace.closeDialog();
        this.workspace.toast(result.message ?? 'Contact créé.');
        await this.workspace.refresh(true);
    }
}

