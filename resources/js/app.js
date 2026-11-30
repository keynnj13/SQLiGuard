/*
 * Bootstrap's JavaScript (navbar collapse, dismissible alerts, etc.).
 * Popper is a peer dependency of Bootstrap and is resolved from node_modules.
 *
 * Chart.js is installed but is intentionally not imported here; it will be
 * imported only by the dashboard views when they are built.
 */
import 'bootstrap';

/*
 * Show/hide password buttons (login form). The button is rendered hidden and
 * only revealed here, so without JavaScript the password field still works.
 * aria-pressed and the button text tell assistive technology the state.
 */
document.querySelectorAll('[data-password-toggle]').forEach((button) => {
    const field = document.getElementById(button.dataset.passwordToggle);

    if (!field) {
        return;
    }

    const label = button.firstChild;

    button.hidden = false;
    button.addEventListener('click', () => {
        const reveal = field.type === 'password';

        field.type = reveal ? 'text' : 'password';
        button.setAttribute('aria-pressed', reveal ? 'true' : 'false');
        label.textContent = reveal ? 'Hide' : 'Show';
    });
});
