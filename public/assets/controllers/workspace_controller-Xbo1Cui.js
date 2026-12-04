import { Controller } from '@hotwired/stimulus';
import { api, button, node, one, formData } from '../ui.js';
import { Dashboard } from '../dashboard.js';
import { Inbox } from '../inbox.js';
import { ListPages } from '../list-pages.js';
import { Settings } from '../settings.js';
import { Automation } from '../automation.js';

export default class WorkspaceController extends Controller {
    connect() {
        this.page = this.element.dataset.page;
        this.admin = this.element.dataset.admin === 'true';
        this.current = 1;
        this.more = false;
        this.sequence = 0;
        this.listeners = new AbortController();
        const signal = this.listeners.signal;
        this.element.addEventListener('click', event => this.click(event), {signal});
        this.element.addEventListener('submit', event => this.submitForm(event), {signal});
        this.element.addEventListener('change', event => this.change(event), {signal});
        this.element.addEventListener('input', event => {
            if (event.target.matches('[data-filters] input[type="search"]')) this.queueRefresh();
        }, {signal});
        document.addEventListener('keydown', event => {
            if (event.key === 'Escape' && this.element.classList.contains('mobile-open')) this.toggleSidebar();
        }, {signal});
        this.media = window.matchMedia('(max-width: 790px)');
        this.media.addEventListener('change', () => this.updateMenu(), {signal});
        this.element.classList.toggle('collapsed', localStorage.getItem('hopic.navigation') === 'collapsed');
        this.updateMenu();

        if (this.page === 'app_dashboard') {
            this.dashboard = new Dashboard();
        } else if (this.page === 'app_inbox') {
            this.inbox = new Inbox(this);
            this.poll(8);
            const id = Number(new URLSearchParams(location.search).get('conversation'));
            if (Number.isSafeInteger(id) && id > 0) this.inbox.open(id).catch(error => this.showError(error));
        } else if (this.page === 'app_settings') {
            this.settings = new Settings(this);
        } else if (this.page === 'app_catalog' || this.page === 'app_assistant') {
            this.automation = new Automation(this.page === 'app_catalog', this);
        } else {
            this.list = new ListPages(this);
            if (this.page === 'app_events') {
                const id = Number(new URLSearchParams(location.search).get('event'));
                if (Number.isSafeInteger(id) && id > 0) this.list.event(id).catch(error => this.showError(error));
                api('/api/settings/whatsapp', {signal}).then(result => this.poll(result.refresh)).catch(error => {
                    if (error.status === 401) this.showError(error);
                });
            }
        }
        this.refresh();
    }

    disconnect() {
        this.listeners?.abort();
        this.request?.abort();
        clearInterval(this.interval);
        clearTimeout(this.searchTimer);
        this.dashboard?.destroy();
    }

    toggleSidebar() {
        if (this.media.matches) {
            const open = this.element.classList.toggle('mobile-open');
            const target = open ? one('.nav-item[aria-current="page"]') : one('.sidebar-toggle');
            target?.focus({preventScroll: true});
        } else {
            const collapsed = this.element.classList.toggle('collapsed');
            localStorage.setItem('hopic.navigation', collapsed ? 'collapsed' : 'expanded');
        }
        this.updateMenu();
    }

    updateMenu() {
        const open = this.media.matches ? this.element.classList.contains('mobile-open') : !this.element.classList.contains('collapsed');
        one('.sidebar-toggle').setAttribute('aria-expanded', String(open));
        one('.nav-backdrop').hidden = !this.media.matches || !open;
    }

    poll(seconds) {
        if (this.refreshSeconds === seconds) return;
        this.refreshSeconds = seconds;
        clearInterval(this.interval);
        if (seconds > 0) this.interval = setInterval(() => {
            if (!document.hidden && !this.busy) this.refresh(true);
        }, seconds * 1000);
    }

    parameters() {
        const form = one('[data-filters]');
        const params = new URLSearchParams(form ? formData(form) : {});
        params.set('page', this.current);
        if (params.get('period') !== 'custom') {
            params.delete('from');
            params.delete('to');
        }
        return params;
    }

    queueRefresh() {
        clearTimeout(this.searchTimer);
        this.searchTimer = setTimeout(() => {
            this.current = 1;
            this.refresh();
        }, 230);
    }

