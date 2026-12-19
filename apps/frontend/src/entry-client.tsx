import { StrictMode } from 'react';
import { createRoot, hydrateRoot } from 'react-dom/client';
import { BrowserRouter } from 'react-router-dom';
import './index.css';
import App from './App.tsx';
import { preloadInitialStorefrontPage } from './router/config';
import type { SSRContext } from './types/ssr';

declare global {
  interface Window {
    __INITIAL_STATE__?: SSRContext;
  }
}

const rootElement = document.getElementById('root')!;
const initialState = window.__INITIAL_STATE__;

// После деплоя старые вкладки могут ссылаться на удалённые чанки — один авто-reload.
window.addEventListener(
  'error',
  (event) => {
    const target = event.target as HTMLElement | null;
    const isScriptChunk =
      target?.tagName === 'SCRIPT' && (target as HTMLScriptElement).src?.includes('/assets/');
    const message = event.message || '';
    if (
      isScriptChunk ||
      message.includes('Failed to fetch dynamically imported module') ||
      message.includes('Loading chunk')
    ) {
      if (!sessionStorage.getItem('chunk_reload')) {
        sessionStorage.setItem('chunk_reload', '1');
        window.location.reload();
      }
    }
  },
  true,
);

// Считаем только элементы: заглушка <!--ssr-outlet--> в index.html — тоже узел,
// и hasChildNodes() принимал её за серверную разметку. Разбор — market-docs/16.
const hasRenderedContent = rootElement.children.length > 0;

const app = (
  <StrictMode>
    <App ssrContext={initialState} Router={BrowserRouter} />
  </StrictMode>
);

if (hasRenderedContent) {
  const hydrate = () => hydrateRoot(rootElement, app);
  const initialRoute = preloadInitialStorefrontPage(window.location.pathname);
  // Keep the readable SSR tree in place while the same route chunk loads.
  // On failure the ordinary React error boundary and chunk-reload path still apply.
  if (initialRoute) void initialRoute.then(hydrate, hydrate);
  else hydrate();
} else {
  createRoot(rootElement).render(app);
}

sessionStorage.removeItem('chunk_reload');
