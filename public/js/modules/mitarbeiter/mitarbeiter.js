/**
 * Employees module
 *
 * Entry point for app.js. The functions are split by topic:
 * liste.js (filters and table), dialog.js (employee dialog),
 * speichern.js, aktionen.js (delete, anonymize), benutzerkonto.js,
 * kontingente.js and zustand.js (user accounts).
 */

import { loadUsersData } from './zustand.js';
import { initializeEmployeeFilters, renderEmployees, showEmployeesWithAccounts } from './liste.js';
import {
    openEmployeeModal,
    closeEmployeeModal,
    selectAllWorkDays,
    selectWeekdays,
    clearAllWorkDays,
    toggleHolidayStrictOption
} from './dialog.js';
import { saveEmployee } from './speichern.js';

export default {
    openEmployeeModal,
    closeEmployeeModal,
    saveEmployee,
    renderEmployees,
    showEmployeesWithAccounts,
    selectAllWorkDays,
    selectWeekdays,
    clearAllWorkDays,
    toggleHolidayStrictOption,
    initializeEmployeeFilters,
    loadUsersData
};
