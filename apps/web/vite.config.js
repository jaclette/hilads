import { defineConfig } from 'vite'
import react from '@vitejs/plugin-react'

export default defineConfig({
  plugins: [react()],
  build: {
    // Source maps in prod so TDZ / hook-order errors can be traced
    // back to the original line in DevTools instead of column 46662
    // of a minified bundle. Adds ~25% to the dist size - acceptable
    // for the debuggability win.
    sourcemap: true,
  },
  server: {
    proxy: {
      // api/*.mjs imported by the app itself (the Today landing's city snapshot, api/_cities.mjs) is a module,
      // served by Vite; every other /api path goes to the local functions.
      '/api': { target: 'http://localhost:8000', bypass: (req) => (/^\/api\/[\w-]+\.mjs(\?|$)/.test(req.url) ? req.url : undefined) },
    },
  },
})
