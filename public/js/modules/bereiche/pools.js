/**
 * Areas: weekend pool and night pool
 */

import { loadWeekendPoolAPI, loadNightPoolAPI, saveWeekendPoolAPI, saveNightPoolAPI } from './api.js';
import { bindOnce, escapeAttr, escapeHtml } from '../../core/utils.js';
import { t, tHtml } from '../../core/i18n.js';

const POOLS = {
    weekend: {
        load: loadWeekendPoolAPI,
        save: saveWeekendPoolAPI,
        prefix: 'we-pool',
        badge: 'bereich-we-pool-count',
        countKey: 'ui_employees.areas_pool_we_count',
        lastKey: 'ui_employees.areas_pool_we_last',
        noneKey: 'ui_employees.areas_pool_we_none'
    },
    night: {
        load: loadNightPoolAPI,
        save: saveNightPoolAPI,
        prefix: 'nacht-pool',
        badge: 'bereich-nacht-pool-count',
        countKey: 'ui_employees.areas_pool_night_count',
        lastKey: 'ui_employees.areas_pool_night_last',
        noneKey: 'ui_employees.areas_pool_night_none'
    }
};

// Per pool the employees with in_pool; null = not loaded yet
const state = { weekend: null, night: null };

export function resetPoolState() {
    state.weekend = null;
    state.night = null;
}

/**
 * Loads a pool once per opened dialog. Shows the eligible employees and all
 * current members, even those not eligible right now (e.g. because of a
 * temporary rule): the whole list is saved, otherwise they would silently
 * drop out of the pool.
 * @param {'weekend'|'night'} kind
 */
export async function loadPool(kind, areaId) {
    if (state[kind]) return;
    const pool = POOLS[kind];
    const [members, eligible] = await Promise.all([pool.load(areaId, false), pool.load(areaId, true)]);
    const memberOf = (id) => members.find(pm => pm.employee_id === id);

    const list = eligible.map(m => ({ id: m.id, name: m.name, in_pool: !!memberOf(m.id), ...dutyInfo(memberOf(m.id)) }));
    for (const pm of members) {
        if (!list.some(m => m.id === pm.employee_id)) {
            list.push({ id: pm.employee_id, name: pm.employee_name, in_pool: true, not_eligible: true, ...dutyInfo(pm) });
        }
    }
    state[kind] = list;
    initializeFilter(kind);
    renderPool(kind);
    updateCount(kind);
}

function dutyInfo(member) {
    return {
        last_date: member?.last_date || null,
        days_since_last: member?.days_since_last ?? null
    };
}

// Members first, then whoever has gone longest without a duty
function compare(a, b) {
    if (a.in_pool !== b.in_pool) return a.in_pool ? -1 : 1;
    if ((a.last_date === null) !== (b.last_date === null)) return a.last_date === null ? -1 : 1;
    if (a.last_date && b.last_date && a.last_date !== b.last_date) {
        return a.last_date.localeCompare(b.last_date);
    }
    return a.name.localeCompare(b.name);
}

function renderPool(kind) {
    const pool = POOLS[kind];
    const container = document.getElementById(`${pool.prefix}-list`);
    const search = document.getElementById(`${pool.prefix}-search`)?.value.toLowerCase() || '';
    const filtered = state[kind].filter(m => !search || m.name.toLowerCase().includes(search)).sort(compare);

    if (filtered.length === 0) {
        container.innerHTML = `<p class="ma-empty">${tHtml('ui_employees.areas_no_employees')}</p>`;
        return;
    }

    container.innerHTML = filtered.map(m => {
        let info = '';
        if (m.in_pool && m.last_date) {
            info = t(pool.lastKey, { days: Math.floor(m.days_since_last) });
        } else if (m.in_pool) {
            info = t(pool.noneKey);
        }
        if (m.not_eligible) {
            info += `${info ? ' · ' : ''}${t('ui_employees.areas_pool_not_eligible')}`;
        }
        return `
            <div class="mitarbeiter-checkbox-item">
                <label>
                    <input type="checkbox" data-employee-id="${escapeAttr(m.id)}" ${m.in_pool ? 'checked' : ''}>
                    <span><strong>${escapeHtml(m.name)}</strong></span>
                    ${info ? `<span class="u-text-12 u-muted">${escapeHtml(info)}</span>` : ''}
                </label>
            </div>
        `;
    }).join('');
}

function updateCount(kind) {
    const pool = POOLS[kind];
    const count = state[kind].filter(m => m.in_pool).length;
    document.getElementById(`${pool.prefix}-count`).textContent = t(pool.countKey, { count });

    const badge = document.getElementById(pool.badge);
    badge.textContent = count;
    badge.hidden = count === 0;
}

/** Search, "select all" and checkboxes of a pool (bound once) */
function initializeFilter(kind) {
    const pool = POOLS[kind];
    const search = document.getElementById(`${pool.prefix}-search`);
    if (search) search.value = '';

    const list = document.getElementById(`${pool.prefix}-list`);
    if (!bindOnce(list)) return;

    let timer;
    search?.addEventListener('input', () => {
        clearTimeout(timer);
        timer = setTimeout(() => renderPool(kind), 300);
    });
    document.getElementById(`${pool.prefix}-select-all`)?.addEventListener('click', () => {
        state[kind].forEach(m => { m.in_pool = true; });
        renderPool(kind);
        updateCount(kind);
    });
    list.addEventListener('change', (e) => {
        const id = e.target.dataset?.employeeId;
        const employee = state[kind].find(m => String(m.id) === String(id));
        if (employee) {
            employee.in_pool = e.target.checked;
            updateCount(kind);
        }
    });
}

/** Saves the loaded pools; pools that were not opened stay unchanged */
export async function savePools(areaId) {
    for (const kind of Object.keys(POOLS)) {
        if (state[kind]) {
            await POOLS[kind].save(areaId, state[kind].filter(m => m.in_pool).map(m => m.id));
        }
    }
}
