import { api, badge, button, date, detailGrid, emptyRow, node, number, one, row } from './ui.js';

const orderFields = {
    email1: 'orderEmail1',
    email2: 'orderEmail2',
    subject: 'orderSubject',
    emailBody: 'orderEmailBody',
    replyFrench: 'orderReplyFrench',
    replyDarija: 'orderReplyDarija',
};

export class Automation {
    constructor(catalog, workspace) {
        this.catalog = catalog;
        this.workspace = workspace;
        this.url = catalog ? '/api/catalog' : '/api/assistant';
        this.form = one('[data-form="automation"]');
        this.action = one('[data-command="' + (catalog ? 'import-catalog' : 'test-assistant') + '"]', this.form);
        this.orderMailAction = one('[data-command="test-order-mail"]', this.form);
        this.orderQuestions = one('[data-order-questions]', this.form);
        this.form.addEventListener('input', ({target}) => {
            this.updateAction();
            if ([orderFields.email1, orderFields.email2].includes(target.name)) {
                this.feedback(null, false, '[data-order-mail-feedback]');
            }
        });
    }

    async refresh(params, signal) {
        if (!this.catalog || !this.data) {
            this.render(await api(this.url, {signal}));
            one('fieldset', this.form).disabled = false;
        }
        if (this.catalog) await this.refreshItems(params, signal);
    }

    render(data) {
        this.data = data;
        const fields = this.form.elements;
        if (this.catalog) {
            fields.path.value = data.path;
            one('[data-stock-count]').textContent = number(data.count);
            one('[data-stock-date]').replaceChildren(badge(data.importedAt ? 'success' : 'disabled', data.importedAt ? date(data.importedAt) : 'Aucun import'));
            const source = one('[data-stock-source]');
            source.hidden = !data.importedPath || data.path === data.importedPath;
            source.textContent = 'Le catalogue actif provient du chemin précédemment importé.';
        } else {
            fields.key.value = '';
            fields.key.placeholder = data.keyPreview ?? '';
            fields.key.disabled = !data.storageReady;
            fields.model.replaceChildren(...Object.entries(data.models).map(([id, label]) => node('option', label, {value: id})));
            fields.model.value = data.model;
            fields.companyDescription.value = data.companyDescription;
            fields.instructions.value = data.instructions;
            fields.enabled.checked = data.enabled;
            fields.enabled.disabled = !data.storageReady;
            for (const [key, name] of Object.entries(orderFields)) {
                fields[name].value = data.orderAlerts[key];
            }
            this.orderQuestions.replaceChildren();
            for (const question of data.orderAlerts.questions ?? []) {
                this.addOrderQuestion(question);
            }
            this.renderVerification(data);
        }
        this.updateAction();
    }

    async refreshItems(params, signal) {
        const table = one('[data-catalog-rows]');
        table.setAttribute('aria-busy', 'true');
        try {
            const result = await api(this.url + '/items?' + params, {signal});
            if (signal.aborted) return;
            this.items = result.rows;
            const rows = result.rows.map((item, index) => {
                const description = node('span', item.label, {class: 'catalog-item-label', title: item.label});
                const article = row(
                    button(item.reference, 'catalog-item', index, 'table-link catalog-ref'),
                    description, item.brand || '—', this.stockBadge(item.quantity),
                    node('span', this.price(item), {class: 'catalog-amount'}),
                );
                article.setAttribute('role', 'row');
                for (const cell of article.cells) cell.setAttribute('role', 'cell');
                return article;
            });
            table.replaceChildren(...(rows.length ? rows : [emptyRow(5, params.get('q')?.trim()
                ? 'Aucun article ne correspond à cette recherche.'
                : 'Importez un fichier CSV pour afficher vos articles.')]));
            this.workspace.pagination(result);
        } finally {
            if (!signal.aborted) table.setAttribute('aria-busy', 'false');
        }
    }

    itemDetails(index) {
        const item = this.items?.[index];
        if (!item) return;
        this.workspace.dialog(item.reference, detailGrid([
            ['Désignation', item.label], ['Marque', item.brand || '—'],
            ['Prix TTC', this.price(item)], ['Stock', this.stockBadge(item.quantity)],
            ['OEM', item.oem], ['Correspondance', item.crossReference],
            ['Code web', item.webCode], ['Véhicule', item.vehicle], ['Années', item.vehicleYears], ['Famille', item.family],
        ].filter(([, value]) => value)));
    }

    stockBadge(quantity) {
        return Number(quantity) > 0 ? badge('success', number(quantity) + ' en stock') : badge('disabled', 'Indisponible');
    }

    price(item) {
        return new Intl.NumberFormat('fr-FR', {style: 'currency', currency: item.currency}).format(Number(item.priceMinor) / 100);
    }

