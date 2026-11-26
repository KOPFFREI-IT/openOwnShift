/**
 * Central client for all backend requests, with loading indicator, error
 * handling and request tracking
 */
import { showAlert, showConfirm } from '../ui/dialogs.js';
import { t } from './i18n.js';
class ApiService {
    constructor() {
        this.baseUrl = 'api.php';
        this.pendingRequests = new Map(); // tracking against duplicate requests
        this.loadingCounter = 0; // global loading counter
        // Counts writes (everything except GET); caches can tell from it that
        // data on the server may have changed
        this.writeCount = 0;
    }

    /**
     * Request with auth header. Errors are shown as a dialog and thrown as an
     * Error; with `showErrors: false` only thrown, so the caller can show them
     * itself (e.g. inline in the employee portal).
     */
    async request(endpoint, options = {}) {
        const normalizedEndpoint = endpoint.startsWith('/') ? endpoint.slice(1) : endpoint;
        const method = options.method || 'GET';

        // Simultaneous identical requests (also double clicks) share one response.
        // The body is part of the key, otherwise different requests to the
        // same endpoint would get lost.
        const requestKey = options.allowDuplicate === true
            ? null
            : `${method} ${normalizedEndpoint} ${typeof options.body === 'string' ? options.body : ''}`;
        if (requestKey && this.pendingRequests.has(requestKey)) {
            return this.pendingRequests.get(requestKey);
        }

        this.showLoading(true);

        const requestPromise = this._doRequest(normalizedEndpoint, options);
        if (requestKey) {
            this.pendingRequests.set(requestKey, requestPromise);
        }

        try {
            return await requestPromise;
        } finally {
            if (requestKey) {
                this.pendingRequests.delete(requestKey);
            }
            // Failed writes count too: the server may have applied parts
            if (method !== 'GET') {
                this.writeCount++;
            }
            this.showLoading(false);
        }
    }

    async _doRequest(endpoint, options) {
        const url = `${this.baseUrl}/${endpoint}`;

        const headers = {
            'Content-Type': 'application/json',
            ...window.auth?.getAuthHeaders(),
            ...options.headers
        };

        const { showErrors = true, allowDuplicate: _allowDuplicate, ...fetchOptions } = options;
        const config = { ...fetchOptions, headers };

        let response;
        try {
            response = await fetch(url, config);
        } catch (error) {
            if (showErrors && error.name !== 'AbortError') {
                await showAlert(t('ui_app.network_error'));
                error.alreadyShown = true;
            }
            throw error;
        }

        await checkForNewVersion(response);
        await this.handleStatusCode(response, showErrors);

        const contentType = response.headers.get('content-type');
        if (contentType && contentType.includes('application/json')) {
            return responseData(await response.json());
        }
        return response.text();
    }

    /**
     * Central status code handling. The server sends errors as
     * { error: { code, message } }. Errors already shown carry alreadyShown, so
     * callers do not report them a second time; callers show 409 conflicts
     * themselves.
     */
    async handleStatusCode(response, showErrors = true) {
        if (response.ok) return;

        const status = response.status;
        const body = await response.json().catch(() => ({}));
        const { code, message: serverMessage, details } = errorOf(body);
        const failure = (message, shown) => {
            const err = new Error(message);
            err.status = status;
            err.code = code;
            err.error = message;
            err.details = details;
            err.data = body;
            err.alreadyShown = shown;
            return err;
        };

        if (status === 401) {
            if (showErrors) {
                await showAlert(t('ui_app.session_expired'));
            }
            if (window.auth?.logout) {
                window.auth.logout();
            } else {
                window.location.href = 'login.html';
            }
            throw failure('Unauthorized', true);
        }

        if (status === 503 && code === 'update_required') {
            // Pending database update: the update assistant takes over
            window.location.href = 'update.html';
            throw failure(serverMessage || t('ui_app.update_required'), false);
        }

        if (status === 409) {
            throw failure(serverMessage || t('ui_app.conflict'), false);
        }

        if (status === 403 && code === 'password_change_required') {
            // The server only lets the user continue after the password change
            window.location.href = 'change-password.html';
            throw failure(serverMessage, true);
        }

        const message = serverMessage || (status === 403
            ? t('ui_app.forbidden')
            : status >= 500
                ? t('ui_app.server_error')
                : t('ui_app.error_status', { status }));
        if (!showErrors) {
            throw failure(message, false);
        }
        await showAlert(message);
        throw failure(message, true);
    }

