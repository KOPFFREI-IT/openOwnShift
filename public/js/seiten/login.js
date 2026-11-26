/**
 * Login page (login.html)
 */
import { loadPageBranding, showPageAlert } from '../core/page.js';
import { t, tHtml, translatePage } from '../core/i18n.js';
import { errorOf, responseData } from '../core/api.js';

const API_URL = 'api.php';

// A response without JSON (e.g. the host's error page) is not a network error
const SERVER_ERROR = t('login.server_error');

const loginForm = document.getElementById('login-form');
const alertDiv = document.getElementById('alert');
const submitBtn = document.getElementById('submit-btn');

translatePage();

checkSession();

async function checkSession() {
    if (await auth.checkSession()) {
        await auth.redirectBasedOnRole();
    }
}

// Credentials kept between password and code entry (two-factor login)
let pendingCredentials = null;

loginForm.addEventListener('submit', async (e) => {
    e.preventDefault();

    // During code entry the fields are hidden: credentials come from pendingCredentials
    const username = pendingCredentials ? pendingCredentials.username : document.getElementById('username').value;
    const password = pendingCredentials ? pendingCredentials.password : document.getElementById('password').value;
    const remember = pendingCredentials ? pendingCredentials.remember : document.getElementById('remember').checked;
    const twoFactorCode = document.getElementById('two-factor-code')?.value || null;

    alertDiv.hidden = true;

    submitBtn.disabled = true;
    submitBtn.textContent = t('login.submitting');

    try {
        const payload = { username, password };
        if (twoFactorCode) {
            payload.two_factor_code = twoFactorCode;
        }

        const response = await fetch(`${API_URL}/auth/login`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify(payload)
        });

        const body = await response.json().catch(() => null);
        if (!body) {
            showPageAlert(alertDiv, SERVER_ERROR, 'error');
            return;
        }
        const data = response.ok ? responseData(body) : null;

        if (data?.requires_2fa) {
            // Remember the credentials for the login with code
            pendingCredentials = { username, password, remember };
            show2FAForm();
            return;
        }

        if (data) {
            auth.setToken(data.token, remember);
            auth.user = data.user;

            showPageAlert(alertDiv, t('login.success'), 'success');

            if (data.must_change_password) {
                setTimeout(() => {
                    window.location.href = 'change-password.html';
                }, 1000);
            } else {
                setTimeout(async () => {
                    await auth.redirectBasedOnRole();
                }, 1000);
            }
        } else {
            showPageAlert(alertDiv, errorOf(body).message || t('login.failed'), 'error');
            // A wrong code keeps the code entry open
            if (twoFactorCode) {
                document.getElementById('two-factor-code').value = '';
                document.getElementById('two-factor-code').focus();
            }
        }
    } catch (error) {
        console.error('Login error:', error);
        showPageAlert(alertDiv, t('login.network_error'), 'error');
    } finally {
        submitBtn.disabled = false;
        submitBtn.textContent = t('login.submit');
    }
});

