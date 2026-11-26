/**
 * Availability dialog: manages the availability rules of an employee
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { formatDate } from '../../core/utils.js';
import { showAlert, showConfirm } from '../dialogs.js';
import { getRuleSummary } from '../../services/verfuegbarkeitsregeln.js';
import { loadAvailabilityRules } from '../../core/laden.js';
import { renderRules } from '../../modules/regeln/regeln.js';
import { t, tHtml } from '../../core/i18n.js';

// Employee whose rules are shown
let currentEmployeeId = null;

/**
 * Opens the rules of an employee. From the rules tab with an employee select
 * (`employeeId` may then be missing). Once the promise resolves, the rules are
 * loaded and the dialog is open, so the caller can open a rule for editing.
 */
export async function openAvailabilityModal(employeeId, employeeName, fromRulesTab = false) {
    const selector = document.getElementById('verf-mitarbeiter-selector');

    document.getElementById('verfuegbarkeit-form').hidden = true;
    document.getElementById('form-verfuegbarkeit').reset();
    document.getElementById('verf-id').value = '';

    if (fromRulesTab) {
        selector.hidden = false;

        const dropdown = document.getElementById('verf-mitarbeiter-dropdown');
        dropdown.innerHTML = `<option value="">${tHtml('ui_employees.availability_choose_employee')}</option>`;
        data.employees
            .filter(m => !m.can_lead)
            .sort((a, b) => a.name.localeCompare(b.name))
            .forEach(m => {
                const option = document.createElement('option');
                option.value = m.id;
                option.textContent = m.name;
                if (m.id === employeeId) {
                    option.selected = true;
                }
                dropdown.appendChild(option);
            });

        // Preselect the given employee, otherwise none yet
        const employee = employeeId ? data.employees.find(m => m.id === employeeId) : null;
        await showEmployee(employee?.id, employee?.name);
    } else {
        // From the employee dialog: no select, fixed name
        selector.hidden = true;
        await showEmployee(employeeId, employeeName);
    }

    const modal = document.getElementById('modal-verfuegbarkeiten');
    modal.classList.add('active');
    modal.classList.add('modal-stacked'); // above the employee dialog

    const modalContent = modal.querySelector('.modal-content');
    if (modalContent) {
        modalContent.scrollTop = 0;
    }
}

/**
 * Shows name and rules of the employee; without one a hint to choose one.
 * New rules belong to this employee.
 */
async function showEmployee(employeeId, name) {
    currentEmployeeId = employeeId || null;
    document.getElementById('verf-mitarbeiter-id').value = employeeId || '';
    document.getElementById('verfuegbarkeit-mitarbeiter-name').textContent = name || '';
    document.getElementById('verfuegbarkeit-fuer').hidden = !employeeId;

    if (employeeId) {
        await loadEmployeeRules(employeeId);
    } else {
        document.getElementById('verfuegbarkeit-list').innerHTML = `<p class="ma-empty is-roomy">${tHtml('ui_employees.availability_select_first')}</p>`;
    }
}

function closeAvailabilityModal() {
    document.getElementById('modal-verfuegbarkeiten').classList.remove('active');
}

async function loadEmployeeRules(employeeId) {
    try {
        const rules = await api.get(`availability-rules?employee_id=${employeeId}`);
        renderRuleCards(rules);
    } catch (error) {
        console.error('Failed to load availability rules:', error);
        if (!error.alreadyShown) await showAlert(t('ui_employees.availability_load_error'));
    }
}

