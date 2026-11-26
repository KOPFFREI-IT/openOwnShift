/**
 * Team link page (woche.html#<token>): shows the released schedule of a week
 * without login. The token is in the fragment, so it appears neither in the
 * page request nor in referrers. The data request sends it in the POST body,
 * so it stays out of web server logs too.
 */

import { addWeeks, escapeAttr, escapeHtml, formatLocalDate, formatDayMonth, isoWeek, safeColor } from './core/utils.js';
import { setPrimaryColor } from './core/branding.js';
import { t, tHtml, translatePage } from './core/i18n.js';
import { errorOf, responseData } from './core/api.js';
import { watchDataStyles } from './core/data-styles.js';

watchDataStyles();

const token = decodeURIComponent(location.hash.slice(1));
const content = document.getElementById('woche-inhalt');
let week = isoWeek(new Date());

function showNotice(text) {
    content.innerHTML = `<p class="woche-hinweis">${escapeHtml(text)}</p>`;
}

function dayCard(day, showArea, today) {
    const heading = `${escapeHtml(day.weekday_name)}, ${formatDayMonth(day.date)}`;
    const shifts = day.shifts.length
        ? day.shifts.map(s => `
            <li class="woche-schicht" data-style-border-left-color="${escapeAttr(safeColor(s.color, '#94a3b8'))}">
                <div class="woche-zeit">${escapeHtml(s.start_time)}–${escapeHtml(s.end_time)}</div>
                <div>
                    <div class="woche-name">${escapeHtml(s.name)}${showArea ? ` <span class="woche-bereich">${escapeHtml(s.area_name)}</span>` : ''}</div>
                    <div class="woche-personen">${s.employees.length ? s.employees.map(escapeHtml).join(', ') : `<em>${tHtml('ui_week_view.still_open')}</em>`}</div>
                </div>
            </li>`).join('')
        : `<li class="woche-frei">${tHtml('ui_week_view.no_shifts')}</li>`;
    return `<section class="woche-tag${day.date === today ? ' heute' : ''}"${day.date === today ? ' id="heute"' : ''}>
        <h2>${escapeHtml(heading)}${day.date === today ? ` <span class="woche-heute">${tHtml('ui_week_view.today')}</span>` : ''}</h2>
        <ul>${shifts}</ul>
    </section>`;
}

async function load() {
    document.getElementById('woche-titel').textContent = t('ui_week_view.week_title', { week: week.week, year: week.year });
    if (!token) return showNotice(t('ui_week_view.link_incomplete'));

    let response;
    try {
        response = await fetch('api.php/team-link/view', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ token, year: week.year, week: week.week }),
        });
    } catch {
        return showNotice(t('ui_week_view.no_connection'));
    }
    const body = await response.json().catch(() => ({}));
    if (!response.ok) return showNotice(errorOf(body).message || t('ui_week_view.load_failed'));
    let data;
    try {
        data = responseData(body) || {};
    } catch {
        return showNotice(t('ui_week_view.load_failed'));
    }

    document.getElementById('woche-betrieb').textContent = data.company || t('ui_week_view.title');
    document.title = t('ui_week_view.document_title', { company: data.company || 'OwnShift' });
    if (data.color) setPrimaryColor(data.color);

    const days = data.days || [];
    if (!days.some(day => day.shifts.length)) {
        return showNotice(t('ui_week_view.not_released'));
    }
    const areas = new Set(days.flatMap(day => day.shifts.map(s => s.area_name)));
    const today = formatLocalDate(new Date());
    content.innerHTML = days.map(day => dayCard(day, areas.size > 1, today)).join('');
    document.getElementById('heute')?.scrollIntoView({ block: 'start' });
}

document.getElementById('woche-zurueck').addEventListener('click', () => { week = addWeeks(week.year, week.week, -1); load(); });
document.getElementById('woche-vor').addEventListener('click', () => { week = addWeeks(week.year, week.week, 1); load(); });
// Another link in the same window (only the fragment changes)
window.addEventListener('hashchange', () => location.reload());
translatePage();
load();
