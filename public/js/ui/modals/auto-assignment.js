/**
 * Auto planner
 *
 * Three-step wizard that fills the open positions of the week
 * automatically: analysis and options, preview of the proposals, saving.
 * Scoring and rendering live in ui/modals/auto-assignment/.
 */

import { api } from '../../core/api.js';
import { data, currentWeek } from '../../core/data.js';
import { bindOnce, formatDayMonth } from '../../core/utils.js';
import { showAlert } from '../dialogs.js';
import { t, tHtml } from '../../core/i18n.js';
import { addTeamAssignment } from '../../modules/smartshifts/assignments.js';
import { renderSmartShifts } from '../../modules/smartshifts/rendering.js';
import { monthOfWeek, monthlyReportUrl } from '../hours-sidebar/zustand.js';
import {
    getAvailableEmployees,
    getAvailableLeads,
    collectOpenPositions,
    calculateWeekStats,
    generateProposals,
    hoursForecast
} from './auto-assignment/bewertung.js';
import { renderAreaFilter, renderProposalsTable, renderHoursBalance } from './auto-assignment/darstellung.js';

const wizardState = {
    currentStep: 1,
    options: {
        balanceHours: true,
        allowSoftConflicts: true,
        maxUtilization: 100
    },
    selectedAreaIds: [], // empty = all
    proposals: [],
    weekStats: {},
    monthlyData: null
};

/**
 * Opens the auto planner for the shown week
 */
export async function openAutoAssignmentWizard() {
    const modal = document.getElementById('modal-auto-assignment');
    if (!modal) {
        console.error('Auto assignment modal not found');
        return;
    }
    bindDialog(modal);

    wizardState.currentStep = 1;
    wizardState.options.balanceHours = true;
    wizardState.options.allowSoftConflicts = true;
    wizardState.options.maxUtilization = 100;
    wizardState.selectedAreaIds = [];
    wizardState.proposals = [];
    wizardState.monthlyData = null;

    showStep(1);
    modal.classList.add('active');

    // The month data goes into the scoring
    await loadMonthData();
    analyzeCurrentWeek();
    renderAreaFilter(data.areas || [], wizardState.selectedAreaIds);

    document.getElementById('option-balance-hours').checked = true;
    document.getElementById('option-allow-soft-conflicts').checked = true;
    const slider = document.getElementById('option-max-auslastung');
    if (slider) slider.value = 100;
    const sliderValue = document.getElementById('max-auslastung-value');
    if (sliderValue) sliderValue.textContent = '100%';
}

/**
 * Loads the month data of the month of the shown week for the chosen areas
 */
async function loadMonthData() {
    const target = monthOfWeek();
    if (!target) return;
    try {
        wizardState.monthlyData = await api.get(monthlyReportUrl(target, wizardState.selectedAreaIds));
    } catch (error) {
        console.error('Failed to load the month data:', error);
        wizardState.monthlyData = null;
    }
}

function closeWizard() {
    document.getElementById('modal-auto-assignment')?.classList.remove('active');
}

/**
 * Registers the listeners of the dialog (once)
 */
