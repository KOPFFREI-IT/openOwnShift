// @ts-check
const { defineConfig, devices } = require('@playwright/test');

/**
 * E2E tests against a PHP test server (port 3334, changeable with E2E_PORT so
 * several runs can work side by side). Every run starts the server with a
 * freshly built database (99-tests/E2E/testdaten.php). The spec files run in
 * parallel, the tests inside a file in order, because they check flows that
 * build on each other.
 *
 * With E2E_BASE_URL the tests run against an existing installation (e.g.
 * Apache with PHP-FPM) whose database was freshly built from testdaten.php;
 * then no server of its own is started.
 */
// The app calculates in Europe/Berlin; so do tests and browser, otherwise "today"
// on a CI machine in UTC is still the previous day shortly after midnight
process.env.TZ = 'Europe/Berlin';

const PORT = process.env.E2E_PORT || '3334';
const BASE_URL = process.env.E2E_BASE_URL || `http://localhost:${PORT}`;

module.exports = defineConfig({
  testDir: './99-tests/E2E',
  testMatch: '**/*.spec.js',
  fullyParallel: false,
  forbidOnly: !!process.env.CI,
  retries: 0,
  workers: process.env.CI ? 2 : 4,
  reporter: process.env.CI ? [['github'], ['html', { outputFolder: '99-tests/E2E/report', open: 'never' }]] : [['list']],
  use: {
    baseURL: BASE_URL,
    timezoneId: 'Europe/Berlin',
    screenshot: 'only-on-failure',
    trace: 'retain-on-failure',
    actionTimeout: 10000,
  },
  projects: [
    { name: 'chromium', use: { ...devices['Desktop Chrome'] } },
  ],
  webServer: process.env.E2E_BASE_URL ? undefined : {
    command: `PORT=${PORT} bash 99-tests/E2E/server.sh`,
    url: `http://localhost:${PORT}/login.html`,
    reuseExistingServer: false,
    timeout: 30000,
  },
});