    renderVerification(data) {
        this.data = data;
        const keyHints = {
            unreadable: 'La clé enregistrée est illisible. Saisissez de nouveau votre clé API.',
            rejected: 'La clé est enregistrée. Vous pouvez la remplacer dans ce champ.',
        };
        one('[data-assistant-key]').textContent = keyHints[data.keyState]
            ?? (data.hasKey ? 'Laissez ce champ vide pour conserver la clé enregistrée.' : 'Saisissez une clé API pour connecter l’agent.');
        one('[data-assistant-key-saved]').replaceChildren(badge(data.hasKey ? 'success' : 'disabled', data.hasKey ? 'Enregistrée' : 'Absente'));
        const keyBadges = {
            missing: ['disabled', 'En attente'],
            storage_missing: ['failed', 'Stockage indisponible'],
            unreadable: ['failed', 'Illisible'],
            rejected: ['failed', 'Refusée'],
            verified: ['success', 'Vérifiée'],
            unverified: ['pending', 'À vérifier'],
        };
        const [style, label] = keyBadges[data.keyState];
        one('[data-assistant-key-state]').replaceChildren(badge(style, label));
        one('[data-assistant-storage]').hidden = data.storageReady;
        one('[data-assistant-status]').replaceChildren(badge(data.enabled ? 'active' : 'disabled', data.enabled ? 'Activées' : 'Désactivées'));
        const {email1, email2, mailConfigured} = data.orderAlerts;
        const recipients = [email1, email2].filter(Boolean).length;
        const orderStatus = !recipients ? badge('disabled', 'Aucun destinataire')
            : !mailConfigured ? badge('pending', 'SMTP à configurer')
                : !data.enabled ? badge('disabled', 'Agent désactivé')
                    : badge('active', recipients === 1 ? '1 destinataire' : '2 destinataires');
        one('[data-order-alert-status]').replaceChildren(orderStatus);
        one('[data-order-mail-help]').hidden = mailConfigured;

        const test = data.lastTest;
        const result = test ? badge(test.successful ? 'success' : 'failed', test.successful ? 'Réussi' : 'Échoué') : badge('disabled', 'Aucun test');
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
        if (this.orderMailAction) {
            this.orderMailAction.disabled = this.pending || !this.data
                || (!fields.orderEmail1.value.trim() && !fields.orderEmail2.value.trim());
        }
    }

    async submit() {
        const { path, key, model, companyDescription, instructions, enabled } = this.form.elements;
        const body = this.catalog ? {path: path.value} : {
            key: key.value, model: model.value, companyDescription: companyDescription.value,
            instructions: instructions.value, enabled: enabled.checked,
            orderAlerts: {
                ...Object.fromEntries(Object.entries(orderFields).map(([field, name]) => [field, this.form.elements[name].value])),
                questions: [...this.orderQuestions.querySelectorAll('textarea')].map(field => field.value),
            },
        };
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
            this.workspace.current = 1;
            await this.workspace.refresh();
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

    async testOrderMail() {
        const { orderEmail1, orderEmail2 } = this.form.elements;
        if (!orderEmail1.reportValidity() || !orderEmail2.reportValidity()) return;
        await this.perform('Envoi de l’e-mail de test…', async () => {
            const result = await api(this.url + '/order-mail/test', {
                method: 'POST', body: {email1: orderEmail1.value, email2: orderEmail2.value},
            });
            return result.message;
        }, '[data-order-mail-feedback]');
    }

    addOrderQuestion(value = '') {
        const row = node('div', null, {class: 'd-flex align-items-end gap-2'});
        const label = node('label', 'Question à poser', {class: 'flex-grow-1'});
        const field = node('textarea', null, {
            class: 'form-control', rows: 2, maxlength: 500, dir: 'auto',
            placeholder: 'Ex. Dans quelle ville souhaitez-vous être livré ?',
        });
        field.value = value;
        label.append(field);
        const remove = node('button', 'Supprimer', {
            type: 'button', class: 'btn btn-outline-secondary btn-sm', 'aria-label': 'Supprimer la question',
        });
        remove.addEventListener('click', () => {
            row.remove();
            one('[data-command="add-order-question"]', this.form).focus();
        });
        row.append(label, remove);
        this.orderQuestions.append(row);

        return field;
    }

    async perform(progress, callback, selector = '[data-automation-feedback]') {
        if (this.pending) return;
        this.pending = true;
        this.updateAction();
        const fieldset = one('fieldset', this.form);
        fieldset.disabled = true;
        this.feedback(progress, false, selector);
        try {
            this.feedback(await callback(), false, selector);
        } catch (error) {
            this.feedback(error.message, true, selector);
            if (error.status === 401) throw error;
        } finally {
            this.pending = false;
            fieldset.disabled = false;
            this.updateAction();
        }
    }

    feedback(message, error = false, selector = '[data-automation-feedback]') {
        const result = one(selector, this.form);
        result.hidden = !message;
        result.textContent = message ?? '';
        result.classList.toggle('text-danger', error);
    }
}
