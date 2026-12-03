import { api, badge, date, emptyRow, formData, node, one, row, splitParameters, statusLabel } from './ui.js';

export class Settings {
    constructor(workspace) {
        this.workspace = workspace;
        this.reservation = null;
    }

    async refresh(signal) {
        const result = await api('/api/settings/whatsapp', {signal});
        this.data = result;
        const problems = one('[data-problems]');
        problems.hidden = !result.problems.length;
        problems.replaceChildren(...result.problems.map(text => node('li', text)));
        for (const key of ['version', 'phoneId', 'businessId', 'lastEvent', 'lastTest']) {
            let value = result[key];
            if (key === 'lastEvent') value = date(value);
            if (key === 'lastTest') value = value ? (value.ok ? 'Réussi' : 'Échec') + ' · ' + date(value.date) : 'Aucun test';
            one('[data-setting="' + key + '"]').textContent = value || '—';
        }
        one('[data-callback]').value = result.callback ?? '';
        if (one('[data-refresh-setting]')) one('[data-refresh-setting]').value = result.refresh;
        one('[data-setting-errors]').replaceChildren(...(result.errors.length ? result.errors.map(item => row(
            date(item.created_at), item.endpoint, +item.http_code || '—', node('code', item.correlation, {class: 'mono'}),
        )) : [emptyRow(4, 'Aucune erreur de connexion enregistrée.')]));
    }

    async copy() {
        const field = one('[data-callback]');
        if (!field.value) throw new Error('Renseignez l’URL publique de Hopic.');
        if (navigator.clipboard) {
            await navigator.clipboard.writeText(field.value);
            this.workspace.toast('URL copiée.');
        } else {
            field.select();
            this.workspace.toast('URL sélectionnée. Copiez-la avec votre clavier.');
        }
    }

    async test() {
        try {
            const result = await api('/api/settings/whatsapp/test', {method: 'POST'});
            this.workspace.toast(result.message);
        } finally {
            await this.workspace.refresh();
        }
    }

    async submit(form) {
        const data = formData(form);
        if (form.dataset.form === 'refresh-setting') {
            const result = await api('/api/settings/refresh', {method: 'PATCH', body: {seconds: +data.seconds}});
            this.workspace.toast(result.message);
            return;
        }
        const signature = JSON.stringify(data);
        const key = this.reservation?.signature === signature ? this.reservation.key : crypto.randomUUID();
        this.reservation = {key, signature};
        const result = await api('/api/settings/whatsapp/send', {method: 'POST', body: {...data, key, parameters: splitParameters(data.parameters)}});
        if (['sent', 'delivered', 'read'].includes(result.status)) {
            this.reservation = null;
            form.reset();
        }
        this.workspace.toast('Message de test · ' + statusLabel(result.status));
    }
}

