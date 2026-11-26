/**
 * Reports tab: monthly report and year overview
 */

import { api } from '../../core/api.js';
import { currentMonth } from '../../core/data.js';
import { showAlert } from '../../ui/dialogs.js';
import { escapeHtml, fillYearSelect, withUnit, MONTH_NAMES } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

export async function loadMonthlyReport() {
    try {
        const stats = await api.get(
            `reports/month?month=${currentMonth.month}&year=${currentMonth.year}`
        );

        updateMonthDisplay();
        renderMonthStatistics(stats);
        renderEmployeeDetailTable(stats.employees);
        renderAreaUtilization(stats.areas);

    } catch (error) {
        console.error('Failed to load monthly report:', error);
        if (!error.alreadyShown) await showAlert(t('ui_reports.load_error', { error: error.message }));
    }
}

function updateMonthDisplay() {
    const monthSelect = document.getElementById('monat-select');
    const yearSelect = document.getElementById('monat-jahr-select');
    
    if (monthSelect) {
        monthSelect.value = currentMonth.month;
    }
    
    if (yearSelect) {
        // ±5 years, refilled only when empty or out of range
        if (yearSelect.options.length === 0 ||
            parseInt(yearSelect.options[0].value) !== new Date().getFullYear() - 5) {
            fillYearSelect(yearSelect, { before: 5, after: 5 });
        }
        yearSelect.value = currentMonth.year;
    }
}

/**
 * Level of a utilization (actual against target in percent), the same
 * everywhere: below 60 % low, up to 95 % good, up to 110 % full, above overloaded.
 * The values are CSS class suffixes.
 */
function utilizationLevel(percent) {
    if (percent > 110) return 'ueber';
    if (percent >= 95) return 'voll';
    if (percent >= 60) return 'optimal';
    return 'unter';
}

/** CSS class of the utilization for values and badges */
function utilizationClass(percent) {
    const level = utilizationLevel(percent);
    return level === 'unter' ? '' : `auslastung-${level}`;
}

/** CSS class of the utilization color (year overview) */
function utilizationColor(percent) {
    return `auslastung-farbe-${utilizationLevel(percent)}`;
}

