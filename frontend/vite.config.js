import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'

// The API is proxied by the dev server, so the browser only talks to
// the frontend origin (no CORS needed). Inside Docker, "php" is the
// API service; outside Docker, override VITE_API_PROXY_TARGET.
export default defineConfig({
  plugins: [vue()],
  server: {
    host: '0.0.0.0',
    port: 5173,
    proxy: {
      '/api': {
        target: process.env.VITE_API_PROXY_TARGET || 'http://127.0.0.1:8000',
        changeOrigin: true,
      },
    },
  },
})
