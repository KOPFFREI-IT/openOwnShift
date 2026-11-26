/**
 * Employees: dialog
 *
 * Opens and fills the employee dialog (create and edit): work days, public
 * holidays, hours and quick actions. Saving lives in speichern.js.
 */

import { data } from '../../core/data.js';
import { openAbsenceModal } from '../abwesenheiten/abwesenheiten.js';
import { openAvailabilityModal } from '../../ui/modals/verfuegbarkeiten.js';
import { openResetPasswordModal } from '../../ui/modals/password-reset.js';
import { accountOfEmployee } from './zustand.js';
import {
    usernameFromName,
    bindPasswordCheck,
    loadPasswordRequirements,
    invitationDefault,
    sendInvitationEmail
} from './benutzerkonto.js';
import { loadEmployeeAllowances } from './kontingente.js';
import { anonymizeEmployee } from './aktionen.js';
import { ROLE_GROUPS, applyRoles, currentUser, hasRole } from '../../core/rollen.js';
import { bindOnce, escapeAttr, escapeHtml, formatLocalDate, formatHours } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

export const isAdmin = () => hasRole(ROLE_GROUPS.ADMIN);

const WEEKDAYS_MON_FRI = [1, 2, 3, 4, 5];

// The employee currently open (null when creating) and their user account
let current = { id: null, employee: null, account: null };

const field = (id) => document.getElementById(id);

export function openEmployeeModal(id = null) {
    const modal = field('modal-mitarbeiter');
    const form = field('form-mitarbeiter');
    bindDialog(modal);

    form.reset();
    form.dataset.editId = id || '';

    const employee = id ? data.employees.find(m => m.id === id) : null;
    current = { id, employee, account: id ? accountOfEmployee(id) : null };

    fillAreas(employee?.area_ids || []);
    fillQualifications(employee?.qualifications || []);
    field('mitarbeiter-konto-titel').textContent = t('ui_employees.account_title');

    if (employee) {
        fillForEdit(employee, current.account);
    } else {
        fillForCreate();
    }

    // Area manager: managed areas, preselected with the employee's areas when created
    fillAreas(current.account?.area_permissions || employee?.area_ids || [], 'leitung-bereiche');
    showManagedAreas();
    applyRoles(modal);

    updateHoursPreview();
    loadPasswordRequirements();

    modal.classList.add('active');
}

export function closeEmployeeModal() {
    field('modal-mitarbeiter').classList.remove('active');
}

/**
 * Checkboxes of all areas in `containerId`, the given ones checked
 */
function fillAreas(selected, containerId = 'bereiche-checkboxes') {
    const container = field(containerId);
    container.innerHTML = '';

    data.areas.forEach(b => {
        const label = document.createElement('label');

        const checkbox = document.createElement('input');
        checkbox.type = 'checkbox';
        checkbox.value = b.id;
        checkbox.checked = selected.some(bid => String(bid) === String(b.id));

        label.appendChild(checkbox);
        label.appendChild(document.createTextNode(b.name));
        container.appendChild(label);
    });
}

/**
 * Qualifications with expiry date; inactive ones only if the employee has them.
 * The section stays hidden while no qualifications exist.
 */
function fillQualifications(assigned) {
    const validUntil = new Map(assigned.map(q => [q.id, q.valid_until]));
    const list = data.qualifications.filter(q => q.active || validUntil.has(q.id));
    field('qualifikationen-group').hidden = list.length === 0;
    const today = formatLocalDate(new Date());
    field('qualifikationen-checkboxes').innerHTML = list.map(q => {
        const until = validUntil.get(q.id) || '';
        const expired = until && until < today ? ` <span class="qualification-expired">${tHtml('ui_employees.qualification_expired')}</span>` : '';
        return `
            <div class="qualification-row">
                <label>
                    <input type="checkbox" class="qualifikation-checkbox" value="${escapeAttr(q.id)}"${validUntil.has(q.id) ? ' checked' : ''}>
                    ${escapeHtml(q.name)}${q.required ? ` <small class="u-muted">${tHtml('ui_employees.qualification_required')}</small>` : ''}
                </label>
                <input type="date" class="qualifikation-bis" data-id="${escapeAttr(q.id)}" value="${escapeAttr(until)}" title="${tHtml('ui_employees.qualification_valid_until')}">${expired}
            </div>`;
    }).join('');
}

