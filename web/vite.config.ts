import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react';

// The PHP API runs separately; in dev we proxy /api to it so the browser
// talks to one origin. Override with API_URL (e.g. http://api:8080 in Docker).
const apiTarget = process.env.API_URL ?? 'http://127.0.0.1:8080';

export default defineConfig({
  plugins: [react()],
  server: {
    proxy: {
      '/api': { target: apiTarget, changeOrigin: true },
    },
  },
});
