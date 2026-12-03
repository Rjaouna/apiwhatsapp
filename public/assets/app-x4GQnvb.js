import { Application } from '@hotwired/stimulus';
import WorkspaceController from './controllers/workspace_controller.js';
import LoginController from './controllers/login_controller.js';

const app = Application.start();
app.register('workspace', WorkspaceController);
app.register('login', LoginController);

