/**
 * Leave management: approved, rejected and cancelled absences with filters and paging
 */

import { api } from '../../core/api.js';
import { t, tHtml } from '../../core/i18n.js';
import { statusBadge } from '../../core/abwesenheitsstatus.js';
import { absenceDays, escapeAttr, escapeHtml, fillYearSelect, formatDate, formatDateTime, getWeeksInYear, withUnit, safeColor } from '../../core/utils.js';
import { readableColor } from '../../core/branding.js';

// State for paging and filters
const decidedState = {
    page: 1,
    perPage: 15,
    year: '',
    month: '',
    week: '',
    totalPages: 1,
    total: 0
};

/**
 * Fills the filters (year, week) and registers the filter and paging buttons.
 */
export function initDecidedRequests() {
    const yearSelect = document.getElementById('bearbeitete-filter-jahr');
    const monthSelect = document.getElementById('bearbeitete-filter-monat');
    const weekSelect = document.getElementById('bearbeitete-filter-kw');

    if (!yearSelect) return;

    // Last 3 years, current and next year after "all years"
    fillYearSelect(yearSelect, { before: 3, after: 1, append: true });

    for (let week = 1; week <= 53; week++) {
        const option = document.createElement('option');
        option.value = week;
        option.textContent = t('ui_leave.week_option', { week });
        weekSelect.appendChild(option);
    }

    yearSelect.addEventListener('change', () => {
        const hasYear = !!yearSelect.value;
        monthSelect.disabled = !hasYear;
        weekSelect.disabled = !hasYear;

        // Without a year, month and week do not apply
        if (!hasYear) {
            monthSelect.value = '';
            weekSelect.value = '';
            decidedState.month = '';
            decidedState.week = '';
        }

        // Week 53 only in years that have it (otherwise the server answers 400)
        const week53 = weekSelect.querySelector('option[value="53"]');
        if (week53) {
            week53.hidden = week53.disabled = hasYear && getWeeksInYear(Number(yearSelect.value)) < 53;
            if (week53.disabled && weekSelect.value === '53') {
                weekSelect.value = '';
                decidedState.week = '';
            }
        }

        decidedState.year = yearSelect.value;
        decidedState.page = 1;
        loadDecidedRequests();
    });

    // Month and week exclude each other
    monthSelect.addEventListener('change', () => {
        if (monthSelect.value) {
            weekSelect.value = '';
            decidedState.week = '';
        }
        decidedState.month = monthSelect.value;
        decidedState.page = 1;
        loadDecidedRequests();
    });

    weekSelect.addEventListener('change', () => {
        if (weekSelect.value) {
            monthSelect.value = '';
            decidedState.month = '';
        }
        decidedState.week = weekSelect.value;
        decidedState.page = 1;
        loadDecidedRequests();
    });

    document.getElementById('bearbeitete-prev')?.addEventListener('click', () => {
        if (decidedState.page > 1) {
            decidedState.page--;
            loadDecidedRequests();
        }
    });
    document.getElementById('bearbeitete-next')?.addEventListener('click', () => {
        if (decidedState.page < decidedState.totalPages) {
            decidedState.page++;
            loadDecidedRequests();
        }
    });
}

export async function loadDecidedRequests() {
    const container = document.getElementById('bearbeitete-antraege-container');
    if (container) {
        container.innerHTML = `<div class="loading">${tHtml('ui_leave.loading')}</div>`;
    }

    try {
        let url = `/leave/admin/requests?status=approved,rejected,cancelled&page=${decidedState.page}&per_page=${decidedState.perPage}`;
        if (decidedState.year) url += `&year=${decidedState.year}`;
        if (decidedState.month) url += `&month=${decidedState.month}`;
        if (decidedState.week) url += `&week=${decidedState.week}`;

        const response = await api.get(url);

        decidedState.total = response.pagination.total;
        decidedState.totalPages = response.pagination.total_pages;

        renderDecidedRequests(response.items);
        updateDecidedPagination();
    } catch (error) {
        console.error('[LeaveAdmin] Failed to load decided requests:', error);
        if (container) {
            container.innerHTML = `<div class="u-danger">${tHtml('ui_leave.load_failed')}</div>`;
        }
        hidePagination();
    }
}

