import { defineConfig } from 'vite';
import { resolve } from 'path';

export default defineConfig({
  root: 'src',
  publicDir: false,
  build: {
    outDir: '../reports',
    emptyOutDir: false,
    manifest: 'manifest.json',
    rollupOptions: {
      input: {
        app: resolve(__dirname, 'src/app.ts'),
      },
      output: {
        entryFileNames: 'js/[name].js',
        // 产物是提交进仓库的（生产不跑构建），必须标明别手改
        banner: '/*! 自动生成，请勿手改：源码在 src/，改完运行 npm run build */',
        chunkFileNames: 'js/[name]-[hash].js',
        assetFileNames: (assetInfo) => {
          if (assetInfo.name?.endsWith('.css')) {
            return 'css/[name][extname]';
          }
          return 'assets/[name]-[hash][extname]';
        },
      },
    },
    minify: 'esbuild',
    sourcemap: true,
    target: 'es2020',
    cssCodeSplit: true,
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