function bindDialog(modal) {
    if (!bindOnce(modal)) return;

    document.getElementById('close-auto-assignment')?.addEventListener('click', closeWizard);
    document.getElementById('btn-auto-assignment-cancel')?.addEventListener('click', closeWizard);
    document.getElementById('btn-auto-assignment-next')?.addEventListener('click', handleNext);
    document.getElementById('btn-auto-assignment-back')?.addEventListener('click', () => {
        if (wizardState.currentStep === 2) showStep(1);
    });

    document.getElementById('option-balance-hours')?.addEventListener('change', (e) => {
        wizardState.options.balanceHours = e.target.checked;
    });
    document.getElementById('option-allow-soft-conflicts')?.addEventListener('change', (e) => {
        wizardState.options.allowSoftConflicts = e.target.checked;
    });
    document.getElementById('option-max-auslastung')?.addEventListener('input', (e) => {
        wizardState.options.maxUtilization = parseInt(e.target.value, 10);
        document.getElementById('max-auslastung-value').textContent = e.target.value + '%';
    });

    document.getElementById('auto-assignment-bereich-filter')?.addEventListener('click', (e) => {
        const chip = e.target.closest('.bereich-filter-chip');
        if (chip) toggleAreaFilter(chip.dataset.areaId);
    });

    const tbody = document.getElementById('proposals-table-body');
    tbody?.addEventListener('click', (e) => {
        const button = e.target.closest('.btn-accept, .btn-skip');
        if (button && !button.disabled) {
            setProposalAccepted(parseInt(button.dataset.index, 10), button.classList.contains('btn-accept'));
        }
    });

    // Expand and collapse the categories of the hours forecast
    document.querySelector('#modal-auto-assignment .hours-balance-section')?.addEventListener('click', (e) => {
        const header = e.target.closest('.balance-header');
        const content = header?.closest('.balance-category')?.querySelector('.balance-content');
        if (!content) return;

        const isExpanded = !content.hidden;
        content.hidden = isExpanded;
        header.classList.toggle('expanded', !isExpanded);
        header.setAttribute('aria-expanded', String(!isExpanded));
        const toggle = header.querySelector('.balance-toggle');
        if (toggle) toggle.textContent = isExpanded ? '▶' : '▼';
    });
}

// ============================================
// STEPS
// ============================================

function handleNext() {
    if (wizardState.currentStep === 1) {
        wizardState.proposals = generateProposals(
            collectOpenPositions(wizardState.selectedAreaIds),
            wizardState.weekStats,
            wizardState.options
        );
        showProposals();
        showStep(2);
    } else if (wizardState.currentStep === 2) {
        executeProposals();
    } else if (wizardState.currentStep === 3) {
        closeWizard();
    }
}

function acceptedCount() {
    return wizardState.proposals.filter(p => p.accepted && p.candidate).length;
}

function showStep(step) {
    wizardState.currentStep = step;

    [1, 2, 3].forEach(n => {
        document.getElementById(`auto-assignment-step-${n}`).hidden = step !== n;
    });

    const backBtn = document.getElementById('btn-auto-assignment-back');
    if (backBtn) backBtn.hidden = step !== 2;

    const cancelBtn = document.getElementById('btn-auto-assignment-cancel');
    if (cancelBtn) cancelBtn.hidden = step === 3;

    // Step 3 only shows "done", centered
    const modalFooter = document.querySelector('#modal-auto-assignment .modal-footer');
    modalFooter?.classList.toggle('is-abschluss', step === 3);

    const nextBtn = document.getElementById('btn-auto-assignment-next');
    if (nextBtn) {
        if (step === 1) {
            nextBtn.textContent = t('ui_planning.aa_generate');
            nextBtn.disabled = false;
        } else if (step === 2) {
            updateNextButton();
        } else {
            nextBtn.textContent = t('ui_planning.aa_done');
            nextBtn.disabled = false;
        }
    }

    const title = document.getElementById('auto-assignment-title');
    if (title) {
        const stepTitles = {
            1: t('ui_planning.aa_title_week', { week: currentWeek.week, year: currentWeek.year }),
            2: t('ui_planning.aa_title_preview'),
            3: t('ui_planning.aa_title_result')
        };
        title.textContent = stepTitles[step] || t('ui_planning.aa_title');
    }
}

function updateNextButton() {
    const nextBtn = document.getElementById('btn-auto-assignment-next');
    if (nextBtn && wizardState.currentStep !== 3) {
        const count = acceptedCount();
        nextBtn.textContent = t('ui_planning.aa_save_count', { count });
        nextBtn.disabled = count === 0;
    }
}

// ============================================
// ANALYSIS AND AREAS
// ============================================

function analyzeCurrentWeek() {
    const positions = collectOpenPositions(wizardState.selectedAreaIds);
    document.getElementById('analysis-open-team').textContent = positions.filter(p => p.type === 'team').length;
    document.getElementById('analysis-open-lead').textContent = positions.filter(p => p.type === 'lead').length;
    document.getElementById('analysis-available-ma').textContent = getAvailableEmployees().length;
    document.getElementById('analysis-available-leads').textContent = getAvailableLeads().length;

    wizardState.weekStats = calculateWeekStats(wizardState.monthlyData);
}

