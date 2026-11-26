/**
 * Areas: API calls
 */

import { api } from '../../core/api.js';
import { data } from '../../core/data.js';

export async function loadAreas() {
    try {
        data.areas = await api.get('areas');
    } catch (error) {
        console.error('Failed to load areas:', error);
        throw error;
    }
}

export async function createArea(area) {
    return await api.post('areas', area);
}

export async function updateArea(id, area) {
    return await api.put(`areas/${id}`, area);
}

export async function deleteAreaAPI(id) {
    return await api.delete(`areas/${id}`);
}

/**
 * All employees with their assignment to the area (`is_assigned`)
 * @param {number} areaId
 * @returns {Promise<Array>}
 */
export async function loadAreaEmployeesAPI(areaId) {
    return await api.get(`areas/${areaId}/employees`);
}

/**
 * Adds and removes employees of an area in one request
 * @param {number} areaId
 * @param {Array<number>} toAdd - employee IDs to add
 * @param {Array<number>} toRemove - employee IDs to remove
 */
export async function bulkAssignEmployees(areaId, toAdd, toRemove) {
    return await api.post(`areas/${areaId}/employees/bulk`, { add: toAdd, remove: toRemove });
}

/**
 * Members of the area's weekend pool
 * @param {number} areaId
 * @param {boolean} eligible - true: load the eligible employees instead
 * @returns {Promise<Array>} pool members or employee objects
 */
export async function loadWeekendPoolAPI(areaId, eligible = false) {
    const endpoint = eligible
        ? `areas/${areaId}/pools/weekend?eligible=true`
        : `areas/${areaId}/pools/weekend`;

    return await api.get(endpoint);
}

/**
 * @param {number} areaId
 * @param {Array<number>} employeeIds
 */
export async function saveWeekendPoolAPI(areaId, employeeIds) {
    return await api.post(`areas/${areaId}/pools/weekend`, { employee_ids: employeeIds });
}

/**
 * Members of the area's night pool
 * @param {number} areaId
 * @param {boolean} eligible - true: load the eligible employees instead
 * @returns {Promise<Array>} pool members or employee objects
 */
export async function loadNightPoolAPI(areaId, eligible = false) {
    const endpoint = eligible
        ? `areas/${areaId}/pools/night?eligible=true`
        : `areas/${areaId}/pools/night`;

    return await api.get(endpoint);
}

/**
 * @param {number} areaId
 * @param {Array<number>} employeeIds
 */
export async function saveNightPoolAPI(areaId, employeeIds) {
    return await api.post(`areas/${areaId}/pools/night`, { employee_ids: employeeIds });
}
