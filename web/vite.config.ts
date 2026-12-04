import react from '@vitejs/plugin-react'
import { defineConfig } from 'vite'

// Deployed under https://www.typhooneight.com/lynx_led
// Build writes into ../public without wiping api/ or .htaccess
export default defineConfig({
  plugins: [react()],
  base: '/lynx_led/',
  server: {
    proxy: {
      '/lynx_led/api': {
        target: 'http://127.0.0.1:8080',
        changeOrigin: true,
      },
    },
  },
  build: {
    outDir: '../public',
    emptyOutDir: false,
    assetsDir: 'assets',
  },
})
