/**
 * Controls by role
 *
 * Elements name the roles that may use them in data-rollen (separated by
 * spaces). For everyone else they are hidden; the backend still checks the
 * permission.
 */

import { t } from './i18n.js';

/** Display names of the roles (as Auth::ROLES) */
export const ROLE_NAMES = {
    admin: t('ui_app.role_admin'),
    planner: t('ui_app.role_planner'),
    area_manager: t('ui_app.role_area_manager'),
    leave_manager: t('ui_app.role_leave_manager'),
    employee: t('ui_app.role_employee')
};

/**
 * Role groups, the same as in api/core/BaseController.php
 * (99-tests/Unit/RollengruppenTest.php checks that they agree). Only for
 * showing and hiding: the server checks every action itself.
 */
export const ROLE_GROUPS = Object.freeze({
    ADMIN: ['admin'],
    PLANNER_ROLES: ['admin', 'planner'],
    SCHEDULING_ROLES: ['admin', 'planner', 'area_manager'],
    LEAVE_ALLOWANCE_ROLES: ['admin', 'planner', 'leave_manager'],
    MANAGING_ROLES: ['admin', 'planner', 'leave_manager', 'area_manager'],
});

/** The signed-in user (from auth.js, GET /auth/me), null before sign-in */
export const currentUser = () => window.auth?.getUser?.() ?? null;

/** Whether the signed-in user has one of the roles of a group from ROLE_GROUPS */
export const hasRole = (group) => group.includes(currentUser()?.role);

/** Can the person be assigned as shift lead? (field can_lead, true/1/'1') */
export const canLead = (person) => Boolean(Number(person?.can_lead));

export function applyRoles(root = document) {
    const role = currentUser()?.role;
    root.querySelectorAll('[data-rollen]').forEach((element) => {
        element.toggleAttribute('data-rolle-verborgen', !element.dataset.rollen.split(/\s+/).includes(role));
    });
}
