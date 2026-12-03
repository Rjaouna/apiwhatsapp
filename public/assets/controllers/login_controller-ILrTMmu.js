import { Controller } from '@hotwired/stimulus';
import { api, one } from '../ui.js';

export default class LoginController extends Controller {
    async submit(event) {
        event.preventDefault();
        const form = event.target;
        const submit = one('[type="submit"]', form);
        const errorBox = one('[data-login-error]', form);
        submit.disabled = true;
        errorBox.hidden = true;
        try {
            const result = await api(form.action, {method: 'POST', body: new FormData(form)});
            location.assign(result.redirect || '/');
        } catch (error) {
            errorBox.textContent = error.message;
            errorBox.hidden = false;
        } finally {
            submit.disabled = false;
        }
    }
}

