/**
 * Password change after login (change-password.html)
 */
import { loadMinLength, passwordError } from '../core/passwortregeln.js';
import { t, translatePage } from '../core/i18n.js';
import { errorOf, responseData } from '../core/api.js';
import { showText } from '../core/utils.js';

const API_URL = 'api.php';

// A response without JSON (e.g. the host's error page) is not a network error
const SERVER_ERROR = t('ui_password.server_error');

const authToken = localStorage.getItem('auth_token') || sessionStorage.getItem('auth_token');

if (!authToken) {
    window.location.href = 'login.html';
}

const form = document.getElementById('change-password-form');
const errorAlert = document.getElementById('error-alert');
const successAlert = document.getElementById('success-alert');
const submitBtn = document.getElementById('submit-btn');
const newPasswordInput = document.getElementById('new-password');
const strengthBar = document.getElementById('strength-bar');
const strengthText = document.getElementById('strength-text');

let minPasswordLength = 8;

translatePage();
showMinLength();

loadMinLength().then((length) => {
    minPasswordLength = length;
    showMinLength();
});

function showMinLength() {
    document.getElementById('min-length').textContent = t('ui_password.rule_min_length', { count: minPasswordLength });
}

newPasswordInput.addEventListener('input', () => {
    const password = newPasswordInput.value;
    
    if (password.length === 0) {
        strengthBar.parentElement.hidden = true;
        strengthText.textContent = '';
        return;
    }
    
    strengthBar.parentElement.hidden = false;
    
    let strength = 0;
    let strengthClass = 'strength-weak';
    let strengthLabel = t('ui_password.strength_weak');
    
    if (password.length >= minPasswordLength) strength++;
    if (password.length >= 12) strength++;
    
    if (/[a-z]/.test(password)) strength++;
    if (/[A-Z]/.test(password)) strength++;
    if (/[0-9]/.test(password)) strength++;
    if (/[^A-Za-z0-9]/.test(password)) strength++;
    
    if (strength >= 5) {
        strengthClass = 'strength-strong';
        strengthLabel = t('ui_password.strength_strong');
    } else if (strength >= 3) {
        strengthClass = 'strength-medium';
        strengthLabel = t('ui_password.strength_medium');
    }
    
    strengthBar.className = `password-strength-bar ${strengthClass}`;
    strengthBar.style.width = `${(strength / 6) * 100}%`;
    strengthText.textContent = strengthLabel;
    strengthText.className = `strength-text ${strengthClass.replace('strength-', 'strength-text-')}`;
});

form.addEventListener('submit', async (e) => {
    e.preventDefault();
    
    const oldPassword = document.getElementById('old-password').value;
    const newPassword = document.getElementById('new-password').value;
    const confirmPassword = document.getElementById('confirm-password').value;
    
    errorAlert.hidden = true;
    successAlert.hidden = true;
    
    // Check up front with the server's rules
    const ruleError = passwordError(newPassword, null, minPasswordLength);
    if (ruleError) {
        showText(errorAlert, ruleError);
        return;
    }
    
    if (newPassword !== confirmPassword) {
        showText(errorAlert, t('ui_password.mismatch'));
        return;
    }
    
    if (oldPassword === newPassword) {
        showText(errorAlert, t('ui_password.same_as_old'));
        return;
    }
    
    submitBtn.disabled = true;
    submitBtn.textContent = t('ui_password.submitting');
    // After success the button stays disabled until the redirect
    let changed = false;
    
    try {
        const response = await fetch(`${API_URL}/auth/change-password`, {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Authorization': `Bearer ${authToken}`
            },
            body: JSON.stringify({
                old_password: oldPassword,
                new_password: newPassword
            })
        });
        
        const body = await response.json().catch(() => null);
        
        if (response.ok && body) {
            changed = true;
            showText(successAlert, t('ui_password.change_success'));
            
            // Depending on the role to the portal or the planner
            setTimeout(async () => {
                try {
                    const userResponse = await fetch(`${API_URL}/auth/me`, {
                        headers: {
                            'Authorization': `Bearer ${authToken}`
                        }
                    });
                    
                    if (userResponse.ok) {
                        const { user } = responseData(await userResponse.json());
                        window.location.href = user.role === 'employee' ? 'employee.html' : 'index.php';
                    } else {
                        window.location.href = 'login.html';
                    }
                } catch {
                    window.location.href = 'login.html';
                }
            }, 2000);
        } else {
            showText(errorAlert, errorOf(body).message || SERVER_ERROR);
        }
    } catch (error) {
        console.error('Password change error:', error);
        showText(errorAlert, t('ui_password.network_error'));
    } finally {
        if (!changed) {
            submitBtn.disabled = false;
            submitBtn.textContent = t('ui_password.submit');
        }
    }
});

document.getElementById('logout-btn').addEventListener('click', async () => {
    try {
        await fetch(`${API_URL}/auth/logout`, {
            method: 'POST',
            headers: {
                'Authorization': `Bearer ${authToken}`
            }
        });
    } catch (error) {
        console.error('Logout error:', error);
    }
    
    localStorage.removeItem('auth_token');
    sessionStorage.removeItem('auth_token');
    window.location.href = 'login.html';
});