function renderMonthStatistics(stats) {
    const safeSetText = (id, text) => {
        const el = document.getElementById(id);
        if (el) el.textContent = text;
    };
    
    const safeSetHTML = (id, html) => {
        const el = document.getElementById(id);
        if (el) el.innerHTML = html;
    };
    
    safeSetText('stat-gesamt-stunden-ist', `${stats.total_actual_hours.toFixed(1)}h`);
    safeSetText('stat-gesamt-stunden-soll', `${stats.total_target_hours.toFixed(1)}h`);

    // Employee utilization, colored
    const utilizationElement = document.getElementById('stat-gesamt-auslastung');
    const utilization = stats.total_utilization_percent;
    utilizationElement.textContent = `${utilization}%`;

    utilizationElement.classList.remove('auslastung-optimal', 'auslastung-voll', 'auslastung-ueber');
    if (utilizationClass(utilization)) utilizationElement.classList.add(utilizationClass(utilization));

    // Shift staffing, colored
    const staffingElement = document.getElementById('stat-schicht-besetzung');
    const staffing = stats.staffing_percent || 0;
    staffingElement.textContent = `${staffing}% (${stats.filled_positions}/${stats.target_positions})`;

    staffingElement.classList.remove('auslastung-optimal', 'auslastung-voll', 'auslastung-ueber');

    // Same classes as for the utilization
    if (staffing >= 90 && staffing < 100) {
        staffingElement.classList.add('auslastung-optimal');
    } else if (staffing >= 100) {
        staffingElement.classList.add('auslastung-voll');
    } else if (staffing < 80) {
        staffingElement.classList.add('auslastung-ueber'); // red: critically understaffed
    }

    safeSetText('stat-schichten', stats.total_shifts);
    safeSetText('stat-abwesenheiten', withUnit(stats.absences.total, t('ui_reports.day'), t('ui_reports.days')));

    // Days per absence type, most frequent first
    const byType = Object.entries(stats.absences.by_type || {}).sort((a, b) => b[1] - a[1]);
    const byTypeElement = document.getElementById('stat-abwesenheiten-je-typ');
    if (byTypeElement) {
        byTypeElement.innerHTML = byType.length
            ? byType.map(([name, days]) => `<div>${escapeHtml(name)}: <span>${escapeHtml(withUnit(days, t('ui_reports.day'), t('ui_reports.days')))}</span></div>`).join('')
            : `<div>${tHtml('ui_reports.no_absences')}</div>`;
    }

    // Top 5 employees by utilization percent, not absolute hours
    const top5Html = stats.employees.slice(0, 5).map((m, i) => `
        <div class="top-mitarbeiter-row">
            <span class="rank">${i + 1}.</span>
            <span class="name">${employeeNameHtml(m)}</span>
            <span class="prozent is-top">${m.utilization_percent}%</span>
            <span class="stunden">(${m.actual_hours.toFixed(1)}h / ${m.target_hours.toFixed(1)}h)</span>
        </div>
    `).join('');
    safeSetHTML('top-mitarbeiter-liste', top5Html || `<p class="u-muted u-text-14">${tHtml('ui_reports.no_data')}</p>`);

    // Bottom 5 employees (least utilized)
    const bottom5 = [...stats.employees].reverse().slice(0, 5);
    const bottom5Html = bottom5.map((m, i) => `
        <div class="top-mitarbeiter-row">
            <span class="rank">${stats.employees.length - i}.</span>
            <span class="name">${employeeNameHtml(m)}</span>
            <span class="prozent is-bottom">${m.utilization_percent}%</span>
            <span class="stunden">(${m.actual_hours.toFixed(1)}h / ${m.target_hours.toFixed(1)}h)</span>
        </div>
    `).join('');
    safeSetHTML('bottom-mitarbeiter-liste', bottom5Html || `<p class="u-muted u-text-14">${tHtml('ui_reports.no_data')}</p>`);
}

/** Marker for employees who are inactive now but were assigned or absent in the month */
function inactiveMarkerHtml(employee) {
    return employee.active === false ? ` <span class="u-muted">${tHtml('ui_reports.inactive_marker')}</span>` : '';
}

function employeeNameHtml(employee) {
    return escapeHtml(employee.name) + inactiveMarkerHtml(employee);
}

function renderAreaUtilization(areas) {
    const container = document.getElementById('bereiche-auslastung');
    if (!container) return;
    
    if (!areas || areas.length === 0) {
        container.innerHTML = `<p class="u-muted u-p-20">${tHtml('ui_reports.no_areas')}</p>`;
        return;
    }

    const html = areas.map(b => {
        const utilization = b.utilization_percent || 0;
        const actual = b.actual_hours || 0;
        const target = b.target_hours || 0;

        const colorClass = utilizationLevel(utilization);

        // The bar stops at 100 %, the utilization may be higher
        const barWidth = Math.min(utilization, 100);

        return `
            <div class="bereich-auslastung-row">
                <div class="bereich-auslastung-label">${escapeHtml(b.name)}</div>
                <div class="bereich-auslastung-bar-container">
                    <div class="bereich-auslastung-bar ${colorClass}" data-style-width="${barWidth}%">
                        ${utilization}%
                    </div>
                </div>
                <div class="bereich-auslastung-details">
                    ${actual.toFixed(1)}h / ${target.toFixed(1)}h
                </div>
            </div>
        `;
    }).join('');

    container.innerHTML = html;
}