function toggleAreaFilter(areaId) {
    const index = wizardState.selectedAreaIds.indexOf(areaId);
    if (index === -1) {
        wizardState.selectedAreaIds.push(areaId);
    } else {
        wizardState.selectedAreaIds.splice(index, 1);
    }
    renderAreaFilter(data.areas || [], wizardState.selectedAreaIds);
    analyzeCurrentWeek();
}

// ============================================
// PROPOSALS
// ============================================

function showProposals() {
    renderProposalsTable(wizardState.proposals);
    renderHoursBalance(hoursForecast(wizardState.weekStats, wizardState.proposals));
    updateNextButton();
}

function setProposalAccepted(index, accepted) {
    const proposal = wizardState.proposals[index];
    if (!proposal) return;
    proposal.accepted = accepted;
    showProposals();
}

// ============================================
// SAVING
// ============================================

async function saveProposal(proposal) {
    const pos = proposal.position;
    const emp = proposal.candidate;
    if (pos.type === 'lead') {
        await api.post('assignments/lead', {
            year: currentWeek.year,
            week: currentWeek.week,
            employee_id: emp.id,
            shift_id: pos.shift.id,
            date: pos.date
        });
        if (!data.scheduleLeads[pos.date]) {
            data.scheduleLeads[pos.date] = {};
        }
        data.scheduleLeads[pos.date][pos.shift.id] = emp.id;
    } else {
        await addTeamAssignment(emp.id, pos.shift.id, pos.date);
    }
}

async function executeProposals() {
    const acceptedProposals = wizardState.proposals.filter(p => p.accepted && p.candidate);
    if (acceptedProposals.length === 0) {
        await showAlert(t('ui_planning.aa_nothing_selected'));
        return;
    }

    showStep(3);

    const progressBar = document.getElementById('execution-progress-bar');
    const progressText = document.getElementById('execution-progress-text');
    const log = document.getElementById('execution-log');
    const result = document.getElementById('execution-result');
    const nextBtn = document.getElementById('btn-auto-assignment-next');

    log.innerHTML = '';
    result.hidden = true;
    // Can only be finished after saving
    if (nextBtn) nextBtn.disabled = true;

    let successCount = 0;
    let errorCount = 0;

    for (let i = 0; i < acceptedProposals.length; i++) {
        const proposal = acceptedProposals[i];
        const emp = proposal.candidate;

        progressBar.style.width = `${Math.round(((i + 1) / acceptedProposals.length) * 100)}%`;
        progressText.textContent = t('ui_planning.aa_progress', { current: i + 1, total: acceptedProposals.length });

        try {
            await saveProposal(proposal);
            successCount++;
            log.insertAdjacentHTML('beforeend', `<div class="log-entry success">${tHtml('ui_planning.aa_log_success', { name: emp.name, shift: proposal.position.shift.name || t('ui_planning.shift_fallback'), date: formatDayMonth(proposal.position.date) })}</div>`);
        } catch (error) {
            errorCount++;
            log.insertAdjacentHTML('beforeend', `<div class="log-entry error">${tHtml('ui_planning.aa_log_error', { name: emp.name, error: error.message || t('ui_planning.unknown_error') })}</div>`);
        }

        // Short pause for the progress display
        await new Promise(resolve => setTimeout(resolve, 50));
    }

    progressBar.style.width = '100%';
    progressText.textContent = t('ui_planning.aa_finished');
    result.hidden = false;

    const resultIcon = document.getElementById('result-icon');
    const resultText = document.getElementById('result-text');
    if (errorCount === 0) {
        resultIcon.textContent = '✅';
        resultText.textContent = t('ui_planning.aa_result_success', { count: successCount });
    } else {
        resultIcon.textContent = '⚠️';
        resultText.textContent = t('ui_planning.aa_result_partial', { success: successCount, failed: errorCount });
    }

    // Redraw the planner right away: the dialog can also be closed with ×
    await renderSmartShifts();

    if (nextBtn) {
        nextBtn.textContent = t('ui_planning.aa_done');
        nextBtn.disabled = false;
    }
}
