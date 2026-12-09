import { defineConfig } from 'vite';
import { resolve } from 'path';

export default defineConfig({
  root: 'src',
  publicDir: false,
  build: {
    outDir: '../reports',
    emptyOutDir: false,
    manifest: false,  // 不生成 manifest，不生成 CSS bundle
    rollupOptions: {
      input: {
        app: resolve(__dirname, 'src/app.ts'),
      },
      output: {
        entryFileNames: 'js/[name].js',
        chunkFileNames: 'js/[name]-[hash].js',
        assetFileNames: 'assets/[name]-[hash][extname]',
      },
    },
    minify: 'esbuild',
    sourcemap: true,
    target: 'es2020',
    cssCodeSplit: false,  // 不拆分 CSS，不生成 CSS 文件
  },
  resolve: {
    alias: {
      '@': resolve(__dirname, 'src'),
    },
  },
  server: {
    port: 3000,
    proxy: {
      '/apps/reports': 'http://localhost:8080',
      '/index.php/apps/reports': 'http://localhost:8080',
    },
  },
});
