/**
 * Employees: saving
 *
 * Creates an employee together with the user account or saves changes, then
 * offers to recalculate the affected absences.
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';
import { escapeHtml, formatDate, generateId, weekdayName } from '../../core/utils.js';
import { showAlert, showConfirm } from '../../ui/dialogs.js';
import { accountOfEmployee } from './zustand.js';
import { closeEmployeeModal, getHoursFromFields, selectedQualifications, isAdmin } from './dialog.js';
import { loadEmployees } from '../../core/laden.js';
import { showEmployeesWithAccounts } from './liste.js';
import { statusText } from '../../core/abwesenheitsstatus.js';
import { t, tHtml } from '../../core/i18n.js';
import { currentUser } from '../../core/rollen.js';

export async function saveEmployee(e) {
    e.preventDefault();
    const form = e.target;
    const editId = form.dataset.editId;
    
    const selectedAreas = Array.from(document.querySelectorAll('#bereiche-checkboxes input:checked'))
        .map(cb => cb.value);
    // An area manager only sees their own areas; assignments to areas of
    // other managers are kept
    if (currentUser()?.role === 'area_manager') {
        const shown = new Set(data.areas.map(b => String(b.id)));
        const previous = (editId && data.employees.find(m => m.id === editId)?.area_ids) || [];
        selectedAreas.push(...previous.filter(b => !shown.has(String(b))));
    }

    const selectedWorkDays = Array.from(document.querySelectorAll('.arbeitstag-checkbox:checked'))
        .map(cb => Number(cb.value));

    const employee = {
        id: editId || generateId(),
        name: document.getElementById('input-name').value,
        weekly_hours: getHoursFromFields(),
        email: document.getElementById('input-email').value || null,
        birth_date: document.getElementById('input-geburtsdatum').value || null,
        annual_leave_days: document.getElementById('input-jahresurlaub').value === ''
            ? null
            : parseFloat(document.getElementById('input-jahresurlaub').value),
        area_ids: selectedAreas,
        qualifications: selectedQualifications(),
        can_lead: document.getElementById('input-can-lead').checked,
        active: document.getElementById('input-aktiv').checked,
        work_days: selectedWorkDays,
        work_days_strict: document.getElementById('input-arbeitstage-hart').checked,
        works_holidays: document.getElementById('input-feiertage-verfuegbar').checked,
        works_holidays_strict: document.getElementById('input-feiertage-hart').checked
    };

    const skipUserCreation = document.getElementById('input-skip-user-creation')?.checked ?? false;
    const username = document.getElementById('input-username').value;
    const role = document.getElementById('input-rolle').value;
    // Managed areas, only for an area manager; only an admin may assign them
    const choosesManagedAreas = isAdmin() && role === 'area_manager';
    const managedAreas = choosesManagedAreas
        ? Array.from(document.querySelectorAll('#leitung-bereiche input:checked')).map(cb => cb.value)
        : [];
    if (choosesManagedAreas && managedAreas.length === 0) {
        await showAlert(t('ui_employees.area_manager_needs_area'));
        return;
    }
    const password = document.getElementById('input-password').value;
    // A new account needs both username and password
    const createsAccount = !skipUserCreation && !(editId && accountOfEmployee(editId));
    if (createsAccount && Boolean(username) !== Boolean(password)) {
        await showAlert(username
            ? t('ui_employees.account_needs_password')
            : t('ui_employees.account_needs_username'));
        return;
    }
    const mustChange = document.getElementById('input-must-change-password')?.checked ?? true;
    // Invite only if the option is offered (visible) and checked
    const invitation = document.getElementById('input-send-invitation-email');
    const sendInvitationEmail = Boolean(invitation?.checked && invitation.offsetParent);

    try {
        let employeeResult = null;
        if (editId) {
            employeeResult = await api.put(`employees/${editId}`, employee);

            // Only admins may change the account's role; the server takes over the email
            const existingUser = accountOfEmployee(editId);
            if (existingUser) {
                const previous = (existingUser.area_permissions || []).map(String).sort().join(',');
                const areasChanged = role === 'area_manager' && previous !== [...managedAreas].sort().join(',');
                if (isAdmin() && (role !== existingUser.role || areasChanged)) {
                    await api.put(`users/${existingUser.id}`, {
                        role: role,
                        email: employee.email,
                        active: existingUser.active,
                        area_permissions: managedAreas
                    });
                }
            } else if (username && password) {
                // No account yet, but username and password given: create one
                const createUserResult = await api.post(`employees/${editId}/create-user`, {
                    username: username,
                    password: password,
                    role: role,
                    area_permissions: managedAreas,
                    email: employee.email,
                    must_change_password: mustChange ? 1 : 0,
                    send_invitation_email: sendInvitationEmail
                });
                
                if (createUserResult?.warning) {
                    await showAlert('ℹ️ ' + createUserResult.warning);
                } else {
                    await showAlert(t('ui_employees.account_created'));
                }
            }
        } else {
            // One request; the server creates the account and sends the invitation
            const createData = {
                ...employee,
                skip_user_creation: skipUserCreation,
                username: skipUserCreation ? null : (username || null),
                password: skipUserCreation ? null : (password || null),
                role: role,
                area_permissions: managedAreas,
                must_change_password: mustChange ? 1 : 0,
                send_invitation_email: sendInvitationEmail
            };

            let result;
            try {
                result = await api.post('employees', createData);
            } catch (dupErr) {
                // Duplicate name: ask whether to create the employee anyway
                if (dupErr.code === 'duplicate_name') {
                    const confirmed = await showConfirm(
                        `${dupErr.message}\n\n${t('ui_employees.duplicate_confirm')}`
                    );
                    if (confirmed) {
                        createData.confirm_duplicate_name = true;
                        result = await api.post('employees', createData);
                    } else {
                        return;
                    }
                } else {
                    throw dupErr;
                }
            }

            // Partial failure, e.g. the email could not be sent
            if (result && result.warning) {
                await showAlert('ℹ️ ' + result.warning);
            }
        }

        await loadEmployees();
        await showEmployeesWithAccounts();
        closeEmployeeModal();
        
        // Update only: removed work days that are still planned
        if (employeeResult && employeeResult.warning && employeeResult.warning.kind === 'shift_conflict') {
            const warning = employeeResult.warning;
            const weekList = warning.affected_weeks.join(', ');
            const removedDays = warning.removed_weekdays ? warning.removed_weekdays.map(weekdayName).join(', ') : '';

            await showAlert(
                `${t('ui_employees.conflict_title')}\n\n` +
                `${warning.message}\n\n` +
                `${t('ui_employees.future_weeks', { weeks: weekList })}\n` +
                `${t('ui_employees.conflict_shift_count', { count: warning.shift_count })}\n` +
                (removedDays ? `${t('ui_employees.conflict_removed_days', { days: removedDays })}\n` : '') + '\n' +
                t('ui_employees.conflict_hint')
            );
        }

        if (employeeResult && employeeResult.recalc_preview && employeeResult.recalc_preview.length > 0) {
            await showRecalcDialog(editId, employeeResult.recalc_preview);
        }
    } catch (error) {
        console.error('Failed to save employee:', error);
        const errorMsg = error.message || t('ui_employees.save_failed');
        if (!error.alreadyShown) await showAlert('❌ ' + errorMsg);
    }
}

async function showRecalcDialog(employeeId, preview) {
    const totalDelta = preview.reduce((sum, v) => sum + v.delta, 0);
    const rows = preview.map(v => {
        const from = formatDate(v.start_date);
        const to = formatDate(v.end_date);
        const sign = v.delta > 0 ? '+' : '';
        return `<tr>
            <td>${escapeHtml(v.type_name)}</td>
            <td>${from} - ${to}</td>
            <td>${statusText({ status: v.status })}</td>
            <td class="u-text-right">${v.old_days}</td>
            <td class="u-text-right"><strong>${v.new_days}</strong></td>
            <td class="u-text-right ${v.delta > 0 ? 'recalc-delta-plus' : 'recalc-delta-minus'}">${sign}${v.delta}</td>
        </tr>`;
    }).join('');

    const deltaSign = totalDelta > 0 ? '+' : '';

    const modal = document.createElement('div');
    modal.className = 'modal-overlay recalc-overlay';
    modal.innerHTML = `
        <div class="modal-content">
            <h3>${tHtml('ui_employees.recalc_title')}</h3>
            <p class="recalc-intro">
                ${tHtml('ui_employees.recalc_affected').replace('{count}', `<strong>${preview.length}</strong>`)}
                ${tHtml('ui_employees.recalc_total').replace('{days}', `<strong>${tHtml('ui_employees.recalc_days', { days: deltaSign + totalDelta.toFixed(1) })}</strong>`)}
            </p>
            <div class="recalc-scroll">
                <table class="data-table recalc-table">
                    <thead><tr>
                        <th>${tHtml('ui_employees.recalc_type')}</th><th>${tHtml('ui_employees.recalc_period')}</th><th>${tHtml('ui_employees.recalc_status')}</th>
                        <th class="u-text-right">${tHtml('ui_employees.recalc_old')}</th><th class="u-text-right">${tHtml('ui_employees.recalc_new')}</th><th class="u-text-right">${tHtml('ui_employees.recalc_diff')}</th>
                    </tr></thead>
                    <tbody>${rows}</tbody>
                </table>
            </div>
            <div class="recalc-actions">
                <button id="recalc-cancel" class="btn btn-secondary">${tHtml('ui_employees.recalc_skip')}</button>
                <button id="recalc-confirm" class="btn btn-primary">${tHtml('ui_employees.recalc_confirm')}</button>
            </div>
        </div>
    `;

    document.body.appendChild(modal);

    return new Promise((resolve) => {
        modal.querySelector('#recalc-cancel').addEventListener('click', () => {
            modal.remove();
            resolve(false);
        });
        modal.querySelector('#recalc-confirm').addEventListener('click', async () => {
            const btn = modal.querySelector('#recalc-confirm');
            btn.disabled = true;
            btn.textContent = t('ui_employees.recalc_running');
            try {
                const result = await api.post(`employees/${employeeId}/recalculate-absences`);
                modal.remove();
                const n = result?.adjusted ?? 0;
                await showAlert(t('ui_employees.recalc_done', { count: n }));
                resolve(true);
            } catch (err) {
                console.error('[Employees] Recalculation failed:', err);
                modal.remove();
                resolve(false);
            }
        });
        modal.addEventListener('click', (e) => {
            if (e.target === modal) { modal.remove(); resolve(false); }
        });
    });
}
