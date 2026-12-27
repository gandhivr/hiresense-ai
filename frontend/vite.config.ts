/// <reference types="vitest/config" />
import tailwindcss from '@tailwindcss/vite'
import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// The browser only ever talks to the Vite origin; /api and /sanctum are proxied to Laravel.
// This keeps Sanctum's session cookies same-origin in development. HIRESENSE_API_URL points the
// proxy at another Laravel, e.g. a second one on a separate demo database.
const LARAVEL = process.env.HIRESENSE_API_URL || 'http://127.0.0.1:8000'

export default defineConfig({
  plugins: [react(), tailwindcss()],
  build: {
    // Vite warns above 500 kB. The one file over it is three.js for the 3D scene (about 550 kB,
    // 140 kB compressed), and it downloads on its own after the landing and sign-in pages show.
    // Pages are split per area in App.tsx; the main file is about 400 kB.
    chunkSizeWarningLimit: 600,
  },
  // Used only in the camera check's worker. Left as it is, or the dev server would find it late and
  // reload the page in the middle of a test.
  optimizeDeps: { exclude: ['onnxruntime-web'] },
  worker: { format: 'es' },
  server: {
    port: 5173,
    proxy: {
      '/api': { target: LARAVEL, changeOrigin: false },
      '/sanctum': { target: LARAVEL, changeOrigin: false },
    },
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: ['./src/test/setup.ts'],
    // Unit and component tests only; the browser journeys in e2e/ run with Playwright.
    include: ['src/**/*.test.{ts,tsx}'],
  },
})
