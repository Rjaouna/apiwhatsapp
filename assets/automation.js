import { api, badge, date, number, one } from './ui.js';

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
            fields.model.value = data.model;
            fields.instructions.value = data.instructions;
            fields.enabled.checked = data.enabled;
            fields.enabled.disabled = !data.storageReady;
            one('[data-assistant-key]').textContent = data.hasKey ? 'Clé enregistrée. Laissez vide pour la conserver.' : 'Aucune clé enregistrée.';
            one('[data-assistant-storage]').hidden = data.storageReady;
            one('[data-assistant-status]').replaceChildren(badge(data.enabled ? 'active' : 'disabled'));
        }
        this.updateAction();
    }

    updateAction() {
        const fields = this.form.elements;
        this.action.disabled = this.pending || !this.data || (this.catalog
            ? !this.data.path || fields.path.value.trim() !== this.data.path
            : !this.data.hasKey || !this.data.storageReady || fields.key.value !== '' || fields.model.value.trim() !== this.data.model);
    }

    async submit() {
        const { path, key, model, instructions, enabled } = this.form.elements;
        const body = this.catalog ? {path: path.value} : {key: key.value, model: model.value, instructions: instructions.value, enabled: enabled.checked};
        await this.perform('Enregistrement…', async () => {
            this.render(await api(this.url, {method: 'PUT', body}));
            return this.catalog ? 'Chemin enregistré.' : 'Configuration enregistrée.';
        });
    }

    async runAction() {
        await this.perform(this.catalog ? 'Import en cours…' : 'Test de connexion en cours…', async () => {
            const result = await api(this.url + (this.catalog ? '/import' : '/test'), {method: 'POST'});
            if (!this.catalog) return result.message;
            this.render(result);
            return number(result.count) + ' article(s) importé(s).';
        });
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
        result.hidden = false;
        result.textContent = message;
        result.classList.toggle('text-danger', error);
    }
}
