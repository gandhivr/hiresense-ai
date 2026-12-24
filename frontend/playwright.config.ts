import { defineConfig, devices } from '@playwright/test'

/**
 * Browser journeys (e2e/). They drive the real app, so everything must be running first:
 * MariaDB, Laravel (`php artisan serve`), a queue worker, the AI service and Vite. See README.
 *
 * Locally, use an installed browser instead of downloading one: `E2E_CHANNEL=msedge npm run e2e`.
 * CI installs Playwright's Chromium (`npx playwright install --with-deps chromium`).
 */
export default defineConfig({
  testDir: './e2e',
  // One run tells one story (recruiter → candidate → recruiter → admin), so the steps run in order.
  fullyParallel: false,
  workers: 1,
  timeout: 180_000,
  expect: { timeout: 20_000 },
  retries: process.env.CI ? 1 : 0,
  forbidOnly: !!process.env.CI,
  reporter: process.env.CI ? [['list'], ['html', { open: 'never' }]] : 'list',
  use: {
    baseURL: process.env.E2E_BASE_URL ?? 'http://localhost:5173',
    // CI's run against the Docker stack behind Caddy (https://localhost) meets Caddy's own local
    // certificate, which no browser trusts. A real domain gets a public certificate instead.
    ignoreHTTPSErrors: process.env.E2E_IGNORE_HTTPS_ERRORS === '1',
    trace: 'retain-on-failure',
    screenshot: 'only-on-failure',
  },
  projects: [
    {
      name: 'chromium',
      use: { ...devices['Desktop Chrome'], channel: process.env.E2E_CHANNEL || undefined },
    },
  ],
})
