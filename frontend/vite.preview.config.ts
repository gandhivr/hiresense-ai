// `npm run preview:prod` serves the built app the way nginx serves it in Docker. It uses the same
// security headers, read from infrastructure/frontend/security-headers.conf, and passes /api and
// /sanctum to Laravel. Run the Playwright journeys against it to check the Content-Security-Policy:
// they fail on any policy violation. It uses port 5173, so stop `npm run dev` first.
import { readFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { defineConfig, mergeConfig } from 'vite'
import base from './vite.config.ts'

const snippet = readFileSync(fileURLToPath(new URL('../infrastructure/frontend/security-headers.conf', import.meta.url)), 'utf8')
const headers = Object.fromEntries(
  [...snippet.matchAll(/^add_header\s+(\S+)\s+"([^"]*)"\s+always;/gm)].map((m) => [m[1], m[2]]),
)
if (!headers['Content-Security-Policy']) throw new Error('No Content-Security-Policy found in security-headers.conf')

export default mergeConfig(
  base,
  defineConfig({
    preview: { host: 'localhost', port: 5173, strictPort: true, headers, proxy: base.server?.proxy },
  }),
)