function updateDecidedPagination() {
    const paginationDiv = document.getElementById('bearbeitete-pagination');
    if (!paginationDiv) return;

    // Show only with more than one page
    if (decidedState.totalPages <= 1 && decidedState.total <= decidedState.perPage) {
        paginationDiv.hidden = true;
        return;
    }

    paginationDiv.hidden = false;

    const start = (decidedState.page - 1) * decidedState.perPage + 1;
    const end = Math.min(decidedState.page * decidedState.perPage, decidedState.total);

    document.getElementById('bearbeitete-pagination-info').textContent = t('ui_leave.pagination_info', { start, end, total: decidedState.total });
    document.getElementById('bearbeitete-page-info').textContent = t('ui_leave.page_info', { page: decidedState.page, pages: decidedState.totalPages });
    document.getElementById('bearbeitete-prev').disabled = decidedState.page <= 1;
    document.getElementById('bearbeitete-next').disabled = decidedState.page >= decidedState.totalPages;
}

function hidePagination() {
    const paginationDiv = document.getElementById('bearbeitete-pagination');
    if (paginationDiv) {
        paginationDiv.hidden = true;
    }
}

function renderDecidedRequests(requests) {
    const container = document.getElementById('bearbeitete-antraege-container');
    if (!container) return;

    if (requests.length === 0) {
        const filterActive = decidedState.year || decidedState.month || decidedState.week;
        container.innerHTML = `<div class="urlaub-empty">
            ${filterActive ? tHtml('ui_leave.no_results_for_period') : tHtml('ui_leave.no_processed')}
        </div>`;
        hidePagination();
        return;
    }

    let html = '<div class="u-grid u-gap-12">';

    requests.forEach(request => {
        const fromDate = formatDate(request.start_date);
        const toDate = formatDate(request.end_date);
        const isRequest = !!request.requested_by;
        const dayCount = withUnit(absenceDays(request), tHtml('ui_leave.day'), tHtml('ui_leave.days'));

        // Show the absence type only if it is not vacation
        const typeLabel = request.type_name && request.type_id !== 'vacation'
            ? `<div class="urlaub-pill" data-style-background-color="${escapeAttr(readableColor(safeColor(request.type_color, '#6b7280')))}">${escapeHtml(request.type_name)}</div>`
            : '';

        html += `
            <div class="urlaub-antrag urlaub-antrag-erledigt">
                <div class="u-flex u-justify-between u-items-center">
                    <div class="u-grow">
                        <div class="u-flex u-items-center u-gap-12 u-mb-4 u-wrap">
                            <div class="urlaub-antrag-name">${escapeHtml(request.employee_name || t('ui_leave.employee'))}</div>
                            ${typeLabel}
                            ${statusBadge(request)}
                            ${!isRequest ? '<div class="urlaub-pill urlaub-pill-muted">' + tHtml('ui_leave.manual') + '</div>' : ''}
                        </div>
                        <div class="u-text-14 u-secondary u-mb-4">
                            <strong>${fromDate} - ${toDate}</strong> • ${dayCount}
                        </div>
                        ${request.rejection_reason ? `<div class="u-text-13 u-danger u-mt-4">${tHtml('ui_leave.reason', { reason: request.rejection_reason })}</div>` : ''}
                        ${request.cancellation_reason ? `<div class="u-text-13 u-secondary u-mt-4">${tHtml('ui_leave.cancellation_reason_label')} ${escapeHtml(request.cancellation_reason)}</div>` : ''}
                        ${request.decided_at ? `<div class="u-text-12 u-muted u-mt-4">
                            ${tHtml('ui_leave.decided_at', { time: formatDateTime(request.decided_at) })}
                        </div>` : ''}
                        ${isRequest && request.requested_at ? `<div class="u-text-12 u-muted u-mt-4">
                            ${tHtml('ui_leave.requested_at', { time: formatDateTime(request.requested_at) })}
                        </div>` : ''}
                    </div>
                </div>
            </div>
        `;
    });

    html += '</div>';
    container.innerHTML = html;
}
