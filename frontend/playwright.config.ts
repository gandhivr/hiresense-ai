import { writeFileSync } from 'node:fs'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import { defineConfig, devices } from '@playwright/test'

/**
 * A small raw video for the fake camera. Chromium's own moving test picture would do, but Edge on
 * Windows ends it after a second or two, and the page then rightly says that the camera is off.
 */
function greyCamera(): string {
  const [width, height] = [320, 240]
  const file = join(tmpdir(), 'hiresense-e2e-camera.y4m')
  const picture = Buffer.concat([Buffer.from('FRAME\n'), Buffer.alloc(width * height, 120), Buffer.alloc((width * height) / 2, 128)])
  writeFileSync(file, Buffer.concat([Buffer.from(`YUV4MPEG2 W${width} H${height} F10:1 Ip A1:1 C420jpeg\n`), picture, picture]))
  return file
}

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
      use: {
        ...devices['Desktop Chrome'],
        channel: process.env.E2E_CHANNEL || undefined,
        // A made-up camera showing a grey picture, allowed without asking. Never a real one.
        launchOptions: {
          args: [
            '--use-fake-device-for-media-stream',
            '--use-fake-ui-for-media-stream',
            `--use-file-for-fake-video-capture=${greyCamera()}`,
          ],
        },
      },
    },
  ],
})