/** Values the employee table can be sorted by (keys are data-sort values) */
const SORT_VALUES = {
    schichten: m => m.shift_count || 0,
    vertrag: m => m.contract_hours || 0,
    abwesend: m => m.absence_hours || 0,
    verfuegbar: m => m.target_hours || 0,
    geplant: m => m.actual_hours || 0,
    auslastung: m => m.utilization_percent || 0,
};

// Employees shown and sort order of the table (default: highest utilization first)
const table = { employees: [], column: 'auslastung', ascending: false };

function renderEmployeeDetailTable(employees) {
    table.employees = employees || [];
    drawEmployeeTable();
}

function drawEmployeeTable() {
    const tbody = document.getElementById('mitarbeiter-detail-tbody');
    if (!tbody) return;
    if (table.employees.length === 0) {
        tbody.innerHTML = `<tr><td colspan="7" class="u-text-center u-muted u-p-20">${tHtml('ui_reports.no_data')}</td></tr>`;
        return;
    }

    const { column, ascending } = table;
    const direction = ascending ? 1 : -1;
    const sorted = [...table.employees].sort((a, b) => column === 'name'
        ? direction * a.name.localeCompare(b.name, 'de')
        : direction * (SORT_VALUES[column](a) - SORT_VALUES[column](b)));

    tbody.innerHTML = sorted.map(m => {
        const utilization = m.utilization_percent || 0;
        return `
            <tr>
                <td><strong>${escapeHtml(m.name)}</strong>${inactiveMarkerHtml(m)}</td>
                <td class="u-text-center">${m.shift_count || 0}</td>
                <td class="u-text-right">${(m.contract_hours || 0).toFixed(1)}h</td>
                <td class="u-text-right berichte-absence">${(m.absence_hours || 0).toFixed(1)}h</td>
                <td class="u-text-right u-bold">${(m.target_hours || 0).toFixed(1)}h</td>
                <td class="u-text-right">${(m.actual_hours || 0).toFixed(1)}h</td>
                <td class="u-text-center">
                    <span class="auslastung-badge ${utilizationClass(utilization)}">${utilization}%</span>
                </td>
            </tr>
        `;
    }).join('');

    document.querySelectorAll('#mitarbeiter-detail-table th.sortable').forEach(th => {
        th.classList.toggle('sort-asc', th.dataset.sort === column && ascending);
        th.classList.toggle('sort-desc', th.dataset.sort === column && !ascending);
    });
}

/** Sort by clicking (or Enter on) a column header; the same header reverses the order */
function bindTableSorting() {
    document.querySelectorAll('#mitarbeiter-detail-table th.sortable').forEach(th => {
        th.addEventListener('click', () => {
            const column = th.dataset.sort;
            table.ascending = table.column === column ? !table.ascending : true;
            table.column = column;
            drawEmployeeTable();
        });
    });
}

function changeMonth(direction) {
    currentMonth.month += direction;

    if (currentMonth.month < 1) {
        currentMonth.month = 12;
        currentMonth.year--;
    } else if (currentMonth.month > 12) {
        currentMonth.month = 1;
        currentMonth.year++;
    }

    loadMonthlyReport();
}

function gotoCurrentMonth() {
    const now = new Date();
    currentMonth.month = now.getMonth() + 1;
    currentMonth.year = now.getFullYear();
    loadMonthlyReport();
}

let isInitialized = false;

