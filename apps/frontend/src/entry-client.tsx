import { StrictMode } from 'react';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import './index.css';
import App from './App.tsx';
import OfflineBoundary from './components/pwa/OfflineBoundary';
import { initStorefrontPwa } from './lib/pwa-client';
import { isChunkLoadError, reloadAfterChunkError } from './lib/chunk-reload';
import type { SSRContext } from './types/ssr';

declare global {
  interface Window {
    __INITIAL_STATE__?: SSRContext;
  }
}

initStorefrontPwa();
const rootElement = document.getElementById('root')!;
const initialState = window.__INITIAL_STATE__;

// После деплоя старые вкладки могут ссылаться на удалённые чанки — один авто-reload.
window.addEventListener(
  'error',
  (event) => {
    const target = event.target as HTMLElement | null;
    const isScriptChunk =
      target?.tagName === 'SCRIPT' && (target as HTMLScriptElement).src?.includes('/assets/');
    if (isScriptChunk || isChunkLoadError(event.message)) reloadAfterChunkError();
  },
  true,
);

// Считаем только элементы: заглушка <!--ssr-outlet--> в index.html — тоже узел,
// и hasChildNodes() принимал её за серверную разметку. Разбор — market-docs/16.
const hasRenderedContent = rootElement.children.length > 0;

const app = (
  <StrictMode>
    <OfflineBoundary enabled={import.meta.env.PROD && __MARKET_PWA_ENABLED__}>
      <App ssrContext={initialState} Router={BrowserRouter} />
    </OfflineBoundary>
  </StrictMode>
);

if (hasRenderedContent) {
  // The route owns its SSR Suspense boundary; its chunk must not delay shell hydration.
  performance.mark('storefront-hydration-start');
  hydrateRoot(rootElement, app);
} else {
  createRoot(rootElement).render(app);
}
