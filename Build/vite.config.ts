import { defineConfig } from 'vite';
import vue from '@vitejs/plugin-vue';
import { resolve } from 'node:path';

export default defineConfig({
  plugins: [vue()],
  define: {
    'process.env.NODE_ENV': JSON.stringify('production'),
  },
  build: {
    outDir: resolve(import.meta.dirname, '../Resources/Public/JavaScript'),
    emptyOutDir: true,
    sourcemap: false,
    rollupOptions: {
      input: {
        'backend-builder': resolve(import.meta.dirname, 'src/backend-builder.ts'),
        'frontend-form': resolve(import.meta.dirname, 'src/frontend-form.ts'),
      },
      external: [
        /^@typo3\/.*/,
      ],
      output: {
        format: 'es',
        entryFileNames: '[name].js',
        chunkFileNames: 'chunks/[name]-[hash].js',
      },
    },
  },
});