export function initializeMonthlyReports() {
    if (isInitialized) {
        return;
    }
    isInitialized = true;

    const prevBtn = document.getElementById('prev-month');
    const nextBtn = document.getElementById('next-month');
    const currentBtn = document.getElementById('goto-current-month');

    if (prevBtn) prevBtn.addEventListener('click', () => changeMonth(-1));
    if (nextBtn) nextBtn.addEventListener('click', () => changeMonth(1));
    if (currentBtn) currentBtn.addEventListener('click', gotoCurrentMonth);

    const monthSelect = document.getElementById('monat-select');
    const monthYearSelect = document.getElementById('monat-jahr-select');
    
    if (monthSelect) {
        monthSelect.addEventListener('change', () => {
            currentMonth.month = parseInt(monthSelect.value);
            loadMonthlyReport();
        });
    }
    
    if (monthYearSelect) {
        monthYearSelect.addEventListener('change', () => {
            currentMonth.year = parseInt(monthYearSelect.value);
            loadMonthlyReport();
        });
    }

    const yearSelect = document.getElementById('jahr-select');
    const prevYearBtn = document.getElementById('prev-jahr');
    const nextYearBtn = document.getElementById('next-jahr');
    const currentYearBtn = document.getElementById('goto-current-jahr');
    
    if (yearSelect) {
        yearSelect.addEventListener('change', () => {
            selectedYear = parseInt(yearSelect.value);
            loadYearOverview();
        });
    }
    
    if (prevYearBtn) {
        prevYearBtn.addEventListener('click', () => {
            const thisYear = new Date().getFullYear();
            if (selectedYear > thisYear - 5) {
                selectedYear--;
                updateYearNavigation();
                loadYearOverview();
            }
        });
    }
    
    if (nextYearBtn) {
        nextYearBtn.addEventListener('click', () => {
            const thisYear = new Date().getFullYear();
            if (selectedYear < thisYear + 5) {
                selectedYear++;
                updateYearNavigation();
                loadYearOverview();
            }
        });
    }
    
    if (currentYearBtn) {
        currentYearBtn.addEventListener('click', () => {
            selectedYear = new Date().getFullYear();
            updateYearNavigation();
            loadYearOverview();
        });
    }


    setupCollapsableSections();
    bindTableSorting();

    const yearOverviewBtn = document.getElementById('toggle-jahresuebersicht');
    if (yearOverviewBtn) {
        yearOverviewBtn.addEventListener('click', toggleYearOverview);
    }

    // Sticky header: marks itself once scrolled
    const reportsHeader = document.getElementById('berichte-header');
    const reportsSection = document.getElementById('tab-berichte');
    if (reportsHeader && reportsSection) {
        const observer = new IntersectionObserver(
            ([entry]) => {
                if (!entry.isIntersecting) {
                    reportsHeader.classList.add('scrolled');
                } else {
                    reportsHeader.classList.remove('scrolled');
                }
            },
            { threshold: [1], root: null }
        );
        observer.observe(reportsHeader);
    }
}

/** Collapses sections on click (Enter and space: ui/tastatur.js) */
function setupCollapsableSections() {
    document.querySelectorAll('.collapsable-header').forEach(header => {
        const toggle = () => {
            const section = document.getElementById(header.dataset.target);
            if (!section) return;
            const collapsed = header.classList.toggle('collapsed');
            section.classList.toggle('collapsed', collapsed);
            header.setAttribute('aria-expanded', String(!collapsed));
        };
        header.addEventListener('click', toggle);
    });
}

let isYearOverviewActive = false;
let selectedYear = new Date().getFullYear();

function toggleYearOverview() {
    isYearOverviewActive = !isYearOverviewActive;
    const btn = document.getElementById('toggle-jahresuebersicht');
    const title = document.getElementById('berichte-titel');
    const monthNavigation = document.getElementById('monat-navigation');
    const yearNavigation = document.getElementById('jahr-navigation');

    if (isYearOverviewActive) {
        btn.textContent = t('ui_reports.month_button');
        btn.title = t('ui_reports.month_button_title');
        if (title) title.textContent = t('ui_reports.title_year');
        if (monthNavigation) monthNavigation.hidden = true;
        if (yearNavigation) yearNavigation.hidden = false;
        updateYearNavigation();
        showYearOverview();
    } else {
        btn.textContent = t('ui_reports.year_button');
        btn.title = t('ui_reports.year_button_title');
        if (title) title.textContent = t('ui_reports.title_month');
        if (monthNavigation) monthNavigation.hidden = false;
        if (yearNavigation) yearNavigation.hidden = true;
        hideYearOverview();
        loadMonthlyReport();
    }
}