/** Qualifications from the dialog for the API */
export function selectedQualifications() {
    return Array.from(document.querySelectorAll('#qualifikationen-checkboxes .qualifikation-checkbox:checked')).map(cb => ({
        id: Number(cb.value),
        valid_until: document.querySelector(`#qualifikationen-checkboxes .qualifikation-bis[data-id="${cb.value}"]`)?.value || null
    }));
}

/** The managed areas are shown only for the area manager role */
function showManagedAreas() {
    field('leitung-bereiche-group').hidden = field('input-rolle').value !== 'area_manager';
}

function fillForEdit(employee, user) {
    field('modal-mitarbeiter-title').textContent = t('ui_employees.dialog_edit');
    field('input-name').value = employee.name;
    setHoursFields(employee.weekly_hours);
    field('input-email').value = employee.email || '';
    field('input-geburtsdatum').value = employee.birth_date || '';
    field('input-jahresurlaub').value = employee.annual_leave_days ?? '';
    field('input-can-lead').checked = employee.can_lead || false;
    field('input-aktiv').checked = employee.active !== false;

    // Without work days, all days are checked
    const days = employee.work_days?.length ? employee.work_days : null;
    workDayCheckboxes().forEach(cb => cb.checked = !days || days.map(Number).includes(Number(cb.value)));
    field('input-arbeitstage-hart').checked = employee.work_days_strict !== false;

    field('input-feiertage-verfuegbar').checked = employee.works_holidays !== false;
    field('input-feiertage-hart').checked = employee.works_holidays_strict === true;
    toggleHolidayStrictOption();

    const usernameInput = field('input-username');
    const passwordInput = field('input-password');
    const invitationGroup = field('invitation-email-group');
    usernameInput.required = false;
    passwordInput.required = false; // only needed when an account is created
    field('skip-user-group').hidden = true; // only when creating

    if (user) {
        // Existing account: shown, not editable
        usernameInput.value = user.username;
        usernameInput.disabled = true;
        field('input-rolle').value = user.role;
        // Only admins change the role of an existing account
        field('input-rolle').disabled = !isAdmin();
        field('password-fields-new').hidden = true;
        invitationGroup.hidden = true;
    } else {
        // No account yet: allow creating one
        usernameInput.value = '';
        usernameInput.disabled = false;
        field('input-rolle').value = 'employee';
        field('input-rolle').disabled = false;
        field('password-fields-new').hidden = false;
        field('mitarbeiter-konto-titel').innerHTML = `${tHtml('ui_employees.account_title')} <span class="account-missing">${tHtml('ui_employees.account_missing')}</span>`;
        usernameInput.placeholder = t('ui_employees.username_placeholder_optional');
        passwordInput.placeholder = t('ui_employees.optional');

        // Offer the invitation only with an email address
        invitationGroup.hidden = !employee.email;
        invitationDefault().then(on => { field('input-send-invitation-email').checked = on; });
    }
    field('user-account-fields').hidden = false;

    // Quick actions
    field('quick-add-abwesenheit').hidden = false;
    field('quick-verfuegbarkeiten').hidden = false;
    // Only admins set passwords (planners send an invitation with a new password)
    field('quick-reset-password').hidden = !(user && isAdmin());
    field('quick-reset-password').disabled = false;
    field('quick-send-invitation').hidden = !(user && employee.email);

    // Anonymizing: admins only, and only once
    const isAnonymized = employee.anonymized === true;
    field('btn-anonymize-mitarbeiter').hidden = !(isAdmin() && !isAnonymized);

    // Status, annual leave and allowances are up to admin and planner
    const isAreaManager = currentUser()?.role === 'area_manager';
    field('input-aktiv').disabled = isAreaManager;
    field('input-jahresurlaub').disabled = isAreaManager;
    field('section-kontingent').hidden = isAreaManager;
    // Invitation and password reset go to this address: with an account only admin
    // and planner change it, the area manager only sees it (the server checks too)
    const emailLocked = isAreaManager && Boolean(user);
    field('input-email').disabled = emailLocked;
    field('input-email').title = emailLocked ? t('ui_employees.email_locked_area_manager') : '';
    if (!isAreaManager) loadEmployeeAllowances(employee.id);
}