    async refresh(quiet = false) {
        const params = this.parameters();
        if (params.get('period') === 'custom' && (!params.get('from') || !params.get('to'))) return;
        this.request?.abort();
        this.request = new AbortController();
        const {signal} = this.request;
        const sequence = ++this.sequence;
        this.busy = true;
        try {
            if (this.dashboard) {
                const data = await api('/api/dashboard?' + params, {signal});
                this.dashboard.render(data);
                this.poll(data.technical.refresh);
            } else if (this.settings) {
                await this.settings.refresh(signal);
            } else if (this.automation) {
                await this.automation.refresh(params, signal);
            } else if (this.inbox) {
                await this.inbox.refresh(params, quiet);
            } else {
                await this.list.refresh(params, signal);
            }
            if (sequence === this.sequence) one('[data-page-error]').hidden = true;
        } catch (error) {
            if (error.name !== 'AbortError' && sequence === this.sequence) this.showError(error);
        } finally {
            if (sequence === this.sequence) this.busy = false;
        }
    }

    pagination(data) {
        this.more = data.more;
        const indicator = one('[data-page-indicator]');
        indicator.textContent = 'Page ' + this.current + (data.total === undefined ? '' : ' · ' + data.total + ' événement(s)');
        one('[data-command="previous"]').disabled = this.current <= 1;
        one('[data-command="next"]').disabled = !this.more;
    }

    change(event) {
        const target = event.target;
        if (target.matches('[data-message-kind]')) this.inbox?.composer();
        if (!target.closest('[data-filters]')) return;
        const period = one('[data-custom-period]');
        if (period) period.hidden = one('[name="period"]').value !== 'custom';
        this.current = 1;
        this.refresh();
    }

    dialog(title, content) {
        const dialog = one('[data-dialog]');
        one('#dialog-title').textContent = title;
        one('[data-dialog-body]').replaceChildren(content);
        if (!dialog.open) dialog.showModal();
        return content;
    }

    closeDialog() {
        one('[data-dialog]')?.close();
    }

    makeForm(name, id) {
        return node('form', null, { class: 'form-stack', 'data-form': name, 'data-id': id });
    }

    toast(text, error = false) {
        const panel = one('[data-toast]');
        if (!panel || !window.bootstrap) return;
        panel.dataset.error = String(error);
        one('.toast-body', panel).textContent = text;
        window.bootstrap.Toast.getOrCreateInstance(panel, {delay: 4500}).show();
    }

    showError(error, inAction = false) {
        const message = (error.message || 'Un problème est survenu.') + (error.correlation ? ' · Référence ' + error.correlation : '');
        if (inAction && error.status !== 401) {
            const dialog = one('[data-dialog]');
            if (dialog.open) {
                const body = one('[data-dialog-body]');
                one('[data-dialog-error]', body)?.remove();
                body.prepend(node('p', message, { class: 'alert alert-danger', role: 'alert', 'data-dialog-error': true }));
            } else {
                this.toast(message, true);
            }
            return;
        }
        const output = one('[data-page-error]');
        output.replaceChildren(document.createTextNode(message));
        if (error.status === 401) output.append(' ', node('a', 'Se reconnecter', {href: '/connexion'}));
        output.hidden = false;
    }

    async templates(form, cursor = null, container = null) {
        this.templateForm = form;
        if (!container) container = this.dialog('Modèles approuvés', node('div', null, {class: 'form-stack'}));
        const loading = node('p', 'Chargement des modèles…', {class: 'muted'});
        container.append(loading);
        try {
            const result = await api('/api/whatsapp/templates' + (cursor ? '?after=' + encodeURIComponent(cursor) : ''));
            one('[data-command="more-templates"]', container)?.remove();
            for (const template of result.templates) {
                const control = button(template.name + ' · ' + template.language, 'choose-template', null, 'btn btn-outline-secondary text-start');
                control.dataset.template = template.name;
                control.dataset.language = template.language;
                container.append(control);
            }
            if (!result.templates.length && !cursor) container.append(node('p', 'Aucun modèle approuvé disponible.'));
            if (result.next) container.append(button('Voir plus de modèles', 'more-templates', result.next));
        } finally {
            loading.remove();
        }
    }

