/**
 * Password reset via link (reset-password.html)
 */
import { showPasswordRules } from '../core/passwortregeln.js';
import { loadPageBranding, showPageAlert } from '../core/page.js';
import { t, translatePage } from '../core/i18n.js';
import { errorOf, responseData } from '../core/api.js';

// Before the password rules, which insert their hint afterwards
translatePage();
showPasswordRules();

const API_URL = 'api.php';

// A response without JSON (e.g. the host's error page) is not a network error
const SERVER_ERROR = t('ui_password.server_error');

// Token in the fragment (reset-password.html#token=…): it is not sent to the
// server with the page request and is checked by POST
const token = new URLSearchParams(window.location.hash.slice(1)).get('token');

const alertDiv = document.getElementById('alert');
const loadingState = document.getElementById('loading-state');
const invalidToken = document.getElementById('invalid-token');
const resetForm = document.getElementById('reset-form');
const successState = document.getElementById('success-state');
const usernameDisplay = document.getElementById('username-display');

if (!token) {
    showInvalidToken();
} else {
    validateToken();
}

async function validateToken() {
    try {
        const response = await fetch(`${API_URL}/auth/validate-reset-token`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token })
        });
        const body = await response.json().catch(() => null);

        if (!body) {
            showInvalidToken(SERVER_ERROR);
        } else if (response.ok) {
            loadingState.hidden = true;
            resetForm.hidden = false;
            usernameDisplay.textContent = responseData(body).username;
        } else {
            showInvalidToken(errorOf(body).message);
        }
    } catch (error) {
        console.error('Token validation error:', error);
        showInvalidToken(t('ui_password.link_network_error'));
    }
}

function showInvalidToken(message) {
    loadingState.hidden = true;
    invalidToken.hidden = false;
    if (message) {
        invalidToken.querySelector('p').textContent = message;
    }
}

resetForm.addEventListener('submit', async (e) => {
    e.preventDefault();

    const newPassword = document.getElementById('new-password').value;
    const confirmPassword = document.getElementById('confirm-password').value;
    const submitBtn = document.getElementById('submit-btn');

    if (newPassword !== confirmPassword) {
        showPageAlert(alertDiv, t('ui_password.mismatch'), 'error');
        return;
    }

    alertDiv.hidden = true;
    submitBtn.disabled = true;
    submitBtn.textContent = t('ui_password.submitting');

    try {
        const response = await fetch(`${API_URL}/auth/reset-password`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json'
            },
            body: JSON.stringify({
                token: token,
                password: newPassword
            })
        });

        const body = await response.json().catch(() => null);

        if (response.ok && body) {
            resetForm.hidden = true;
            successState.hidden = false;
        } else {
            showPageAlert(alertDiv, errorOf(body).message || SERVER_ERROR, 'error');
            submitBtn.disabled = false;
            submitBtn.textContent = t('ui_password.submit');
        }
    } catch (error) {
        console.error('Password reset error:', error);
        showPageAlert(alertDiv, t('ui_password.network_error'), 'error');
        submitBtn.disabled = false;
        submitBtn.textContent = t('ui_password.submit');
    }
});

loadPageBranding('ui_password.reset_title_with_name');