function fillForCreate() {
    field('modal-mitarbeiter-title').textContent = t('ui_employees.dialog_add');
    field('input-email').value = '';
    field('input-email').disabled = false;
    field('input-email').title = '';
    field('input-geburtsdatum').value = '';
    field('input-jahresurlaub').value = '';
    field('input-can-lead').checked = false;
    field('input-aktiv').checked = true;
    field('input-username').disabled = false;
    field('input-username').value = '';
    field('input-rolle').value = 'employee';
    field('input-rolle').disabled = false;

    field('section-kontingent').hidden = true;
    field('input-aktiv').disabled = false;
    field('input-jahresurlaub').disabled = false;

    field('password-fields-new').hidden = false;
    field('user-account-fields').hidden = false;
    field('skip-user-group').hidden = false;

    // No quick actions while creating
    ['quick-reset-password', 'quick-send-invitation', 'quick-add-abwesenheit', 'quick-verfuegbarkeiten', 'btn-anonymize-mitarbeiter']
        .forEach(id => { field(id).hidden = true; });

    field('input-skip-user-creation').checked = false;
    updateUserFieldsVisibility();

    // Default: works on public holidays, so the strict option is hidden
    field('input-feiertage-verfuegbar').checked = true;
    field('input-feiertage-hart').checked = false;
    toggleHolidayStrictOption();

    // Offer the invitation only once an email address is entered
    invitationDefault().then(on => { field('input-send-invitation-email').checked = on; });
    updateInvitationEmailVisibility();
}

/**
 * Without a user account: hide the account fields, nothing required
 */
function updateUserFieldsVisibility() {
    const skipUser = field('input-skip-user-creation').checked;
    field('user-account-fields').hidden = skipUser;
    field('input-username').required = !skipUser;
    field('input-password').required = !skipUser;
}

function updateInvitationEmailVisibility() {
    const hasEmail = field('input-email').value.trim();
    const skipUser = field('input-skip-user-creation').checked;
    field('invitation-email-group').hidden = !(hasEmail && !skipUser);
}

/**
 * Listeners of the dialog, bound on first opening
 */
function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    modal.addEventListener('click', (e) => {
        const button = e.target.closest('button[data-action]');
        if (!button) return;
        const { id, employee, account } = current;
        switch (button.dataset.action) {
            case 'arbeitstage-alle': selectAllWorkDays(); break;
            case 'arbeitstage-werktage': selectWeekdays(); break;
            case 'arbeitstage-keine': clearAllWorkDays(); break;
            case 'passwort':
                if (account) openResetPasswordModal(account.id, account.username);
                break;
            case 'einladung':
                if (account && employee?.email) sendInvitationEmail(id, employee.name, employee.email);
                break;
            case 'abwesenheit':
                // Absence dialog on top of the employee dialog (base modal has 10100)
                openAbsenceModal(null, id);
                field('modal-abwesenheit').classList.add('modal-stacked');
                break;
            case 'verfuegbarkeiten':
                openAvailabilityModal(id, employee.name);
                break;
            case 'anonymisieren':
                anonymize(id, employee.name);
                break;
        }
    });

    field('input-feiertage-verfuegbar').addEventListener('change', toggleHolidayStrictOption);

    field('input-stunden-h').addEventListener('input', updateHoursPreview);
    field('input-stunden-h').addEventListener('change', updateHoursPreview);
    field('input-stunden-min').addEventListener('change', updateHoursPreview);

    // Suggest a username from the name
    field('input-name').addEventListener('input', (e) => {
        const usernameInput = field('input-username');
        if (!current.id) {
            // Creating: always follow the name, unless no account is created
            if (!field('input-skip-user-creation').checked) {
                usernameInput.value = usernameFromName(e.target.value);
            }
        } else if (!current.account && usernameInput.value === '') {
            // Editing without an account: only prefill an empty field
            usernameInput.value = usernameFromName(e.target.value);
        }
    });

    field('input-skip-user-creation').addEventListener('change', updateUserFieldsVisibility);
    field('input-rolle').addEventListener('change', showManagedAreas);
    // Offer the invitation once an address is entered (only while there is no account)
    field('input-email').addEventListener('input', () => {
        if (!current.account) updateInvitationEmailVisibility();
    });

    bindPasswordCheck();
}

