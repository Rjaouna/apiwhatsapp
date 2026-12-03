import { api, badge, date, node, number, one } from './ui.js';

export class Automation {
    constructor(catalog) {
        this.catalog = catalog;
        this.url = catalog ? '/api/catalog' : '/api/assistant';
        this.form = one('[data-form="automation"]');
        this.action = one('[data-command="' + (catalog ? 'import-catalog' : 'test-assistant') + '"]', this.form);
        this.form.addEventListener('input', () => this.updateAction());
    }

    async refresh(signal) {
        this.render(await api(this.url, {signal}));
        one('fieldset', this.form).disabled = false;
    }

    render(data) {
        this.data = data;
        const fields = this.form.elements;
        if (this.catalog) {
            fields.path.value = data.path;
            one('[data-stock-count]').textContent = number(data.count);
            one('[data-stock-date]').textContent = date(data.importedAt);
            const source = one('[data-stock-source]');
            source.hidden = !data.importedPath || data.path === data.importedPath;
            source.textContent = 'Le catalogue actif provient du chemin précédemment importé.';
        } else {
            fields.key.value = '';
            fields.key.disabled = !data.storageReady;
            fields.model.replaceChildren(...Object.entries(data.models).map(([id, label]) => node('option', label, {value: id})));
            fields.model.value = data.model;
            fields.instructions.value = data.instructions;
            fields.enabled.checked = data.enabled;
            fields.enabled.disabled = !data.storageReady;
            this.renderVerification(data);
        }
        this.updateAction();
    }

    renderVerification(data) {
        this.data = data;
        const keyHints = {
            unreadable: 'La clé enregistrée est illisible. Saisissez de nouveau votre clé API.',
            rejected: 'La clé est enregistrée. Vous pouvez la remplacer dans ce champ.',
        };
        one('[data-assistant-key]').textContent = keyHints[data.keyState]
            ?? (data.hasKey ? 'Laissez ce champ vide pour conserver la clé enregistrée.' : 'Saisissez une clé API pour connecter l’agent.');
        const saved = badge(data.hasKey ? 'success' : 'disabled');
        saved.textContent = data.hasKey ? 'Enregistrée' : 'Absente';
        one('[data-assistant-key-saved]').replaceChildren(saved);
        const keyBadges = {
            missing: ['disabled', 'En attente'],
            storage_missing: ['failed', 'Stockage indisponible'],
            unreadable: ['failed', 'Illisible'],
            rejected: ['failed', 'Refusée'],
            verified: ['success', 'Vérifiée'],
            unverified: ['pending', 'À vérifier'],
        };
        const [style, label] = keyBadges[data.keyState];
        const key = badge(style);
        key.textContent = label;
        one('[data-assistant-key-state]').replaceChildren(key);
        one('[data-assistant-storage]').hidden = data.storageReady;
        one('[data-assistant-status]').replaceChildren(badge(data.enabled ? 'active' : 'disabled'));

        const test = data.lastTest;
        const result = badge(test ? (test.successful ? 'success' : 'failed') : 'disabled');
        result.textContent = test ? (test.successful ? 'Réussi' : 'Échoué') : 'Aucun test';
        one('[data-assistant-test-state]').replaceChildren(result);
        const timestamp = one('[data-assistant-test-date]');
        timestamp.hidden = !test;
        timestamp.textContent = test ? date(test.at) : '';
        const detail = one('[data-assistant-test-detail]');
        detail.hidden = !test;
        detail.classList.toggle('text-danger', !!test && !test.successful);
        detail.textContent = test ? test.message : '';
    }

    updateAction() {
        const fields = this.form.elements;
        this.action.disabled = this.pending || !this.data || (this.catalog
            ? !this.data.path || fields.path.value.trim() !== this.data.path
            : !this.data.keyReady || fields.key.value !== '' || fields.model.value !== this.data.model);
    }

    async submit() {
        const { path, key, model, instructions, enabled } = this.form.elements;
        const body = this.catalog ? {path: path.value} : {key: key.value, model: model.value, instructions: instructions.value, enabled: enabled.checked};
        const verify = !this.catalog && (body.key !== '' || body.model !== this.data.model);
        await this.perform('Enregistrement…', async () => {
            const data = await api(this.url, {method: 'PUT', body});
            this.render(data);
            if (verify && data.keyReady) {
                this.feedback('Configuration enregistrée. Vérification OpenAI…');
                await this.testAssistant();
                return 'Configuration enregistrée.';
            }
            return this.catalog ? 'Chemin enregistré.' : 'Configuration enregistrée.';
        });
    }

    async runAction() {
        await this.perform(this.catalog ? 'Import en cours…' : 'Test de connexion en cours…', async () => {
            if (!this.catalog) {
                await this.testAssistant();
                return null;
            }
            const result = await api(this.url + '/import', {method: 'POST'});
            this.render(result);
            return number(result.count) + ' article(s) importé(s).';
        });
    }

    async testAssistant() {
        try {
            const result = await api(this.url + '/test', {method: 'POST'});
            this.renderVerification(result.assistant);
        } catch (error) {
            if (!error.data?.assistant) throw error;
            this.renderVerification(error.data.assistant);
        }
    }

    async perform(progress, callback) {
        if (this.pending) return;
        this.pending = true;
        this.updateAction();
        const fieldset = one('fieldset', this.form);
        fieldset.disabled = true;
        this.feedback(progress);
        try {
            this.feedback(await callback());
        } catch (error) {
            this.feedback(error.message, true);
            if (error.status === 401) throw error;
        } finally {
            this.pending = false;
            fieldset.disabled = false;
            this.updateAction();
        }
    }

    feedback(message, error = false) {
        const result = one('[data-automation-feedback]');
        result.hidden = !message;
        result.textContent = message ?? '';
        result.classList.toggle('text-danger', error);
    }
}