    /**
     * Loading indicator: shown only after 150 ms (no flicker on fast requests)
     */
    showLoading(show) {
        if (show) {
            this.loadingCounter++;
            if (!this.loadingTimeout) {
                this.loadingTimeout = setTimeout(() => {
                    const indicator = document.getElementById('global-loading-indicator');
                    if (indicator && this.loadingCounter > 0) {
                        indicator.hidden = false;
                    }
                }, 150);
            }
        } else {
            this.loadingCounter = Math.max(0, this.loadingCounter - 1);
            // Hide at once when all requests are done
            if (this.loadingCounter === 0) {
                if (this.loadingTimeout) {
                    clearTimeout(this.loadingTimeout);
                    this.loadingTimeout = null;
                }
                const indicator = document.getElementById('global-loading-indicator');
                if (indicator) {
                    indicator.hidden = true;
                }
            }
        }
    }

    // ===== CRUD helpers =====

    // `options` is passed on to request(), e.g. { showErrors: false }

    async get(endpoint, options = {}) {
        return this.request(endpoint, { ...options, method: 'GET' });
    }

    async post(endpoint, body, options = {}) {
        return this.request(endpoint, { ...options, method: 'POST', body: JSON.stringify(body) });
    }

    async put(endpoint, body, options = {}) {
        return this.request(endpoint, { ...options, method: 'PUT', body: JSON.stringify(body) });
    }

    async delete(endpoint, body = null, options = {}) {
        const requestOptions = { ...options, method: 'DELETE' };
        if (body) {
            requestOptions.body = JSON.stringify(body);
        }
        return this.request(endpoint, requestOptions);
    }

    // ===== FILES =====

    /**
     * Downloads a file (backup, CSV export) and saves it in the browser. The
     * token goes in the header, not in the URL (no traces in logs or history).
     * The file name comes from Content-Disposition, otherwise `fallbackName`.
     */
    async download(endpoint, fallbackName) {
        const response = await fetch(`${this.baseUrl}/${endpoint.replace(/^\//, '')}`, {
            headers: { ...window.auth?.getAuthHeaders() }
        });
        await this.handleStatusCode(response);

        const name = response.headers.get('Content-Disposition')?.match(/filename="?([^";]+)"?/)?.[1] || fallbackName;
        const url = URL.createObjectURL(await response.blob());
        const link = document.createElement('a');
        link.href = url;
        link.download = name;
        document.body.appendChild(link);
        link.click();
        link.remove();
        URL.revokeObjectURL(url);
    }

    /**
     * Sends form data with files (multipart) and returns the JSON response.
     */
    async upload(endpoint, formData) {
        const response = await fetch(`${this.baseUrl}/${endpoint.replace(/^\//, '')}`, {
            method: 'POST',
            headers: { ...window.auth?.getAuthHeaders() },
            body: formData
        });
        await this.handleStatusCode(response);
        return responseData(await response.json());
    }
}

// Build of the loaded page (index.php writes it into <meta name="app-build">);
// without it the first response sets it
let knownBuild = document.querySelector('meta[name="app-build"]')?.content || null;

/**
 * Whether the server was updated since the page was loaded (header
 * X-App-Build). The first response sets the build.
 */
export function serverUpdated(response) {
    const build = response.headers.get('X-App-Build');
    if (!build) return false;
    if (knownBuild === null) {
        knownBuild = build;
        return false;
    }
    return build !== knownBuild;
}

/**
 * After an update on the server the page offers to reload instead of running
 * old code against the new API. Whoever wants to reload later (e.g. with
 * unsaved input) is not asked again for this build.
 */
async function checkForNewVersion(response) {
    if (!serverUpdated(response)) return;
    // With pending database changes the update assistant takes over anyway
    if (response.status === 503) return;
    knownBuild = response.headers.get('X-App-Build');
    if (await showConfirm(t('ui_app.new_version_reload'))) {
        location.reload();
        // Process and report nothing more until the page reloads
        await new Promise(() => {});
    }
}

/**
 * Data of a response: { data } gives data (docs/api.md).
 * Every successful JSON response of the API has this form; if `data` is
 * missing, something is wrong on the server (e.g. output before the
 * response). The function then throws an error with code "invalid_response"
 * instead of handing the caller something unexpected as data.
 */
export function responseData(body) {
    if (body && typeof body === 'object' && !Array.isArray(body) && Object.hasOwn(body, 'data')) {
        return body.data;
    }
    const err = new Error(t('ui_app.server_error'));
    err.code = 'invalid_response';
    throw err;
}

/**
 * Error of a response: { error: { code, message, ... } }. Without an error
 * object (e.g. an empty response) code and details are null, message empty.
 */
export function errorOf(body) {
    const error = body?.error;
    if (error && typeof error === 'object') {
        return { code: error.code ?? null, message: error.message ?? '', details: error };
    }
    return { code: null, message: '', details: null };
}

export const api = new ApiService();