function show2FAForm() {
    const form = document.getElementById('login-form');

    const usernameGroup = form.querySelector('.form-group:nth-child(1)');
    const passwordGroup = form.querySelector('.form-group:nth-child(2)');
    const checkboxGroup = form.querySelector('.checkbox-group');

    if (usernameGroup) usernameGroup.hidden = true;
    if (passwordGroup) passwordGroup.hidden = true;
    if (checkboxGroup) checkboxGroup.hidden = true;

    // Drop required, otherwise the browser's validation fails on the hidden fields
    const usernameInput = document.getElementById('username');
    const passwordInput = document.getElementById('password');
    if (usernameInput) usernameInput.removeAttribute('required');
    if (passwordInput) passwordInput.removeAttribute('required');

    if (!document.getElementById('2fa-group')) {
        // Code entry goes before the login button
        const twoFAGroup = document.createElement('div');
        twoFAGroup.className = 'form-group';
        twoFAGroup.id = '2fa-group';
        twoFAGroup.innerHTML = `
            <label for="two-factor-code">${tHtml('login.two_factor_code')}</label>
            <input
                type="text"
                id="two-factor-code"
                name="two-factor-code"
                required
                placeholder="${tHtml('login.two_factor_placeholder')}"
                autocomplete="one-time-code"
                inputmode="numeric"
                pattern="[-0-9A-Za-z]*"
                maxlength="10"
                autofocus
            >
            <small class="field-hint">
                ${tHtml('login.two_factor_hint')}
            </small>
        `;

        form.insertBefore(twoFAGroup, document.getElementById('submit-btn'));

        const backLink = document.createElement('div');
        backLink.className = 'back-link';
        backLink.innerHTML = `
            <a href="#" id="back-to-password">
                &larr; ${tHtml('login.other_user')}
            </a>
        `;
        form.appendChild(backLink);

        document.getElementById('back-to-password').addEventListener('click', (e) => {
            e.preventDefault();
            location.reload();
        });
    }

    submitBtn.textContent = t('login.submit');
    document.getElementById('two-factor-code').focus();
}

document.getElementById('forgot-password').addEventListener('click', (e) => {
    e.preventDefault();
    showForgotPasswordForm();
});

function showForgotPasswordForm() {
    // A copy of the form drops all previous event handlers
    const oldForm = document.getElementById('login-form');
    const newForm = oldForm.cloneNode(false);
    oldForm.parentNode.replaceChild(newForm, oldForm);

    newForm.innerHTML = `
        <div class="form-group">
            <label for="reset-email">${tHtml('login.username')}</label>
            <input
                type="text"
                id="reset-email"
                name="reset-email"
                required
                placeholder="${tHtml('login.reset_placeholder')}"
                autofocus
            >
            <small class="field-hint">
                ${tHtml('login.reset_hint')}
            </small>
        </div>

        <button type="submit" class="btn-primary" id="submit-reset-btn">${tHtml('login.reset_submit')}</button>

        <div class="back-link">
            <a href="#" id="back-to-login">
                &larr; ${tHtml('login.back_to_login')}
            </a>
        </div>
    `;

    document.querySelector('.footer-links').hidden = true;

    document.getElementById('back-to-login').addEventListener('click', (e) => {
        e.preventDefault();
        location.reload(); // Simple reload to reset form
    });

    newForm.addEventListener('submit', handleForgotPasswordSubmit);
}

async function handleForgotPasswordSubmit(e) {
    e.preventDefault();

    const input = document.getElementById('reset-email').value.trim();
    const submitBtn = document.getElementById('submit-reset-btn');

    if (!input) {
        showPageAlert(alertDiv, t('login.reset_input_missing'), 'error');
        return;
    }

    alertDiv.hidden = true;
    submitBtn.disabled = true;
    submitBtn.textContent = t('login.reset_sending');

    try {
        const response = await fetch(`${API_URL}/auth/forgot-password`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({ username: input })
        });

        const body = await response.json().catch(() => null);

        if (response.ok && body) {
            showPageAlert(alertDiv, responseData(body)?.message || t('login.reset_sent_fallback'), 'success');
            submitBtn.textContent = t('login.reset_sent');
        } else {
            showPageAlert(alertDiv, errorOf(body).message || SERVER_ERROR, 'error');
            submitBtn.disabled = false;
            submitBtn.textContent = t('login.reset_submit');
        }
    } catch (error) {
        console.error('Password reset error:', error);
        showPageAlert(alertDiv, t('login.network_error'), 'error');
        submitBtn.disabled = false;
        submitBtn.textContent = t('login.reset_submit');
    }
}

loadPageBranding('login.title_with_name').then((branding) => {
    // Without mail delivery no reset link can be sent: the admin sets a new password instead
    if (branding?.mail_enabled === false) {
        document.getElementById('forgot-password').hidden = true;
    }
});
