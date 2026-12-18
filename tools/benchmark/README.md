# Split catalog HTTP benchmark

A read-only benchmark for the separated catalog endpoints:

- `GET /api/v1/products?include_filters=false` — product cards without facets;
- `GET /api/v1/products/filters` — facets only;
- legacy `GET /api/v1/products` — compatibility baseline.

The script verifies that split card IDs/order and split facets match the legacy response. It reports TTFB, total response time, response bytes, Server-Timing stages (including cache miss/hit-or-skip), parallel pair wall time, region switching, sort switching, and a bounded concurrent GET workload. The split response is checked against the legacy response for each sort and region.

## Isolated CI run

The MySQL/Redis workflow creates a disposable 80-SKU fixture and runs:

```bash
python3 tools/benchmark/catalog-split-http.py \
  --base-url http://127.0.0.1:8000 \
  --fixture /tmp/catalog-benchmark/fixture.json \
  --clear-cache --cycles 10 --vus 10 --iterations 5 \
  --output-dir /tmp/catalog-split-benchmark
```

`--clear-cache` is deliberately restricted to loopback hosts and runs `php artisan cache:clear` only against the isolated CI Redis service. Never point it at a deployed environment. The CI HTTP server uses a single PHP CLI worker; the 10-VU phase is a concurrency/error smoke test, not a production-capacity benchmark. Use the staging PHP-FPM/web-server stack for capacity conclusions.

## Staging copy

Use only a staging deployment backed by a restorable copy of production data. The staging fixture JSON must contain:

```json
{
  "category": "existing-category-slug",
  "regions": [101, 202],
  "expected_skus": 80
}
```

Run read-only steady-state measurements without `--clear-cache`:

```bash
python3 tools/benchmark/catalog-split-http.py \
  --base-url https://staging-api.example.invalid \
  --fixture ./staging-fixture.json \
  --cycles 20 --vus 10 --iterations 10 \
  --output-dir ./catalog-split-benchmark
```

The staging fixture's `expected_skus` and category/region IDs must be checked against the copy before running. For cold-cache measurements, an operator must clear only the staging cache in a controlled way before a separate run; this script never clears remote caches. Do not run load tests, cache clears, or synthetic writes against production.

CI measurements use loopback HTTP, synthetic data, and GitHub-hosted resources. They validate endpoint behavior and comparative request shape; they are not a substitute for acceptance on the real staging infrastructure.
