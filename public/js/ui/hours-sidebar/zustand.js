/**
 * Hours sidebar: state
 *
 * Display settings (remembered in localStorage) and the cache of the monthly
 * data from the server. The cache is valid for month, area filter and the
 * data version: after every write (assignment, shift, absence …) the sidebar
 * reloads the monthly figures.
 */

import { api } from '../../core/api.js';
import { currentWeek } from '../../core/data.js';
import { parseLocalDate } from '../../core/utils.js';
import { smartShiftsState } from '../../core/state.js';

export const sidebarState = {
    width: parseInt(localStorage.getItem('sidebarWidth')) || 380,
    searchQuery: '',
    sortBy: localStorage.getItem('sidebarSortBy') || 'utilization-desc',
    hideAbsent: localStorage.getItem('sidebarHideAbsent') === 'true',
    hideFullyUtilized: localStorage.getItem('sidebarHideFullyUtilized') === 'true',
    // Keys are data-section values and part of the localStorage keys
    sections: {
        mitarbeiter: localStorage.getItem('sidebarSectionMitarbeiter') !== 'false',
        leads: localStorage.getItem('sidebarSectionLeads') !== 'false'
    },
    isResizing: false,
    // Cache of the monthly data
    monthlyData: null,
    monthlyDataLoading: false,
    monthlyDataMonth: null,
    monthlyDataYear: null,
    monthlyDataKey: null // month, area filter and data version of the loaded data
};

/**
 * Month of the week shown. If the week spans two months (e.g. week 1), the
 * month that lies in the week's year counts.
 * @returns {{month: number, year: number}|null}
 */
export function monthOfWeek() {
    const dayInYear = (currentWeek.dates || [])
        .map(day => parseLocalDate(day.date))
        .find(d => d.getFullYear() === currentWeek.year);
    const targetDate = dayInYear || (currentWeek.dates?.[0]?.date ? parseLocalDate(currentWeek.dates[0].date) : null);
    if (!targetDate) return null;
    return { month: targetDate.getMonth() + 1, year: targetDate.getFullYear() };
}

/**
 * URL of the monthly data (actual, target, utilization) of a month, limited
 * to areas (empty list: all)
 */
export function monthlyReportUrl({ month, year }, areaIds = []) {
    const url = `reports/month?month=${month}&year=${year}`;
    return areaIds.length > 0 ? `${url}&area_ids=${areaIds.join(',')}` : url;
}

/**
 * Request for the monthly data by week shown, area filter and data version
 * (null without a loaded week)
 */
function monthlyRequest() {
    const target = monthOfWeek();
    if (!target) return null;
    const { month, year } = target;
    const areaIds = smartShiftsState.selectedAreaIds || [];
    const url = monthlyReportUrl(target, areaIds);
    const areas = areaIds.length > 0 ? [...areaIds].sort().join(',') : 'all';
    return { month, year, url, key: `${year}-${month}|${areas}|${api.writeCount}` };
}

function isCacheCurrent(request) {
    return !!sidebarState.monthlyData && sidebarState.monthlyDataKey === request?.key;
}

/**
 * Loads the monthly data (GET reports/month) for the month of the week shown
 * and the planner's area filter; current data is reused. If week, filter or
 * data version change while loading, it loads again. While a load is
 * running, the call returns null.
 */
export async function loadMonthlyData() {
    if (sidebarState.monthlyDataLoading) return null;

    try {
        sidebarState.monthlyDataLoading = true;
        let request;
        while ((request = monthlyRequest()) && !isCacheCurrent(request)) {
            const response = await api.get(request.url);
            sidebarState.monthlyData = response;
            sidebarState.monthlyDataMonth = request.month;
            sidebarState.monthlyDataYear = request.year;
            sidebarState.monthlyDataKey = request.key;
        }
        return request ? sidebarState.monthlyData : null;
    } catch (error) {
        // Leave no figures of another month or filter behind
        console.error('Failed to load monthly data:', error);
        sidebarState.monthlyData = null;
        sidebarState.monthlyDataKey = null;
        return null;
    } finally {
        sidebarState.monthlyDataLoading = false;
    }
}

/**
 * Monthly figures of an employee from the cache (until reloaded possibly the
 * previous state)
 */
export function getMonthlyStatsForEmployee(employeeId) {
    if (!sidebarState.monthlyData?.employees) return null;
    return sidebarState.monthlyData.employees.find(m => m.id === employeeId);
}
