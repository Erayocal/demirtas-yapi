import { defineConfig } from 'vite';
import tailwindcss from '@tailwindcss/vite';

// Yalnızca derleme aracı: CSS (Tailwind) ve JS public/assets altına sabit adlarla yazılır.
// Derlenmiş dosyalar depoya eklenir; sunucuda Node.js gerekmez.
export default defineConfig({
    plugins: [tailwindcss()],
    publicDir: false,
    build: {
        outDir: 'public/assets',
        emptyOutDir: true,
        cssCodeSplit: true,
        rollupOptions: {
            input: { app: 'resources/js/app.js', landing: 'resources/js/landing.js', style: 'resources/css/app.css' },
            output: { entryFileNames: '[name].js', assetFileNames: (a) => (a.names?.[0]?.endsWith('.css') ? 'app.css' : '[name][extname]') },
        },
    },
});
