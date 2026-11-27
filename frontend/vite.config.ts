import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import tailwindcss from '@tailwindcss/vite'
import path from 'node:path'

// https://vite.dev/config/
export default defineConfig({
  base: '/',
  plugins: [vue(), tailwindcss()],
  resolve: {
    alias: {
      '@': path.resolve(__dirname, 'src'),
    },
  },
  build: {
    // Never ship source maps to production: they expose the full source tree
    // (component names, store logic, API paths) to anyone opening DevTools.
    sourcemap: false,
    // Strip any console.* / debugger left in the code (ours or a library's)
    // from the production bundle, and drop comments, so the browser console
    // and DevTools show nothing about internals. Dev (`npm run dev`) is not
    // affected: this is the build minifier (Oxc, Vite 8's default).
    rolldownOptions: {
      output: {
        minify: {
          compress: { dropConsole: true, dropDebugger: true },
          mangle: true,
          codegen: true,
        },
        // Only third-party licence banners survive; no code comments.
        comments: { legal: true, annotation: false, jsdoc: false },
      },
    },
  },
  server: {
    // Forward API calls to the local Laravel backend (`php artisan serve`,
    // default port 8000) during development. In production the built SPA
    // and the API are deployed under the same domain (see .cpanel.yml), so
    // `/api/*` is same-origin there and no proxy is involved.
    proxy: {
      '/api': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
      // Uploaded UMKM photos (`php artisan storage:link` in backend/).
      '/storage': {
        target: 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
})
