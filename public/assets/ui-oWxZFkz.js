export const one = (selector, root = document) => root.querySelector(selector);
export const all = (selector, root = document) => [...root.querySelectorAll(selector)];

export function node(tag, value = null, attributes = {}) {
    const item = document.createElement(tag);
    if (value !== null) item.textContent = value;
    for (const [key, val] of Object.entries(attributes)) {
        if (val !== null && val !== false) item.setAttribute(key, val === true ? '' : String(val));
    }
    return item;
}

export function button(text, command, id = null, classes = 'btn btn-outline-secondary btn-sm') {
    return node('button', text, { type: 'button', class: classes, 'data-command': command, 'data-id': id });
}

export function label(text, field) {
    const wrapper = node('label', text);
    wrapper.append(field);
    return wrapper;
}

export function input(name, options = {}) {
    return node('input', null, { name, class: 'form-control', ...options });
}

export function select(name, choices, value = '') {
    const field = node('select', null, { name, class: 'form-select' });
    for (const [key, text] of choices) field.append(node('option', text, { value: key }));
    field.value = String(value ?? '');
    return field;
}

export const formData = form => Object.fromEntries(new FormData(form));
export const splitParameters = value => String(value ?? '').split(/\r?\n/).map(line => line.trim()).filter(Boolean);
export const initial = name => [...String(name || '?')][0].toLocaleUpperCase('fr');

const countFormatter = new Intl.NumberFormat('fr-FR', {maximumFractionDigits: 1});
export const number = value => value === null || value === undefined ? '—' : countFormatter.format(Number(value));

export function date(value, options = {}) {
    if (!value) return '—';
    const parsed = new Date(String(value).replace(' ', 'T') + 'Z');
    if (!Number.isFinite(parsed.valueOf())) return '—';
    return new Intl.DateTimeFormat('fr-FR', {
        dateStyle: 'short', timeStyle: 'short', timeZone: document.body.dataset.timezone || 'Europe/Paris', ...options,
    }).format(parsed);
}

const states = {
    processed: ['Traité', 'success'], pending: ['En attente', 'pending'], processing: ['En cours', 'processing'],
    failed: ['Erreur', 'failed'], ignored: ['Ignoré', 'neutral'], received: ['Reçu', 'success'], sent: ['Envoyé', 'processing'],
    delivered: ['Distribué', 'success'], read: ['Lu', 'success'], sending: ['Envoi en cours', 'pending'],
    uncertain: ['Résultat incertain', 'pending'], active: ['Actif', 'success'], disabled: ['Désactivé', 'neutral'],
    success: ['Réussi', 'success'], error: ['Erreur', 'failed'], archived: ['Archivée', 'neutral'],
};

export function badge(value, label) {
    const [text, style] = states[value] ?? [value || '—', 'neutral'];
    return node('span', label ?? text, { class: 'status-badge status-' + style });
}

export const statusLabel = value => states[value]?.[0] ?? value;
export const direction = value => ({ inbound: 'Entrant', outbound: 'Sortant' })[value] ?? '—';

const eventLabels = {
    text: 'Texte', image: 'Image', document: 'Document', audio: 'Audio', video: 'Vidéo',
    contacts: 'Contacts', location: 'Localisation', interactive: 'Réponse interactive', button: 'Bouton',
    reaction: 'Réaction', sticker: 'Autocollant', template: 'Modèle', unknown: 'Inconnu',
};

export function eventName(value) {
    const [group, type] = String(value).split('.');
    if (group === 'message') return 'Message · ' + (eventLabels[type] ?? type);
    if (group === 'delivery') return 'Livraison · ' + statusLabel(type);
    if (group === 'field') return type.replaceAll('_', ' ');
    return eventLabels[group] ?? value;
}

export function row(...children) {
    const tr = node('tr');
    for (const child of children) {
        const td = node('td');
        td.append(child instanceof Node ? child : String(child ?? '—'));
        tr.append(td);
    }
    return tr;
}

export function emptyRow(columns, text) {
    const tr = node('tr');
    tr.append(node('td', text, { colspan: columns, class: 'table-empty' }));
    return tr;
}

export function actions(...items) {
    const bar = node('div', null, { class: 'table-actions' });
    bar.append(...items);
    return bar;
}

export function detailGrid(entries) {
    const list = node('dl', null, { class: 'detail-grid' });
    for (const [name, value] of entries) {
        const group = node('div');
        const detail = node('dd');
        detail.append(value instanceof Node ? value : String(value ?? '—'));
        group.append(node('dt', name), detail);
        list.append(group);
    }
    return list;
}

export async function api(url, { method = 'GET', body, signal, blob = false } = {}) {
    const headers = { 'X-Requested-With': 'XMLHttpRequest', Accept: blob ? 'text/csv' : 'application/json' };
    if (method !== 'GET') headers['X-CSRF-Token'] = one('meta[name="csrf-token"]')?.content ?? '';
    if (body && !(body instanceof FormData)) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(body);
    }
    const response = await fetch(url, { method, headers, body, signal, credentials: 'same-origin', cache: 'no-store' });
    if (blob && response.ok) return response.blob();
    const result = await response.json().catch(() => ({}));
    if (!response.ok) {
        const error = new Error(result.error || 'La demande a échoué (' + response.status + ').');
        error.status = response.status;
        error.data = result;
        error.correlation = result.correlation;
        error.uncertain = result.uncertain;
        throw error;
    }
    return result;
}

