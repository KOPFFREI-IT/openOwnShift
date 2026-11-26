/**
 * Planner: rendering
 *
 * Day and week view of the planner and loading of the weekend and night pools
 */

import { data, currentWeek } from '../../core/data.js';
import { smartShiftsState } from '../../core/state.js';
import { escapeAttr, escapeHtml, formatLocalDate, getCompanyHoliday, getMondayOfWeek, getWeekdayNameFromDate, safeColor, isoWeekday } from '../../core/utils.js';
import * as Navigation from './navigation.js';
import { renderDayShifts, buildGroupIndex, getCellStatus, poolKindOfShift, statusBadgesHtml, updateFilterBar, CELL_FILTERS } from './cells.js';
import {
    getTeamEmployees,
    getPoolMembersForArea
} from './helpers.js';
import { loadHolidaysForWeek, holidayOn, formatHolidayBadgeShort } from '../feiertage/utils.js';
import * as Notes from './notizen.js';
import { renderHoursSidebar } from '../../ui/hours-sidebar.js';
import { loadAvailabilityRules, switchToWeekOf } from '../../core/laden.js';
import { updateWeekReleaseButton } from './freigabe.js';
import { t, tHtml } from '../../core/i18n.js';

async function renderSmartShifts() {
    // In the day view load the week of the chosen day if needed
    if (smartShiftsState.currentView === 'day') {
        try {
            await switchToWeekOf(smartShiftsState.currentDate);
        } catch (error) {
            // Already reported (api.js): the week loaded so far is drawn
            console.error('Switching the week failed:', error);
        }
    }

    if (!data.availabilityRules || Object.keys(data.availabilityRules).length === 0) {
        await loadAvailabilityRules();
    }

    await loadPoolsForSmartShifts();
    await loadHolidaysForWeek(currentWeek.year, currentWeek.week);
    smartShiftsState.currentNotes = await Notes.loadNotesForWeek(currentWeek.week, currentWeek.year);

    // Cache frequently used data for this render pass
    smartShiftsState.cachedTeamEmployees = getTeamEmployees();
    smartShiftsState.groupIndex = buildGroupIndex(data.shifts || []);

    if (smartShiftsState.currentView === 'day') {
        renderSmartShiftsDay();
    } else {
        renderSmartShiftsWeek();
    }

    Navigation.renderNavigation();
    // Also after changes: a released week goes into draft mode then
    updateWeekReleaseButton();
    renderHoursSidebar();
    updateFilterBar();
}


/**
 * Loads weekend and night pools in parallel, but only for visible areas that
 * have a matching shift in the week (otherwise two requests per area on
 * every render)
 */
async function loadPoolsForSmartShifts() {
    const monday = getMondayOfWeek(currentWeek.year, currentWeek.week);
    const visible = new Set(visibleAreas().map(b => b.id));
    const needed = new Map();
    for (const shift of data.shifts) {
        if (!visible.has(shift.area_id)) continue;
        const day = new Date(monday);
        day.setDate(monday.getDate() + shift.weekday - 1);
        const kind = poolKindOfShift(shift, formatLocalDate(day));
        if (kind) needed.set(`${kind}|${shift.area_id}`, [kind, shift.area_id]);
    }
    // Load completely first, then swap: a render in between sees the old state
    const pools = { we: {}, nacht: {} };
    await Promise.all([...needed.values()].map(async ([kind, areaId]) => {
        pools[kind][areaId] = await getPoolMembersForArea(areaId, kind);
    }));
    smartShiftsState.poolCache = pools;
}

function visibleAreas() {
    const ids = smartShiftsState.selectedAreaIds;
    return ids.length > 0 ? data.areas.filter(b => ids.includes(b.id)) : data.areas;
}

/**
 * Shifts of an area on a day, filtered by the cell filters (understaffed,
 * without lead, with absence conflict)
 */
