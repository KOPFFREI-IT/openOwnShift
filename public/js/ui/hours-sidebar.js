/**
 * Hours sidebar
 *
 * Weekly and monthly hours and the utilization of all employees next to the
 * planner. Calculation, state and employee details live in ui/hours-sidebar/.
 */

import { data, currentWeek } from '../core/data.js';
import { smartShiftsState } from '../core/state.js';
import { bindOnce, escapeAttr, escapeHtml } from '../core/utils.js';
import {
    utilizationText,
    getWeekTarget,
    daysText,
    formatHoursCompact,
    employeeStatistics,
    getMonthlyIcon,
    getMonthlyUtilizationClass,
    getMonthName
} from './hours-sidebar/berechnung.js';
import {
    sidebarState,
    loadMonthlyData,
    getMonthlyStatsForEmployee
} from './hours-sidebar/zustand.js';
import { openEmployeeDetailsModal } from './hours-sidebar/details.js';
import { canLead } from '../core/rollen.js';
import { t, tHtml } from '../core/i18n.js';

/**
 * Opens or closes the sidebar and remembers the state
 */
function toggleHoursSidebar() {
    const sidebar = document.getElementById('hours-sidebar');
    if (!sidebar) return;
    const open = sidebar.classList.contains('collapsed');
    setOpen(sidebar, open);
    localStorage.setItem('hoursSidebarState', open ? 'open' : 'collapsed');
}

function setOpen(sidebar, open) {
    sidebar.classList.toggle('open', open);
    sidebar.classList.toggle('collapsed', !open);
    document.body.classList.toggle('sidebar-open', open);
    const toggleBtn = document.getElementById('hours-sidebar-toggle-btn');
    if (toggleBtn) toggleBtn.hidden = open;
}

/**
 * Drag handle on the left edge to change the width (320–600 px)
 */
function initResizableSidebar(sidebar) {
    sidebar.style.width = `${sidebarState.width}px`;

    const dragHandle = document.createElement('div');
    dragHandle.className = 'sidebar-drag-handle';
    sidebar.insertBefore(dragHandle, sidebar.firstChild);

    let startX, startWidth;

    const onMouseMove = (e) => {
        if (!sidebarState.isResizing) return;
        // Inverted because the sidebar sits on the right
        const newWidth = Math.max(320, Math.min(600, startWidth + startX - e.clientX));
        sidebar.style.width = `${newWidth}px`;
        sidebarState.width = newWidth;
    };

    const onMouseUp = () => {
        if (!sidebarState.isResizing) return;
        sidebarState.isResizing = false;
        document.body.classList.remove('sidebar-resizing');
        sidebar.classList.remove('resizing');
        localStorage.setItem('sidebarWidth', sidebarState.width);
        document.removeEventListener('mousemove', onMouseMove);
        document.removeEventListener('mouseup', onMouseUp);
    };

    dragHandle.addEventListener('mousedown', (e) => {
        e.preventDefault();
        sidebarState.isResizing = true;
        startX = e.clientX;
        startWidth = sidebar.offsetWidth;
        document.body.classList.add('sidebar-resizing');
        sidebar.classList.add('resizing');
        document.addEventListener('mousemove', onMouseMove);
        document.addEventListener('mouseup', onMouseUp);
    });
}

