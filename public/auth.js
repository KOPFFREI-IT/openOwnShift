/**
 * Sign-in state and session handling in the frontend
 */

class AuthManager {
    constructor() {
        this.apiUrl = 'api.php';
        this.token = localStorage.getItem('auth_token') || sessionStorage.getItem('auth_token');
        this.user = null;

        // Remove a session_token cookie of older versions (the backend reads no cookies)
        if (document.cookie.includes('session_token=')) {
            document.cookie = 'session_token=; path=/; max-age=0; SameSite=Strict';
        }
    }

    isAuthenticated() {
        return !!this.token;
    }

    getUser() {
        return this.user;
    }

    setToken(token, remember = false) {
        this.token = token;
        if (remember) {
            localStorage.setItem('auth_token', token);
        } else {
            sessionStorage.setItem('auth_token', token);
        }
    }

    clearAuth() {
        this.token = null;
        this.user = null;
        localStorage.removeItem('auth_token');
        sessionStorage.removeItem('auth_token');
    }

    async checkSession() {
        if (!this.token) {
            return false;
        }

        try {
            const response = await fetch(`${this.apiUrl}/auth/me`, {
                headers: {
                    'Authorization': `Bearer ${this.token}`
                }
            });

            if (response.ok) {
                // Response { data: { user } } (docs/api.md)
                const { data } = await response.json();
                this.user = data.user;
                return true;
            } else {
                this.clearAuth();
                return false;
            }
        } catch (error) {
            console.error('Session check failed:', error);
            return false;
        }
    }

    async logout() {
        if (this.token) {
            try {
                await fetch(`${this.apiUrl}/auth/logout`, {
                    method: 'POST',
                    headers: {
                        'Authorization': `Bearer ${this.token}`
                    }
                });
            } catch (error) {
                console.error('Logout error:', error);
            }
        }

        this.clearAuth();
        window.location.href = 'login.html';
    }

    getAuthHeaders() {
        if (!this.token) return {};
        return {
            'Authorization': `Bearer ${this.token}`
        };
    }

    /**
     * Whether database migrations are pending
     */
    async checkForPendingMigrations() {
        try {
            const response = await fetch('api.php/system/migrations');
            
            if (!response.ok) {
                console.error('Migration check failed with status:', response.status);
                return false;
            }
            
            const { data } = await response.json();
            return data?.has_pending === true;
        } catch (error) {
            console.error('Migration check failed:', error);
            return false;
        }
    }

    /**
     * Redirects by role: employees to the portal, everyone else to planning
     * (the tabs there depend on the role). With pending migrations it goes to
     * the update assistant.
     */
    async redirectBasedOnRole() {
        if (!this.user) {
            window.location.href = 'login.html';
            return;
        }

        const hasPendingMigrations = await this.checkForPendingMigrations();
        if (hasPendingMigrations) {
            window.location.href = 'update.html';
            return;
        }

        window.location.href = this.user.role === 'employee' ? 'employee.html' : 'index.php';
    }
}

const auth = new AuthManager();

// Attach to window (needed when auth.js is loaded as a module)
window.auth = auth;