async function anonymize(id, name) {
    if (await anonymizeEmployee(id, name)) {
        closeEmployeeModal();
    }
}

// === Hours ===

/**
 * Sets the hour fields (h + min) from a decimal value, e.g. 27.75 → 27h 45min
 */
function setHoursFields(decimalHours) {
    const hours = Math.floor(decimalHours);
    const minutes = Math.round((decimalHours - hours) * 60);

    field('input-stunden-h').value = hours;
    field('input-stunden-min').value = minutes;
}

/**
 * Reads the hour fields as a decimal value, e.g. 27h 45min → 27.75
 */
export function getHoursFromFields() {
    const hours = parseInt(field('input-stunden-h').value) || 0;
    const minutes = parseInt(field('input-stunden-min').value) || 0;
    return hours + (minutes / 60);
}

/**
 * Updates the preview "= 27,75h" and checks the value
 */
function updateHoursPreview() {
    const decimal = getHoursFromFields();
    const preview = field('stunden-preview');
    if (preview) {
        preview.textContent = t('ui_employees.hours_preview', {
            hours: formatHours(decimal)
        });
    }
    validateHours(decimal);
}

/**
 * Warns about unusually high or invalid hours
 */
function validateHours(decimal) {
    const validationMsg = field('stunden-validation-msg');
    const hoursInput = field('input-stunden-h');

    if (!validationMsg) return;

    const max = 60;

    if (decimal > max) {
        validationMsg.textContent = t('ui_employees.hours_max', { max });
        validationMsg.classList.remove('is-warning');
        validationMsg.hidden = false;
        hoursInput?.classList.remove('is-warning');
        hoursInput?.classList.add('is-error');
    } else if (decimal > 45) {
        validationMsg.textContent = t('ui_employees.hours_high', { hours: decimal.toFixed(2).replace('.', ',') });
        validationMsg.classList.add('is-warning');
        validationMsg.hidden = false;
        hoursInput?.classList.remove('is-error');
        hoursInput?.classList.add('is-warning');
    } else {
        validationMsg.hidden = true;
        hoursInput?.classList.remove('is-error', 'is-warning');
    }
}

// === Work days and public holidays ===

function workDayCheckboxes() {
    return document.querySelectorAll('.arbeitstag-checkbox');
}

export function selectAllWorkDays() {
    workDayCheckboxes().forEach(cb => cb.checked = true);
}

export function selectWeekdays() {
    workDayCheckboxes().forEach(cb => cb.checked = WEEKDAYS_MON_FRI.includes(Number(cb.value)));
}

export function clearAllWorkDays() {
    workDayCheckboxes().forEach(cb => cb.checked = false);
}

/**
 * The strict holiday restriction only exists if the employee does not work
 * on public holidays
 */
export function toggleHolidayStrictOption() {
    const available = field('input-feiertage-verfuegbar').checked;
    field('feiertag-hart-container').hidden = available;
    if (available) {
        field('input-feiertage-hart').checked = false;
    }
}