export async function renderHoursSidebar() {
    const sidebar = document.getElementById('hours-sidebar');
    if (!sidebar) return;

    bindSidebar(sidebar);

    // Load the monthly data in the background, then fill in only the monthly lines
    loadMonthlyData().then((monthlyData) => {
        if (monthlyData) updateMonthlyStatsInSidebar();
    });

    const areaIds = smartShiftsState.selectedAreaIds || [];
    const options = {
        areaIds,
        search: sidebarState.searchQuery,
        sortBy: sidebarState.sortBy,
        hideAbsent: sidebarState.hideAbsent,
        hideFullyUtilized: sidebarState.hideFullyUtilized
    };
    const employeeStats = employeeStatistics(data.employees, { ...options, leadsOnly: false });
    const leadsStats = employeeStatistics(data.employees, { ...options, leadsOnly: true });
    const totalEmployees = data.employees.filter(ma => ma.active && !canLead(ma)).length;
    const totalLeads = data.employees.filter(ma => ma.active && canLead(ma)).length;

    const filteredAreaNames = areaIds
        .map(id => data.areas?.find(b => String(b.id) === String(id))?.name || id)
        .join(', ');

    sidebar.innerHTML = `
        <div class="sidebar-close-btn" role="button" tabindex="0" title="${tHtml('ui_employees.sidebar_close')}" aria-label="${tHtml('ui_employees.sidebar_close')}">✕</div>

        <div class="sidebar-header">
            <h3>${tHtml('ui_employees.sidebar_title')}</h3>
            <span class="kw-info">${tHtml('ui_employees.sidebar_week', { week: currentWeek.week, year: currentWeek.year })}</span>
        </div>

        ${areaIds.length > 0 ? `
        <div class="sidebar-filter-hint" title="${tHtml('ui_employees.sidebar_filter_title')}">
            ${tHtml('ui_employees.sidebar_filter', { areas: filteredAreaNames })}
        </div>
        ` : `
        <div class="sidebar-filter-hint sidebar-filter-hint-inactive" title="${tHtml('ui_employees.sidebar_tip_title')}">
            ${tHtml('ui_employees.sidebar_tip')}
        </div>
        `}

        <div class="sidebar-controls">
            <div class="control-group">
                <label for="sidebar-search">${tHtml('ui_employees.sidebar_search')}</label>
                <input type="text" id="sidebar-search" placeholder="${tHtml('ui_employees.sidebar_search_placeholder')}" value="${escapeAttr(sidebarState.searchQuery)}">
            </div>

            <div class="control-group">
                <label for="sidebar-sort">${tHtml('ui_employees.sidebar_sort')}</label>
                <select id="sidebar-sort">
                    ${sortOptions()}
                </select>
            </div>

            <div class="control-group control-group-inline">
                <label>
                    <input type="checkbox" id="sidebar-hide-absent" ${sidebarState.hideAbsent ? 'checked' : ''}>
                    ${tHtml('ui_employees.sidebar_hide_absent')}
                </label>
            </div>

            <div class="control-group control-group-inline">
                <label title="${tHtml('ui_employees.sidebar_hide_full_title')}">
                    <input type="checkbox" id="sidebar-hide-fully-utilized" ${sidebarState.hideFullyUtilized ? 'checked' : ''}>
                    ${tHtml('ui_employees.sidebar_hide_full')}
                </label>
            </div>
        </div>

        ${sectionHtml('mitarbeiter', t('ui_employees.sidebar_section_employees'), employeeStats, totalEmployees)}
        ${sectionHtml('leads', t('ui_employees.sidebar_section_leads'), leadsStats, totalLeads)}
    `;
    initResizableSidebar(sidebar);

    // Toggle button outside the sidebar, fixed at the edge
    if (!document.getElementById('hours-sidebar-toggle-btn')) {
        const toggleBtn = document.createElement('div');
        toggleBtn.id = 'hours-sidebar-toggle-btn';
        toggleBtn.className = 'hours-sidebar-toggle';
        toggleBtn.setAttribute('role', 'button');
        toggleBtn.tabIndex = 0;
        toggleBtn.setAttribute('aria-label', t('ui_employees.sidebar_open'));
        toggleBtn.innerHTML = '<span id="sidebar-toggle-icon"></span>';
        toggleBtn.addEventListener('click', toggleHoursSidebar);
        document.body.appendChild(toggleBtn);
    }

    setOpen(sidebar, localStorage.getItem('hoursSidebarState') === 'open');
}

function sortOptions() {
    const options = [
        ['utilization-desc', 'ui_employees.sidebar_sort_utilization_desc'],
        ['utilization-asc', 'ui_employees.sidebar_sort_utilization_asc'],
        ['name-asc', 'ui_employees.sidebar_sort_name_asc'],
        ['name-desc', 'ui_employees.sidebar_sort_name_desc'],
        ['hours-desc', 'ui_employees.sidebar_sort_hours_desc'],
        ['hours-asc', 'ui_employees.sidebar_sort_hours_asc'],
        ['shifts-desc', 'ui_employees.sidebar_sort_shifts_desc'],
        ['shifts-asc', 'ui_employees.sidebar_sort_shifts_asc']
    ];
    return options.map(([value, key]) =>
        `<option value="${value}" ${sidebarState.sortBy === value ? 'selected' : ''}>${tHtml(key)}</option>`
    ).join('');
}

function sectionHtml(key, title, stats, total) {
    const open = sidebarState.sections[key];
    return `
        <div class="sidebar-section">
            <div class="section-header" data-section="${key}" role="button" tabindex="0" aria-expanded="${open}">
                <span class="section-toggle">${open ? '▼' : '▶'}</span>
                <span class="section-title">${tHtml('ui_employees.sidebar_section_count', { title, total }).replace('{count}', `<strong>${stats.length}</strong>`)}</span>
            </div>
            <div class="section-content"${open ? '' : ' hidden'}>
                ${renderEmployeeList(stats)}
            </div>
        </div>
    `;
}

