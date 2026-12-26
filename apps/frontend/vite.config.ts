/// <reference types="vitest/config" />
import { defineConfig } from 'vite';
import react from '@vitejs/plugin-react-swc';
import { resolve } from 'node:path';
import AutoImport from 'unplugin-auto-import/vite';
import { marketPwaPlugin } from './build/market-pwa';

const base = process.env.BASE_PATH || '/';
const isPreview = process.env.IS_PREVIEW ? true : false;
const pwaRootBuild = base === '/' && !isPreview;
const pwaEnabled = pwaRootBuild && process.env.MARKET_PWA_ENABLED === '1';
const apiProxyTarget = process.env.API_PROXY || 'http://localhost:8000';

/** В проде убираем ранний link на /src/index.css — в сборке CSS инжектится из бандла */
function earlyCssPlugin() {
  return {
    name: 'early-css-build',
    transformIndexHtml(html: string, ctx: { server?: unknown }) {
      if (ctx.server) return html; // dev: оставляем link на /src/index.css
      return html.replace(/<link\s+rel="stylesheet"\s+href="\/src\/index\.css"\s*\/?>\s*/i, '');
    },
  };
}

// https://vite.dev/config/
export default defineConfig({
  define: {
    __BASE_PATH__: JSON.stringify(base),
    __IS_PREVIEW__: JSON.stringify(isPreview),
    __MARKET_PWA_ENABLED__: JSON.stringify(pwaEnabled),
  },
  plugins: [
    earlyCssPlugin(),
    marketPwaPlugin(pwaEnabled, pwaRootBuild),
    react(),
    AutoImport({
      imports: [
        {
          react: [
            'React',
            'useState',
            'useEffect',
            'useContext',
            'useReducer',
            'useCallback',
            'useMemo',
            'useRef',
            'useImperativeHandle',
            'useLayoutEffect',
            'useDebugValue',
            'useDeferredValue',
            'useId',
            'useInsertionEffect',
            'useSyncExternalStore',
            'useTransition',
            'startTransition',
            'lazy',
            'memo',
            'forwardRef',
            'createContext',
            'createElement',
            'cloneElement',
            'isValidElement',
          ],
        },
        {
          'react-router-dom': [
            'useNavigate',
            'useLocation',
            'useParams',
            'useSearchParams',
            'Link',
            'NavLink',
            'Navigate',
            'Outlet',
          ],
        },
      ],
      dts: true,
    }),
  ],
  base,
  build: {
    sourcemap: true,
    outDir: resolve(__dirname, '../../services/backend/public'),
    emptyOutDir: false,
    rollupOptions: {
      input: {
        main: resolve(__dirname, 'index.html'),
      },
    },
  },
  ssr: {
    resolve: {
      conditions: ['node', 'import'],
    },
    noExternal: ['swr', 'dequal'],
  },
  optimizeDeps: {
    include: ['react-router-dom', 'react-router'],
    esbuildOptions: {
      target: 'node18',
    },
  },
  resolve: {
    dedupe: ['react', 'react-dom'],
    alias: {
      '@': resolve(__dirname, './src'),
    },
  },
  server: {
    port: 3000,
    host: '0.0.0.0',
    proxy: {
      '/api': apiProxyTarget,
      '/api-docs': apiProxyTarget,
      '/office': apiProxyTarget,
      '/storage': apiProxyTarget,
    }
  },
  test: {
    environment: 'jsdom',
    globals: true,
    setupFiles: './src/test/setup.ts',
    include: ['src/**/*.test.ts', 'src/**/*.test.tsx', 'server/**/*.test.ts'],
  },
});
