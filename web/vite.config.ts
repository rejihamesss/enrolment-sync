import react from '@vitejs/plugin-react';
import { defineConfig } from 'vite';

// Dev server proxies /api to the api container so the UI only ever talks
// to same-origin paths (blueprint: the UI talks only to the HTTP API).
export default defineConfig({
  plugins: [react()],
  server: {
    host: true,
    port: 5173,
    proxy: {
      '/api': { target: 'http://api:8080', changeOrigin: true },
    },
  },
});