/**
 * Cards of the employees of a section
 */
function renderEmployeeList(employeeStats) {
    if (employeeStats.length === 0) {
        return `
            <div class="hours-sidebar-empty">
                ${tHtml('ui_employees.areas_no_employees')}
            </div>
        `;
    }

    return employeeStats.map(stat => {
        const { employee, planned, utilization, shiftCount, conflicts, utilizationClass, isAbsentWholeWeek } = stat;

        const conflictIconsHTML = conflicts.map(c => `<span title="${escapeAttr(c.tooltip)}">${c.icon}</span>`).join('');
        const weekLabel = isAbsentWholeWeek
            ? tHtml('ui_employees.sidebar_week_absent')
            : tHtml('ui_employees.sidebar_week_hours', { planned: planned.toFixed(1), target: formatHoursCompact(getWeekTarget(employee).target) });
        const utilLabel = isAbsentWholeWeek ? '📅' : utilizationText(utilization);

        return `
            <div class="hours-sidebar-item ${utilizationClass}"
                 data-employee-id="${escapeAttr(employee.id)}" role="button" tabindex="0">
                <div class="hours-sidebar-item-header">
                    <span class="hours-sidebar-item-name">${escapeHtml(employee.name)}</span>
                    <span class="hours-sidebar-item-shifts">${shiftCount !== 1 ? tHtml('ui_employees.sidebar_shifts', { count: shiftCount }) : tHtml('ui_employees.sidebar_shift_one')}</span>
                    ${conflictIconsHTML ? `<span class="hours-sidebar-item-conflicts">${conflictIconsHTML}</span>` : ''}
                </div>
                <div class="hours-sidebar-item-footer" title="${escapeAttr(buildWeeklyTooltip(employee, planned, utilization))}">
                    <span class="hours-sidebar-item-hours">${weekLabel}</span>
                    <span class="hours-sidebar-item-utilization">${utilLabel}</span>
                </div>
                ${renderMonthlyLine(getMonthlyStatsForEmployee(employee.id))}
            </div>
        `;
    }).join('');
}

function buildWeeklyTooltip(employee, planned, utilization) {
    const target = getWeekTarget(employee);
    const diff = planned - target.target;
    const diffText = diff >= 0 ? `+${diff.toFixed(1)}h` : `${diff.toFixed(1)}h`;

    let tooltip = `${t('ui_employees.sidebar_tooltip_week', { name: employee.name })}\n` +
        `━━━━━━━━━━━━━━━━━━━━━\n` +
        `${t('ui_employees.sidebar_tooltip_planned', { hours: planned.toFixed(1) })}\n` +
        `${t('ui_employees.sidebar_tooltip_contract', { hours: target.contract_hours.toFixed(1) })}\n`;

    if (target.holiday_hours > 0) {
        tooltip += `${t('ui_employees.sidebar_tooltip_holidays', { hours: target.holiday_hours.toFixed(1), days: daysText(target.holiday_days) })}\n`;
    }
    if (target.absence_hours > 0) {
        tooltip += `${t('ui_employees.sidebar_tooltip_absences', { hours: target.absence_hours.toFixed(1), days: daysText(target.absence_days) })}\n`;
    }
    if (target.target !== target.contract_hours) {
        tooltip += `${t('ui_employees.sidebar_tooltip_effective', { hours: target.target.toFixed(1) })}\n`;
    }

    return tooltip + `━━━━━━━━━━━━━━━━━━━━━\n` +
        `${t('ui_employees.sidebar_tooltip_difference', { diff: diffText })}\n` +
        t('ui_employees.sidebar_tooltip_utilization', { value: utilizationText(utilization) });
}

function buildMonthlyTooltip(monthlyStats) {
    const { actual_hours, target_hours, contract_hours, absence_hours, utilization_percent, working_day_count, hours_per_day } = monthlyStats;
    const diff = actual_hours - target_hours;
    const diffText = diff >= 0 ? `+${diff.toFixed(0)}h` : `${diff.toFixed(0)}h`;
    const calculationText = t('ui_employees.sidebar_month_calculation', {
        days: working_day_count ?? '?',
        per_day: hours_per_day?.toFixed(1) || '?',
        hours: contract_hours?.toFixed(1) || '?'
    });

    let tooltip = t('ui_employees.sidebar_month_tooltip', {
        month: getMonthName(sidebarState.monthlyDataMonth),
        actual: actual_hours.toFixed(0),
        target: target_hours.toFixed(0)
    });
    if (absence_hours > 0) {
        tooltip += ` ${t('ui_employees.sidebar_month_absent', { hours: absence_hours.toFixed(0) })}`;
    }
    return tooltip + ` | ${calculationText} | ${t('ui_employees.sidebar_tooltip_difference', { diff: diffText })} | ${t('ui_employees.sidebar_tooltip_utilization', { value: `${utilization_percent.toFixed(0)}%` })}`;
}

