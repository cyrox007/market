# Browser regression: initial route hydration

Use an isolated Chromium with Playwright available on Node's module path. The fixture
starts a fake public API and the real production SSR process, both on loopback. No
merchant APIs are called. Run from `apps/frontend` with dependencies installed:

```sh
export NODE_ENV=production
export VITE_API_BASE_URL=http://127.0.0.1:19074/api/v1
export API_SSR_BASE_URL="$VITE_API_BASE_URL"
npx --no-install vite build --outDir dist/client --manifest
npx --no-install vite build --ssr src/entry-server.tsx --outDir dist/server
npx --no-install vite build --ssr src/lib/api-ssr.ts --outDir dist/server/lib
HYDRATION_CHROMIUM=/path/to/chromium HYDRATION_ACTIONS=1 \
  HYDRATION_REPORT=/tmp/market-hydration.json node tests/browser/initial-route-hydration.mjs
```

The net hook delays only the initial route's JavaScript asset resolved from the
Vite manifest. The entry and shared chunks load normally. JSON records requested
and effective holds; the hold stays open until the early interaction can be
observed, which may exceed the smallest configured value on a busy runner. The
assertions depend on ordering, not thresholds. On purpose the commerce and carousel
actions owned by the route are measured separately from pre-hydrated shell controls.

Set `HYDRATION_REPORT_ONLY=1` with `HYDRATION_FRONTEND` pointing at an older built
checkout to collect reference data without applying candidate assertions. To
change the matrix use `HYDRATION_DELAYS`; `HYDRATION_FAILURES=0` skips the blocked
chunk cases. Synthetic fixtures cover HTTP 404, 503, and connection failure.