    async click(event) {
        const control = event.target.closest('[data-command]');
        if (!control || control.disabled) return;
        const name = control.dataset.command;
        const id = +control.dataset.id;
        const waiting = ['export', 'retry', 'test-api', 'test-webhook', 'read', 'older', 'more-templates', 'templates'].includes(name);
        if (waiting) control.disabled = true;
        try {
            switch (name) {
                case 'refresh': await this.refresh(); break;
                case 'previous': if (this.current > 1) { this.current--; await this.refresh(); } break;
                case 'next': if (this.more) { this.current++; await this.refresh(); } break;
                case 'chart-day': case 'chart-hour': this.dashboard.hourly = name === 'chart-hour'; this.dashboard.activity(); break;
                case 'event': await this.list.event(id); break;
                case 'retry': {
                    const result = await api('/api/events/' + id + '/retry', {method: 'POST'});
                    this.closeDialog(); this.toast(result.message); await this.refresh(); break;
                }
                case 'export': await this.list.export(this.parameters()); break;
                case 'new-contact': this.list.contactForm(); break;
                case 'edit-contact': this.list.contactForm(id); break;
                case 'erase-contact': this.list.erase(id); break;
                case 'new-user': this.list.user(); break;
                case 'edit-user': this.list.user(id); break;
                case 'close-dialog': this.closeDialog(); break;
                case 'conversation': await this.inbox.open(id); break;
                case 'inbox-list': this.inbox.view('list'); break;
                case 'inbox-chat': this.inbox.view('chat'); break;
                case 'inbox-info': this.inbox.view('info'); break;
                case 'older': await this.inbox.older(); break;
                case 'read': await this.inbox.read(); this.toast('Conversation marquée comme lue.'); await this.refresh(true); break;
                case 'templates': await this.templates(control.closest('form')); break;
                case 'more-templates': await this.templates(this.templateForm, control.dataset.id, control.parentElement); break;
                case 'choose-template':
                    this.templateForm.elements.template.value = control.dataset.template;
                    this.templateForm.elements.language.value = control.dataset.language;
                    this.closeDialog();
                    break;
                case 'configuration':
                    await this.refresh();
                    if (this.settings.data) this.toast(this.settings.data.problems.length ? 'Consultez les points à compléter.' : 'La configuration locale est renseignée.');
                    break;
                case 'copy-url': await this.settings.copy(); break;
                case 'test-api': await this.settings.test(); break;
                case 'test-webhook': await this.settings.testWebhook(); break;
                case 'import-catalog': case 'test-assistant': await this.automation.runAction(); break;
                case 'test-order-mail': await this.automation.testOrderMail(); break;
                case 'add-order-question': this.automation.addOrderQuestion().focus(); break;
                case 'catalog-item': this.automation.itemDetails(id); break;
                case 'conversation-assistant': await this.inbox.toggleAssistant(); break;
            }
        } catch (error) {
            this.showError(error, true);
            if (name === 'read') await this.refresh(true);
        } finally {
            if (waiting && control.isConnected && name !== 'read') control.disabled = false;
            if (name === 'read' && control.isConnected) control.disabled = !+this.inbox.data?.conversation.unread;
        }
    }

    async submitForm(event) {
        const form = event.target;
        if (form.matches('[data-filters]')) {
            event.preventDefault();
            this.current = 1;
            await this.refresh();
            return;
        }
        if (!form.dataset.form) return;
        event.preventDefault();
        if (form.dataset.busy === 'true') return;
        const control = one('[type="submit"]', form);
        form.dataset.busy = 'true';
        control.disabled = true;
        try {
            if (this.inbox) await this.inbox.submit(form);
            if (this.settings) await this.settings.submit(form);
            if (this.list) await this.list.submit(form);
            if (this.automation) await this.automation.submit();
        } catch (error) {
            this.showError(error, true);
            if (this.inbox) await this.refresh(true);
        } finally {
            form.dataset.busy = 'false';
            control.disabled = false;
            if (this.inbox && form.dataset.form === 'message') this.inbox.composer();
        }
    }

    async logout(event) {
        event.preventDefault();
        try {
            const response = await fetch(event.target.action, {method: 'POST', body: new FormData(event.target), redirect: 'follow'});
            if (!response.ok) throw new Error('La déconnexion n’a pas abouti.');
            location.assign('/connexion');
        } catch (error) {
            this.showError(error, true);
        }
    }
}