function shiftsForAreaAndDay(area, date) {
    const weekday = isoWeekday(date);
    const shifts = data.shifts.filter(s => s.area_id === area.id && s.weekday === weekday);

    const active = Object.keys(CELL_FILTERS).filter(field => smartShiftsState[field]);
    if (active.length === 0) return shifts;

    return shifts.filter(shift => active.every(field => CELL_FILTERS[field](shift, date)));
}

// Day notes and events of a day
function dayNotesHtml(date) {
    const notes = smartShiftsState.currentNotes || [];
    return [
        ...Notes.getDayNotes(notes, date).map(n => Notes.renderDayNote(n)),
        ...Notes.getEvents(notes, date).map(e => Notes.renderEvent(e))
    ].join('');
}

function weekNotesHtml() {
    return Notes.renderWeekNotesBanner(Notes.getWeekNotes(smartShiftsState.currentNotes || []));
}

// Day view
function renderSmartShiftsDay() {
    const container = document.getElementById('smartshifts-container');
    const day = smartShiftsState.currentDate;
    const date = formatLocalDate(day);
    const dayNotesHTML = dayNotesHtml(date);

    const areas = visibleAreas();
    if (areas.length === 0) {
        container.innerHTML = '<div class="empty-state">' + tHtml('ui_planning.empty_no_areas_hint') + '</div>';
        return;
    }

    const cardsHTML = areas.map(area => renderAreaCard(area, date)).join('');

    // Notes of the week and the day also on days without shifts
    container.innerHTML = `
        ${weekNotesHtml()}
        ${dayNotesHTML ? `<div class="day-notes-container u-mb-12">${dayNotesHTML}</div>` : ''}
        ${cardsHTML.trim() ? `<div class="bereich-cards-container">${cardsHTML}</div>` : `<div class="empty-state">${tHtml('ui_planning.empty_no_shifts_day')}</div>`}
    `;

    updateWeekLayoutToggle();
}

// Week view: horizontal or vertical layout
function renderSmartShiftsWeek() {
    if (smartShiftsState.weekLayout === 'horizontal') {
        renderSmartShiftsWeekHorizontal();
    } else {
        renderSmartShiftsWeekVertical();
    }
    updateWeekLayoutToggle();
}

function updateWeekLayoutToggle() {
    const toggleBtn = document.getElementById('week-layout-toggle');
    if (!toggleBtn) return;

    // Only visible in the week view, icon matching the current layout
    toggleBtn.hidden = smartShiftsState.currentView !== 'week';
    if (smartShiftsState.weekLayout === 'horizontal') {
        toggleBtn.textContent = '☰';
        toggleBtn.title = t('ui_planning.layout_to_vertical');
    } else {
        toggleBtn.textContent = '▤';
        toggleBtn.title = t('ui_planning.layout_to_horizontal');
    }
}