function updateYearNavigation() {
    const yearSelect = document.getElementById('jahr-select');
    if (!yearSelect) return;
    
    // ±5 years, filled once
    if (yearSelect.options.length === 0) {
        fillYearSelect(yearSelect, { before: 5, after: 5 });
    }
    yearSelect.value = selectedYear;
}

function showYearOverview() {
    // Hide the month details and their headers
    const sections = document.querySelectorAll('.statistik-grid, #mitarbeiter-detail-section, #bereiche-auslastung-section, #bereiche-detail-section');
    sections.forEach(section => section.hidden = true);

    const headers = document.querySelectorAll('.collapsable-header[data-target="mitarbeiter-detail-section"], .collapsable-header[data-target="bereiche-auslastung-section"], .collapsable-header[data-target="bereiche-detail-section"]');
    headers.forEach(header => header.hidden = true);


    let container = document.getElementById('jahresuebersicht-container');
    if (!container) {
        container = document.createElement('div');
        container.id = 'jahresuebersicht-container';
        const reportsSection = document.getElementById('tab-berichte');
        reportsSection.appendChild(container);
    }
    container.classList.add('active');
    loadYearOverview();
}

function hideYearOverview() {
    // Show the month details and their headers
    const sections = document.querySelectorAll('.statistik-grid, #mitarbeiter-detail-section, #bereiche-auslastung-section, #bereiche-detail-section');
    sections.forEach(section => section.hidden = false);

    const headers = document.querySelectorAll('.collapsable-header[data-target="mitarbeiter-detail-section"], .collapsable-header[data-target="bereiche-auslastung-section"], .collapsable-header[data-target="bereiche-detail-section"]');
    headers.forEach(header => header.hidden = false);

    const container = document.getElementById('jahresuebersicht-container');
    if (container) {
        container.classList.remove('active');
    }
}

async function loadYearOverview() {
    const container = document.getElementById('jahresuebersicht-container');
    const currentYear = selectedYear;

    container.innerHTML = `
        <div id="jahres-chart-container" class="jahres-chart-container">
            <div class="loading-indicator">${tHtml('ui_reports.year_loading')}</div>
        </div>
        <div class="jahresuebersicht-grid" id="jahres-grid"></div>
    `;

    const grid = document.getElementById('jahres-grid');
    const chartContainer = document.getElementById('jahres-chart-container');

    const monthNamesShort = MONTH_NAMES.map(name => name.slice(0, 3));

    const yearData = [];

    for (let month = 1; month <= 12; month++) {
        try {
            const data = await api.get(`reports/month?month=${month}&year=${currentYear}`);
            yearData.push(data);

            const employeeUtilization = data.total_target_hours > 0
                ? ((data.total_actual_hours / data.total_target_hours) * 100).toFixed(1)
                : 0;

            // Area utilization: mean over all areas
            let areaUtilization = 0;
            if (data.areas && Object.keys(data.areas).length > 0) {
                let totalAreaUtilization = 0;
                let areaCount = 0;
                Object.values(data.areas).forEach(area => {
                    if (area.target_hours > 0) {
                        const utilization = (area.actual_hours / area.target_hours) * 100;
                        totalAreaUtilization += utilization;
                        areaCount++;
                    }
                });
                areaUtilization = areaCount > 0
                    ? (totalAreaUtilization / areaCount).toFixed(1)
                    : 0;
            }

            const card = document.createElement('div');
            card.className = 'monat-summary-card';
            card.onclick = () => {
                currentMonth.month = month;
                currentMonth.year = currentYear;
                toggleYearOverview();
            };

            card.innerHTML = `
                <h4>${escapeHtml(MONTH_NAMES[month - 1])}</h4>
                <div class="monat-summary-row">
                    <span>${tHtml('ui_reports.summary_shifts')}</span>
                    <span>${data.total_shifts || 0}</span>
                </div>
                <div class="monat-summary-row">
                    <span>${tHtml('ui_reports.summary_planned_hours')}</span>
                    <span>${data.total_actual_hours?.toFixed(1) || '0.0'}h</span>
                </div>
                <div class="monat-summary-row">
                    <span>${tHtml('ui_reports.summary_employee_utilization')}</span>
                    <span class="${utilizationColor(employeeUtilization)}">
                        ${employeeUtilization}%
                    </span>
                </div>
                <div class="monat-summary-row">
                    <span>${tHtml('ui_reports.summary_area_utilization')}</span>
                    <span class="${utilizationColor(areaUtilization)}">
                        ${areaUtilization}%
                    </span>
                </div>
                <div class="monat-summary-row">
                    <span>${tHtml('ui_reports.summary_absences')}</span>
                    <span>${escapeHtml(withUnit(data.absences?.total, t('ui_reports.day'), t('ui_reports.days')))}</span>
                </div>
            `;

            grid.appendChild(card);
        } catch (error) {
            console.error(`Failed to load month ${month}:`, error);
            yearData.push(null);
        }
    }

    renderYearChart(chartContainer, yearData, monthNamesShort);
}

