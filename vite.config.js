import { defineConfig } from 'vite';
import { resolve } from 'path';

/**
 * FontMarket Vite pipeline (ADR-0003).
 * Builds resources/{css,js} -> public/build with manifest
 * (read by Common\functions.php::asset()).
 */
export default defineConfig({
  root: resolve(__dirname, 'resources'),
  build: {
    outDir: resolve(__dirname, 'public/build'),
    emptyOutDir: true,
    manifest: true,
    rollupOptions: {
      input: {
        app: resolve(__dirname, 'resources/js/app.js'),
        specimen: resolve(__dirname, 'resources/js/specimen.js'),
        styles: resolve(__dirname, 'resources/css/app.css'),
      },
    },
  },
  server: {
    strictPort: true,
    port: 5173,
  },
});