// Horizontal week view: areas as rows, days as columns
function renderSmartShiftsWeekHorizontal() {
    const container = document.getElementById('smartshifts-container');
    const areas = visibleAreas();

    if (areas.length === 0) {
        container.innerHTML = '<div class="empty-state">' + tHtml('ui_planning.empty_no_areas') + '</div>';
        return;
    }

    const rowsHTML = areas.map(area => {
        const dayGroupsHTML = currentWeek.dates.map(dateInfo => {
            const shifts = shiftsForAreaAndDay(area, dateInfo.date);
            if (shifts.length === 0) return '';

            const weekday = getWeekdayNameFromDate(dateInfo.date);
            const holiday = holidayOn(dateInfo.date);
            const companyHoliday = getCompanyHoliday(dateInfo.date);
            const holidayBadge = holiday ? ` <span class="feiertag-badge-inline">${escapeHtml(holiday.name)}</span>` : '';
            const companyHolidayBadge = companyHoliday ? ` <span class="betriebsferien-badge-inline">${escapeHtml(companyHoliday.label)}</span>` : '';
            const holidayClass = holiday ? ' day-header-feiertag' : (companyHoliday ? ' day-header-betriebsferien' : '');
            const dayNotesHTML = dayNotesHtml(dateInfo.date);

            // Date like "Mo 23.11"
            const dateParts = dateInfo.date_short.split('.');
            const dateDisplay = `${weekday.substring(0, 2)} ${dateParts[0]}.${dateParts[1]}`;

            return `
                <div class="day-group">
                    <div class="day-header-block${holidayClass}">${dateDisplay}${holidayBadge}${companyHolidayBadge}</div>
                    ${dayNotesHTML ? `<div class="day-notes-inline">${dayNotesHTML}</div>` : ''}
                    <div class="day-cells">
                        ${renderDayShifts(shifts, dateInfo.date)}
                    </div>
                </div>
            `;
        }).join('');

        // Leave out the area row if the week (after filtering) has no shifts
        if (!dayGroupsHTML.trim()) return '';

        return `
            <div class="bereich-row-horizontal bereich-farbrand" data-area-id="${escapeAttr(area.id)}" data-style-border-left-color="${escapeAttr(safeColor(area.color, 'transparent'))}">
                <div class="bereich-row-header">
                    <h3>${escapeHtml(area.name)}</h3>
                </div>
                <div class="bereich-row-content">
                    ${dayGroupsHTML}
                </div>
            </div>
        `;
    }).join('');

    container.innerHTML = `
        ${weekNotesHtml()}
        ${rowsHTML.trim()
            ? `<div class="week-horizontal-container">${rowsHTML}</div>`
            : `<div class="empty-state">${tHtml('ui_planning.empty_no_shifts_week')}</div>`}
    `;
}

// Vertical week view: days as sections, areas below
function renderSmartShiftsWeekVertical() {
    const container = document.getElementById('smartshifts-container');
    const areas = visibleAreas();

    if (areas.length === 0) {
        container.innerHTML = '<div class="empty-state">' + tHtml('ui_planning.empty_no_areas') + '</div>';
        return;
    }

    const sectionsHTML = currentWeek.dates.map(dateInfo => {
        const cardsHTML = areas.map(area => renderAreaCard(area, dateInfo.date)).join('');
        const weekday = getWeekdayNameFromDate(dateInfo.date);

        const holiday = holidayOn(dateInfo.date);
        const companyHoliday = getCompanyHoliday(dateInfo.date);
        const holidayBadge = holiday ? formatHolidayBadgeShort(holiday) : '';
        const companyHolidayBadge = companyHoliday ? ` <span class="betriebsferien-badge">${escapeHtml(companyHoliday.label)}</span>` : '';
        const holidayClass = holiday ? ' feiertag' : (companyHoliday ? ' betriebsferien' : '');
        const dayNotesHTML = dayNotesHtml(dateInfo.date);

        return `
            <div class="smartshifts-day-section">
                <div class="smartshifts-day-header${holidayClass}">
                    ${weekday}, ${dateInfo.date_short}${holidayBadge}${companyHolidayBadge}
                </div>
                ${dayNotesHTML ? `<div class="day-notes-container">${dayNotesHTML}</div>` : ''}
                <div class="bereich-cards-container">
                    ${cardsHTML}
                </div>
            </div>
        `;
    }).join('');

    container.innerHTML = weekNotesHtml() + sectionsHTML;
}

// Area card of a day; left out without matching shifts
function renderAreaCard(area, date) {
    const shifts = shiftsForAreaAndDay(area, date);
    if (shifts.length === 0) return '';

    return `
        <div class="bereich-card bereich-farbrand" data-area-id="${escapeAttr(area.id)}" data-style-border-left-color="${escapeAttr(safeColor(area.color, 'transparent'))}">
            <div class="card-header">
                <h3>${escapeHtml(area.name)}</h3>
                <div class="status-badges">
                    ${statusBadgesHtml(shifts.map(shift => getCellStatus(shift, date)))}
                </div>
            </div>
            <div class="card-body">
                <div class="shifts-row">
                    ${renderDayShifts(shifts, date)}
                </div>
            </div>
        </div>
    `;
}

export {
    renderSmartShifts,
    updateWeekLayoutToggle
};