function renderRuleCards(rules) {
    const container = document.getElementById('verfuegbarkeit-list');

    if (!rules || rules.length === 0) {
        container.innerHTML = `<p class="ma-empty is-roomy">${tHtml('ui_employees.availability_none')}</p>`;
        return;
    }

    container.innerHTML = '';

    rules.forEach(rule => {
        const card = document.createElement('div');
        card.className = rule.active ? 'rule-card' : 'rule-card is-inactive';

        const header = document.createElement('div');
        header.className = 'rule-card-head';

        const typeInfo = document.createElement('div');
        typeInfo.className = 'u-grow';

        const summary = getRuleSummary(rule);
        const summaryEl = document.createElement('div');
        summaryEl.className = 'rule-card-title';
        summaryEl.textContent = summary;
        typeInfo.appendChild(summaryEl);

        const badgesEl = document.createElement('div');
        badgesEl.className = 'rule-card-badges';

        const availabilityBadge = document.createElement('span');
        availabilityBadge.className = rule.only_available ? 'rule-badge is-available' : 'rule-badge is-unavailable';
        availabilityBadge.textContent = rule.only_available ? t('ui_employees.availability_badge_available') : t('ui_employees.availability_badge_not_available');
        badgesEl.appendChild(availabilityBadge);

        const strictnessBadge = document.createElement('span');
        strictnessBadge.className = rule.strictness === 'hard' ? 'rule-badge is-hard' : 'rule-badge is-soft';
        strictnessBadge.textContent = rule.strictness === 'hard' ? t('ui_employees.availability_badge_hard') : t('ui_employees.availability_badge_soft');
        badgesEl.appendChild(strictnessBadge);

        if (!rule.active) {
            const activeBadge = document.createElement('span');
            activeBadge.className = 'rule-badge is-inactive';
            activeBadge.textContent = t('ui_employees.status_inactive');
            badgesEl.appendChild(activeBadge);
        }

        typeInfo.appendChild(badgesEl);

        if (rule.description) {
            const descEl = document.createElement('div');
            descEl.className = 'rule-card-description';
            descEl.textContent = rule.description;
            typeInfo.appendChild(descEl);
        }

        if (rule.valid_from || rule.valid_until) {
            const validEl = document.createElement('div');
            validEl.className = 'rule-card-validity';
            let validText;
            if (rule.valid_from && rule.valid_until) {
                validText = t('ui_employees.availability_valid_range', { from: formatDate(rule.valid_from), to: formatDate(rule.valid_until) });
            } else if (rule.valid_from) {
                validText = t('ui_employees.availability_valid_since', { from: formatDate(rule.valid_from) });
            } else {
                validText = t('ui_employees.availability_valid_until_date', { to: formatDate(rule.valid_until) });
            }
            validEl.textContent = validText;
            typeInfo.appendChild(validEl);
        }

        header.appendChild(typeInfo);

        const actionsEl = document.createElement('div');
        actionsEl.className = 'u-flex u-gap-6';

        const btnToggle = document.createElement('button');
        btnToggle.className = 'btn-icon';
        btnToggle.title = rule.active ? t('ui_employees.deactivate') : t('ui_employees.activate');
        btnToggle.innerHTML = rule.active ?
            `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <circle cx="12" cy="12" r="10"/>
                <line x1="4.93" y1="4.93" x2="19.07" y2="19.07"/>
            </svg>` :
            `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
                <polyline points="20 6 9 17 4 12"/>
            </svg>`;
        btnToggle.addEventListener('click', () => toggleRule(rule.id));
        actionsEl.appendChild(btnToggle);

        const btnEdit = document.createElement('button');
        btnEdit.className = 'btn-icon';
        btnEdit.title = t('ui_employees.edit');
        btnEdit.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <path d="M11 4H4a2 2 0 00-2 2v14a2 2 0 002 2h14a2 2 0 002-2v-7"/>
            <path d="M18.5 2.5a2.121 2.121 0 013 3L12 15l-4 1 1-4 9.5-9.5z"/>
        </svg>`;
        btnEdit.addEventListener('click', () => editAvailabilityRule(rule));
        actionsEl.appendChild(btnEdit);

        const btnDelete = document.createElement('button');
        btnDelete.className = 'btn-icon';
        btnDelete.title = t('ui_employees.delete');
        btnDelete.innerHTML = `<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <polyline points="3 6 5 6 21 6"/>
            <path d="M19 6v14a2 2 0 01-2 2H7a2 2 0 01-2-2V6m3 0V4a2 2 0 012-2h4a2 2 0 012 2v2"/>
            <line x1="10" y1="11" x2="10" y2="17"/>
            <line x1="14" y1="11" x2="14" y2="17"/>
        </svg>`;
        btnDelete.addEventListener('click', () => deleteRule(rule.id));
        actionsEl.appendChild(btnDelete);

        header.appendChild(actionsEl);
        card.appendChild(header);
        container.appendChild(card);
    });
}

export function editAvailabilityRule(rule) {

    document.getElementById('verfuegbarkeit-form').hidden = false;

    document.getElementById('verf-id').value = rule.id;
    document.getElementById('verf-typ').value = rule.kind;

    document.querySelectorAll('.verf-wochentag-checkbox').forEach(cb => cb.checked = false);

    // weekdays is a comma-separated string
    if (rule.weekdays) {
        const weekdayList = rule.weekdays.split(',');
        weekdayList.forEach(wt => {
            const checkbox = document.querySelector(`.verf-wochentag-checkbox[value="${wt.trim()}"]`);
            if (checkbox) checkbox.checked = true;
        });
    }

    document.getElementById('verf-zeit-von').value = rule.start_time || '';
    document.getElementById('verf-zeit-bis').value = rule.end_time || '';
    document.getElementById('verf-ist-verfuegbar').value = rule.only_available;
    document.getElementById('verf-regel-typ').value = rule.strictness;
    document.getElementById('verf-beschreibung').value = rule.description || '';
    document.getElementById('verf-gueltig-von').value = rule.valid_from || '';
    document.getElementById('verf-gueltig-bis').value = rule.valid_until || '';
    document.getElementById('verf-aktiv').checked = rule.active == 1;

    updateRuleFieldVisibility();

    // Scroll to the form inside the dialog
    const modalContent = document.querySelector('#modal-verfuegbarkeiten .modal-content');
    const form = document.getElementById('verfuegbarkeit-form');
    if (modalContent && form) {
        const formPosition = form.offsetTop;
        modalContent.scrollTo({ top: formPosition - 20, behavior: 'smooth' });
    }
}

/**
 * After a change: reload the rules for planning and checks, redraw the list
 * in the dialog and the rules tab
 */
async function afterChange() {
    await loadAvailabilityRules();
    await loadEmployeeRules(currentEmployeeId);
    if (document.getElementById('tab-regeln')?.classList.contains('active')) {
        renderRules();
    }
}

async function toggleRule(ruleId) {
    try {
        await api.put(`availability-rules/${ruleId}/toggle`);
        await afterChange();
    } catch (error) {
        console.error('Failed to toggle rule:', error);
        if (!error.alreadyShown) await showAlert(t('ui_employees.availability_toggle_error'));
    }
}

async function deleteRule(ruleId) {
    if (!await showConfirm(t('ui_employees.availability_delete_confirm'))) return;

    try {
        await api.delete(`availability-rules/${ruleId}`);
        await afterChange();
    } catch (error) {
        console.error('Failed to delete rule:', error);
        if (!error.alreadyShown) await showAlert(t('ui_employees.availability_delete_error'));
    }
}

function updateRuleFieldVisibility() {
    const kind = document.getElementById('verf-typ').value;

    document.getElementById('verf-wochentage-group').hidden = kind !== 'weekday' && kind !== 'time_window';
    document.getElementById('verf-zeitraum-group').hidden = kind !== 'time_window';
}

async function saveRule(e) {
    e.preventDefault();

    const ruleId = document.getElementById('verf-id').value;
    const kind = document.getElementById('verf-typ').value;

    // Without an employee the server would reject employee_id=null with a
    // confusing second dialog
    if (!currentEmployeeId) {
        await showAlert(t('ui_employees.availability_select_first'));
        return;
    }

    const selectedWeekdays = Array.from(document.querySelectorAll('.verf-wochentag-checkbox:checked'))
        .map(cb => cb.value);

    if (selectedWeekdays.length === 0) {
        await showAlert(t('ui_employees.availability_weekday_required'));
        return;
    }

    const ruleData = {
        employee_id: currentEmployeeId,
        kind,
        weekdays: selectedWeekdays,  // array; the server stores a comma-separated string
        start_time: document.getElementById('verf-zeit-von').value || null,
        end_time: document.getElementById('verf-zeit-bis').value || null,
        only_available: parseInt(document.getElementById('verf-ist-verfuegbar').value),
        strictness: document.getElementById('verf-regel-typ').value,
        description: document.getElementById('verf-beschreibung').value || null,
        valid_from: document.getElementById('verf-gueltig-von').value || null,
        valid_until: document.getElementById('verf-gueltig-bis').value || null,
        active: document.getElementById('verf-aktiv').checked ? 1 : 0
    };

    try {
        let result;
        if (ruleId) {
            result = await api.put(`availability-rules/${ruleId}`, ruleData);
        } else {
            result = await api.post('availability-rules', ruleData);
        }

        document.getElementById('verfuegbarkeit-form').hidden = true;
        document.getElementById('form-verfuegbarkeit').reset();
        document.getElementById('verf-id').value = '';

        await afterChange();

        // Shifts already planned that violate the rule
        if (result && result.warning && result.warning.kind === 'shift_conflict') {
            const warning = result.warning;
            const weekList = warning.affected_weeks.join(', ');

            await showAlert(
                `${t('ui_employees.conflict_title')}\n\n` +
                `${warning.message}\n\n` +
                `${t('ui_employees.future_weeks', { weeks: weekList })}\n` +
                `${t('ui_employees.conflict_shift_count', { count: warning.shift_count })}\n\n` +
                t('ui_employees.conflict_adjust')
            );
        }

    } catch (error) {
        console.error('Failed to save rule:', error);
        // No second generic dialog if api.js already reported the error
        if (!error?.alreadyShown) {
            await showAlert(t('ui_employees.availability_save_error'));
        }
    }
}

if (document.getElementById('add-verfuegbarkeit-regel')) {
    document.getElementById('add-verfuegbarkeit-regel').addEventListener('click', () => {
        const form = document.getElementById('form-verfuegbarkeit');
        if (form) form.reset();
        const ruleIdField = document.getElementById('verf-id');
        if (ruleIdField) ruleIdField.value = '';
        const employeeIdField = document.getElementById('verf-mitarbeiter-id');
        if (employeeIdField) employeeIdField.value = currentEmployeeId;
        const activeField = document.getElementById('verf-aktiv');
        if (activeField) activeField.checked = true;

        const ruleForm = document.getElementById('verfuegbarkeit-form');
        if (ruleForm) ruleForm.hidden = false;

        updateRuleFieldVisibility();
    });
}

if (document.getElementById('close-verfuegbarkeit-modal')) {
    document.getElementById('close-verfuegbarkeit-modal').addEventListener('click', closeAvailabilityModal);
}

if (document.getElementById('cancel-verfuegbarkeit-form')) {
    document.getElementById('cancel-verfuegbarkeit-form').addEventListener('click', () => {
        const ruleForm = document.getElementById('verfuegbarkeit-form');
        if (ruleForm) ruleForm.hidden = true;
        const form = document.getElementById('form-verfuegbarkeit');
        if (form) form.reset();
        const ruleIdField = document.getElementById('verf-id');
        if (ruleIdField) ruleIdField.value = '';
    });
}

// Another employee chosen in the select: show their rules
document.getElementById('verf-mitarbeiter-dropdown')?.addEventListener('change', async (e) => {
    const employee = data.employees.find(m => m.id === e.target.value);
    await showEmployee(employee?.id, employee?.name);
});

if (document.getElementById('verf-typ')) {
    document.getElementById('verf-typ').addEventListener('change', updateRuleFieldVisibility);
}

if (document.getElementById('form-verfuegbarkeit')) {
    document.getElementById('form-verfuegbarkeit').addEventListener('submit', saveRule);
}

// A click on the backdrop closes the dialog
if (document.getElementById('modal-verfuegbarkeiten')) {
    document.getElementById('modal-verfuegbarkeiten').addEventListener('click', (e) => {
        if (e.target.id === 'modal-verfuegbarkeiten') {
            closeAvailabilityModal();
        }
    });
}
