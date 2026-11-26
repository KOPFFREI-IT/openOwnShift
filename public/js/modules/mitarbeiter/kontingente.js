/**
 * Employees: leave allowances in the employee dialog
 */

import { api } from '../../core/api.js';
import { escapeAttr, escapeHtml, formatDays, safeColor } from '../../core/utils.js';
import { tHtml } from '../../core/i18n.js';
import { readableColor } from '../../core/branding.js';

export async function loadEmployeeAllowances(employeeId) {
    const container = document.getElementById('mitarbeiter-kontingent-info');
    const yearDisplay = document.getElementById('kontingent-jahr-display');
    const year = new Date().getFullYear();
    
    if (yearDisplay) {
        yearDisplay.textContent = `(${year})`;
    }
    
    if (!container) return;
    
    container.innerHTML = `<div class="loading">${tHtml('ui_employees.loading')}</div>`;
    
    try {
        const allowances = await api.get(`/leave/admin/allowances/employee/${employeeId}?year=${year}`);
        
        if (allowances.length === 0) {
            container.innerHTML = '';
            return;
        }
        
        let html = '<div class="allowance-list">';
        
        allowances.forEach(k => {
            const percent = k.total > 0 ? Math.min(100, Math.max(0, Math.round((k.available / k.total) * 100))) : 0;
            const level = percent > 50 ? 'is-high' : percent > 20 ? 'is-medium' : '';
            
            html += `
                <div class="allowance-row">
                    <span class="allowance-name" data-style-color="${escapeAttr(readableColor(safeColor(k.type_color, 'inherit')))}">${escapeHtml(k.type_name)}</span>
                    <div class="allowance-track">
                        <div class="allowance-fill ${level}" data-style-width="${percent}%"></div>
                    </div>
                    <span class="allowance-value">
                        ${tHtml('ui_employees.allowance_days').replace('{available}', `<strong>${escapeHtml(formatDays(k.available))}</strong>`).replace('{total}', escapeHtml(formatDays(k.total)))}
                    </span>
                </div>
            `;
        });
        
        html += '</div>';
        html += `<p class="allowance-summary">
            ${tHtml('ui_employees.allowance_summary', {
                taken: allowances.reduce((sum, k) => sum + (k.taken || 0), 0),
                planned: allowances.reduce((sum, k) => sum + (k.planned || 0), 0),
                requested: allowances.reduce((sum, k) => sum + (k.requested || 0), 0)
            })}
        </p>`;
        
        container.innerHTML = html;
        
    } catch (error) {
        console.error('[Employees] Failed to load allowances:', error);
        container.innerHTML = `<p class="u-m-0 u-danger">${tHtml('ui_employees.allowance_load_error')}</p>`;
    }
}
