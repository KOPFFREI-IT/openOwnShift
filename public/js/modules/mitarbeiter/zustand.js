/**
 * Employees: user accounts
 *
 * Holds the user accounts that belong to employees. The list shows username,
 * role and last login; the dialog and the password reset need the account
 * of an employee.
 */

import { api } from '../../core/api.js';

let usersData = [];

export async function loadUsersData() {
    try {
        usersData = await api.get('users');
    } catch (error) {
        console.error('Failed to load users:', error);
        usersData = [];
    }
}

export function getUsersData() {
    return usersData;
}

/**
 * User account of an employee (or undefined)
 */
export function accountOfEmployee(employeeId) {
    return usersData.find(u => u.employee_id === employeeId);
}