/**
 * Monthly line of an employee card (placeholder while the data loads)
 */
function renderMonthlyLine(monthlyStats) {
    if (!monthlyStats) {
        return `
            <div class="hours-sidebar-item-monthly loading" data-monthly-placeholder="true">
                <span class="hours-sidebar-item-hours">${tHtml('ui_employees.sidebar_month_loading')}</span>
                <span class="hours-sidebar-item-utilization">--</span>
            </div>
        `;
    }

    const { actual_hours, target_hours, utilization_percent } = monthlyStats;
    const isFiltered = sidebarState.monthlyData?.filter_area_ids?.length > 0;

    return `
        <div class="hours-sidebar-item-monthly ${getMonthlyUtilizationClass(utilization_percent)}${isFiltered ? ' filtered' : ''}" title="${escapeAttr(buildMonthlyTooltip(monthlyStats))}">
            <span class="hours-sidebar-item-hours">${tHtml(isFiltered ? 'ui_employees.sidebar_month_hours_filtered' : 'ui_employees.sidebar_month_hours', { actual: actual_hours.toFixed(0), target: target_hours.toFixed(0) })}</span>
            <span class="hours-sidebar-item-utilization">${utilization_percent.toFixed(0)}% ${getMonthlyIcon(utilization_percent)}</span>
        </div>
    `;
}

/**
 * Fills in only the monthly lines (with tooltip) once the monthly data is loaded
 */
function updateMonthlyStatsInSidebar() {
    document.querySelectorAll('.hours-sidebar-item[data-employee-id]').forEach(item => {
        const monthlyStats = getMonthlyStatsForEmployee(item.dataset.employeeId);
        const monthlyContainer = item.querySelector('.hours-sidebar-item-monthly');
        if (!monthlyContainer || !monthlyStats) return;

        monthlyContainer.outerHTML = renderMonthlyLine(monthlyStats);
    });
}

/**
 * Delegated listeners of the sidebar (bound once)
 */
function bindSidebar(sidebar) {
    if (!bindOnce(sidebar)) return;

    sidebar.addEventListener('click', (e) => {
        if (e.target.closest('.sidebar-close-btn')) {
            toggleHoursSidebar();
            return;
        }
        const header = e.target.closest('.section-header');
        if (header) {
            const section = header.dataset.section;
            const hadFocus = header === document.activeElement;
            sidebarState.sections[section] = !sidebarState.sections[section];
            localStorage.setItem(`sidebarSection${section.charAt(0).toUpperCase() + section.slice(1)}`, sidebarState.sections[section]);
            renderHoursSidebar();
            // Keep the focus on the same header after redrawing
            if (hadFocus) sidebar.querySelector(`.section-header[data-section="${section}"]`)?.focus();
            return;
        }
        const card = e.target.closest('.hours-sidebar-item[data-employee-id]');
        if (card) {
            openEmployeeDetailsModal(card.dataset.employeeId);
        }
    });

    sidebar.addEventListener('input', (e) => {
        if (e.target.id !== 'sidebar-search') return;
        sidebarState.searchQuery = e.target.value;
        const cursorPos = e.target.selectionStart;
        renderHoursSidebar();

        // Restore focus and cursor position after redrawing
        const newInput = document.getElementById('sidebar-search');
        if (newInput) {
            newInput.focus();
            newInput.setSelectionRange(cursorPos, cursorPos);
        }
    });

    const settings = {
        'sidebar-sort': (el) => {
            sidebarState.sortBy = el.value;
            localStorage.setItem('sidebarSortBy', el.value);
        },
        'sidebar-hide-absent': (el) => {
            sidebarState.hideAbsent = el.checked;
            localStorage.setItem('sidebarHideAbsent', el.checked);
        },
        'sidebar-hide-fully-utilized': (el) => {
            sidebarState.hideFullyUtilized = el.checked;
            localStorage.setItem('sidebarHideFullyUtilized', el.checked);
        }
    };
    sidebar.addEventListener('change', (e) => {
        const apply = settings[e.target.id];
        if (apply) {
            apply(e.target);
            renderHoursSidebar();
        }
    });
}