function renderYearChart(container, yearData, monthNames) {
    const employeeUtilizationData = [];
    const areaUtilizationData = [];
    const hoursData = [];

    yearData.forEach((data) => {
        if (!data) {
            employeeUtilizationData.push(0);
            areaUtilizationData.push(0);
            hoursData.push(0);
            return;
        }

        const employeeUtilization = data.total_target_hours > 0
            ? (data.total_actual_hours / data.total_target_hours) * 100
            : 0;
        employeeUtilizationData.push(employeeUtilization);

        let areaUtilization = 0;
        if (data.areas && Object.keys(data.areas).length > 0) {
            let total = 0;
            let count = 0;
            Object.values(data.areas).forEach(area => {
                if (area.target_hours > 0) {
                    total += (area.actual_hours / area.target_hours) * 100;
                    count++;
                }
            });
            areaUtilization = count > 0 ? total / count : 0;
        }
        areaUtilizationData.push(areaUtilization);

        hoursData.push(data.total_actual_hours || 0);
    });

    // Kept for recalculating when series are toggled
    const chartData = { employeeUtilizationData, areaUtilizationData, hoursData };

    container.innerHTML = `
        <div class="chart-header">
            <div class="chart-legend">
                <button type="button" class="legend-item legend-toggle active" data-series="ma"
                        title="${tHtml('ui_reports.legend_employee_title')}">
                    <span class="legend-color is-employee"></span> ${tHtml('ui_reports.legend_employee')}
                </button>
                <button type="button" class="legend-item legend-toggle active" data-series="bereich"
                        title="${tHtml('ui_reports.legend_area_title')}">
                    <span class="legend-color is-area"></span> ${tHtml('ui_reports.legend_area')}
                </button>
                <button type="button" class="legend-item legend-toggle active" data-series="hours"
                        title="${tHtml('ui_reports.legend_hours_title')}">
                    <span class="legend-color is-hours"></span> ${tHtml('ui_reports.legend_hours')}
                </button>
            </div>
        </div>
        <div class="chart-grid">
            ${monthNames.map((month, index) => {
                const employeeValue = employeeUtilizationData[index].toFixed(0) + '%';
                const areaValue = areaUtilizationData[index].toFixed(0) + '%';
                const hoursValue = hoursData[index].toFixed(0) + 'h';

                return `
                    <div class="chart-column">
                        <div class="chart-bars">
                            <div class="chart-bar chart-bar-ma" 
                                 data-value="${employeeUtilizationData[index]}" data-type="prozent"
                                 title="${tHtml('ui_reports.bar_employee', { value: employeeUtilizationData[index].toFixed(1) })}">
                                <span class="bar-value">${employeeValue}</span>
                            </div>
                            <div class="chart-bar chart-bar-bereich"
                                 data-value="${areaUtilizationData[index]}" data-type="prozent"
                                 title="${tHtml('ui_reports.bar_area', { value: areaUtilizationData[index].toFixed(1) })}">
                                <span class="bar-value">${areaValue}</span>
                            </div>
                            <div class="chart-bar chart-bar-stunden"
                                 data-value="${hoursData[index]}" data-type="hours"
                                 title="${tHtml('ui_reports.bar_hours', { value: hoursData[index].toFixed(1) })}">
                                <span class="bar-value">${hoursValue}</span>
                            </div>
                        </div>
                        <div class="chart-label">${escapeHtml(month)}</div>
                    </div>
                `;
            }).join('')}
        </div>
        <div class="chart-baseline"></div>
    `;

    // Bar heights relative to the visible series
    function recalculateBarHeights() {
        const employeeActive = container.querySelector('.legend-toggle[data-series="ma"]')?.classList.contains('active');
        const areaActive = container.querySelector('.legend-toggle[data-series="bereich"]')?.classList.contains('active');
        const hoursActive = container.querySelector('.legend-toggle[data-series="hours"]')?.classList.contains('active');

        // The highest visible percentage defines the scale (tiny minimum avoids division by 0)
        let maxPercent = 0.001;
        if (employeeActive) {
            maxPercent = Math.max(maxPercent, ...chartData.employeeUtilizationData);
        }
        if (areaActive) {
            maxPercent = Math.max(maxPercent, ...chartData.areaUtilizationData);
        }

        let maxHours = hoursActive ? Math.max(0.001, ...chartData.hoursData) : 0.001;

        container.querySelectorAll('.chart-bar-ma').forEach((bar, idx) => {
            const value = chartData.employeeUtilizationData[idx];
            const height = value > 0 ? Math.max((value / maxPercent) * 100, 3) : 0;
            bar.style.height = employeeActive ? height + '%' : '0%';
            bar.hidden = !employeeActive;
        });

        container.querySelectorAll('.chart-bar-bereich').forEach((bar, idx) => {
            const value = chartData.areaUtilizationData[idx];
            const height = value > 0 ? Math.max((value / maxPercent) * 100, 3) : 0;
            bar.style.height = areaActive ? height + '%' : '0%';
            bar.hidden = !areaActive;
        });

        container.querySelectorAll('.chart-bar-stunden').forEach((bar, idx) => {
            const value = chartData.hoursData[idx];
            const height = value > 0 ? Math.max((value / maxHours) * 100, 3) : 0;
            bar.style.height = hoursActive ? height + '%' : '0%';
            bar.hidden = !hoursActive;
        });
    }

    recalculateBarHeights();

    // Font size of the bar values follows the bar width
    function updateBarValueFontSize() {
        const chartBars = container.querySelectorAll('.chart-bars');
        chartBars.forEach(barsContainer => {
            const visibleBars = barsContainer.querySelectorAll('.chart-bar:not([hidden])');
            if (visibleBars.length === 0) return;
            
            // 3 bars: ~10px, 2 bars: ~12px, 1 bar: ~16px
            const fontSize = Math.min(18, Math.max(9, 24 / visibleBars.length));
            
            visibleBars.forEach(bar => {
                const valueEl = bar.querySelector('.bar-value');
                if (valueEl) {
                    valueEl.style.fontSize = fontSize + 'px';
                }
            });
        });
    }
    
    updateBarValueFontSize();

    // The legend entries toggle their series
    container.querySelectorAll('.legend-toggle').forEach(btn => {
        btn.addEventListener('click', () => {
            btn.classList.toggle('active');
            recalculateBarHeights();
            updateBarValueFontSize();
        });
    });
}
