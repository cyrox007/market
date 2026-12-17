#!/usr/bin/env python3
"""Read-only HTTP benchmark for the split catalog API.

The optional --clear-cache switch is intentionally restricted to loopback hosts.
It flushes the isolated CI Redis cache without removing generated PHP facades.
"""
from __future__ import annotations

import argparse
import json
import math
import re
import statistics
import subprocess
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from pathlib import Path
from urllib.error import HTTPError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, urlopen


def require(condition: bool, message: str) -> None:
    if not condition:
        raise RuntimeError(message)


def parse_server_timing(value: str) -> dict[str, float]:
    stages: dict[str, float] = {}
    for item in value.split(","):
        parts = [part.strip() for part in item.split(";")]
        if not parts or not re.fullmatch(r"[a-z_]+", parts[0]):
            continue
        for part in parts[1:]:
            if part.startswith("dur="):
                try:
                    stages[parts[0]] = float(part[4:])
                except ValueError:
                    pass
    return stages


def fetch(base_url: str, path: str, params: dict[str, object]) -> dict:
    query = urlencode(params, doseq=True)
    url = f"{base_url.rstrip('/')}/api/v1/{path}?{query}"
    request = Request(url, headers={"Accept": "application/json"})
    started = time.perf_counter()
    try:
        response = urlopen(request, timeout=30)
    except HTTPError as error:
        response = error
    ttfb_ms = (time.perf_counter() - started) * 1000
    with response:
        raw = response.read()
        status = getattr(response, "status", None) or getattr(response, "code", 0)
        headers = response.headers
    total_ms = (time.perf_counter() - started) * 1000
    try:
        payload = json.loads(raw.decode("utf-8"))
    except (UnicodeDecodeError, json.JSONDecodeError):
        payload = {"_body_preview": raw[:500].decode("utf-8", errors="replace")}
    return {
        "url": url,
        "status": int(status),
        "ttfb_ms": round(ttfb_ms, 3),
        "total_ms": round(total_ms, 3),
        "response_bytes": len(raw),
        "server_timing_ms": parse_server_timing(headers.get("Server-Timing", "")),
        "payload": payload,
    }


def assert_ok(response: dict, label: str) -> None:
    require(response["status"] == 200,
            f"{label}: HTTP {response['status']} from {response['url']}: {response['payload']}")


def validate_cards(response: dict, expected_total: int, per_page: int = 20) -> list[str]:
    assert_ok(response, "cards")
    payload = response["payload"]
    data = payload.get("data")
    meta = payload.get("meta") or {}
    require(isinstance(data, list) and len(data) == per_page, "cards: unexpected page size")
    require(int(meta.get("total", -1)) == expected_total, "cards: unexpected total")
    require("filters" in meta and meta["filters"] is None, "cards-only endpoint unexpectedly returned facets")
    require("catalog_filters_hit_or_skipped" in response["server_timing_ms"],
            "cards-only response is missing the filter-skip timing stage")
    require("catalog_response" in response["server_timing_ms"],
            "cards-only response is missing the response timing stage")
    ids = [str(item.get("id")) for item in data]
    require(len(set(ids)) == len(ids), "cards: duplicate IDs in page")
    return ids


def validate_filters(response: dict) -> dict:
    assert_ok(response, "filters")
    facets = response["payload"].get("filters")
    require(isinstance(facets, dict), "filters: response does not contain a filters object")
    require(all(key in facets for key in ("price", "colors", "sizes", "attributes")),
            "filters: required facet keys are missing")
    require(any(key in response["server_timing_ms"] for key in
                ("catalog_filters_miss", "catalog_filters_hit_or_skipped")),
            "filters response is missing the facet timing stage")
    require("catalog_response" in response["server_timing_ms"],
            "filters response is missing the response timing stage")
    return facets


def validate_legacy(response: dict, expected_total: int, per_page: int = 20) -> tuple[list[str], dict]:
    assert_ok(response, "legacy products")
    payload = response["payload"]
    data = payload.get("data")
    meta = payload.get("meta") or {}
    require(isinstance(data, list) and len(data) == per_page, "legacy: unexpected page size")
    require(int(meta.get("total", -1)) == expected_total, "legacy: unexpected total")
    facets = meta.get("filters")
    require(isinstance(facets, dict), "legacy: meta.filters is missing")
    return [str(item.get("id")) for item in data], facets


def validate_equivalence(legacy: dict, cards: dict, filters: dict, expected_total: int) -> None:
    legacy_ids, legacy_facets = validate_legacy(legacy, expected_total)
    card_ids = validate_cards(cards, expected_total)
    filter_facets = validate_filters(filters)
    require(card_ids == legacy_ids, "split cards differ from legacy product IDs/order")
    require(filter_facets == legacy_facets, "split facets differ from legacy meta.filters")


def metric(route: str, phase: str, region: int, response: dict) -> dict:
    return {
        "route": route,
        "phase": phase,
        "region": region,
        "ttfb_ms": response["ttfb_ms"],
        "total_ms": response["total_ms"],
        "response_bytes": response["response_bytes"],
        "server_timing_ms": response["server_timing_ms"],
    }


def percentile(values: list[float], fraction: float) -> float:
    ordered = sorted(values)
    index = max(0, math.ceil(fraction * len(ordered)) - 1)
    return round(ordered[index], 3)


def stats(values: list[float]) -> dict[str, float | int]:
    return {
        "n": len(values),
        "p50": round(statistics.median(values), 3),
        "p95": percentile(values, 0.95),
    }


def summarize(samples: list[dict]) -> list[dict]:
    groups: dict[tuple[str, str, int], list[dict]] = {}
    for sample in samples:
        groups.setdefault((sample["route"], sample["phase"], sample["region"]), []).append(sample)
    result = []
    for (route, phase, region), group in sorted(groups.items()):
        row: dict[str, object] = {
            "route": route,
            "phase": phase,
            "region": region,
            "ttfb_ms": stats([item["ttfb_ms"] for item in group]),
            "total_ms": stats([item["total_ms"] for item in group]),
            "response_bytes": stats([item["response_bytes"] for item in group]),
        }
        stages = sorted({key for item in group for key in item["server_timing_ms"]})
        if stages:
            row["server_timing_ms"] = {
                stage: stats([item["server_timing_ms"][stage] for item in group
                              if stage in item["server_timing_ms"]])
                for stage in stages
            }
        result.append(row)
    return result


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--base-url", default="http://127.0.0.1:8000")
    parser.add_argument("--fixture", required=True, help="fixture.json with category, regions, expected_skus")
    parser.add_argument("--cycles", type=int, default=10)
    parser.add_argument("--vus", type=int, default=10)
    parser.add_argument("--iterations", type=int, default=10)
    parser.add_argument("--clear-cache", action="store_true",
                        help="clear only a local disposable Laravel cache before cold samples")
    parser.add_argument("--output-dir", default="/tmp/catalog-split-benchmark")
    args = parser.parse_args()

    require(args.cycles > 0 and args.vus > 0 and args.iterations > 0, "cycles/VUs/iterations must be positive")
    host = (urlsplit(args.base_url).hostname or "").lower()
    if args.clear_cache:
        require(host in {"127.0.0.1", "localhost", "::1"},
                "--clear-cache is restricted to loopback; never clear a remote or production cache")

    fixture = json.loads(Path(args.fixture).read_text(encoding="utf-8"))
    regions = [int(value) for value in fixture["regions"]]
    require(len(regions) >= 2, "benchmark fixture must contain at least two regions")
    category = str(fixture["category"])
    expected_total = int(fixture["expected_skus"])
    output_dir = Path(args.output_dir)
    output_dir.mkdir(parents=True, exist_ok=True)

    def params_for(region: int, sort_by: str = "price", sort_order: str = "asc") -> tuple[dict, dict, dict]:
        base = {"category_slug": category, "shipping_location_id": region}
        cards = {**base, "sort_by": sort_by, "sort_order": sort_order, "per_page": 20, "page": 1,
                 "include_filters": "false"}
        legacy = {key: value for key, value in cards.items() if key != "include_filters"}
        return base, cards, legacy

    def request_one(region: int, route: str, sort_by: str = "price", sort_order: str = "asc") -> dict:
        base, cards, legacy = params_for(region, sort_by, sort_order)
        if route == "cards":
            return fetch(args.base_url, "products", cards)
        if route == "filters":
            return fetch(args.base_url, "products/filters", base)
        if route == "legacy":
            return fetch(args.base_url, "products", legacy)
        raise ValueError(route)

    def split_pair(region: int) -> tuple[dict, dict, float]:
        started = time.perf_counter()
        with ThreadPoolExecutor(max_workers=2) as pool:
            cards_future = pool.submit(request_one, region, "cards")
            filters_future = pool.submit(request_one, region, "filters")
            cards = cards_future.result()
            filters = filters_future.result()
        wall_ms = round((time.perf_counter() - started) * 1000, 3)
        validate_cards(cards, expected_total)
        validate_filters(filters)
        return cards, filters, wall_ms

    def clear_local_cache() -> None:
        # Laravel's cache:clear also deletes generated PHP facades. On PHP-FPM
        # several workers can then race while recreating them.
        command = (
            'throw_unless(app()->environment("testing") && '
            'config("cache.default") === "redis" && '
            'config("database.redis.cache.host") === "127.0.0.1", '
            'new RuntimeException("Expected isolated CI Redis")); '
            'throw_unless(cache()->flush(), new RuntimeException("Redis flush failed"));'
        )
        subprocess.run(["php", "artisan", "tinker", "--execute=" + command], check=True,
                       stdout=subprocess.DEVNULL, stderr=subprocess.PIPE, text=True)

    samples: list[dict] = []
    pair_samples: list[dict] = []

    for region in regions:
        if args.clear_cache:
            for cycle in range(args.cycles):
                clear_local_cache()
                legacy_cold = request_one(region, "legacy")
                validate_legacy(legacy_cold, expected_total)
                samples.append(metric("legacy", "cold", region, legacy_cold))

                clear_local_cache()
                cards_cold, filters_cold, cold_wall = split_pair(region)
                validate_equivalence(legacy_cold, cards_cold, filters_cold, expected_total)
                samples.extend([
                    metric("cards", "cold", region, cards_cold),
                    metric("filters", "cold", region, filters_cold),
                ])
                pair_samples.append({
                    "route": "split_pair", "phase": "cold", "region": region,
                    "wall_ms": cold_wall,
                    "response_bytes": cards_cold["response_bytes"] + filters_cold["response_bytes"],
                })

                legacy_warm = request_one(region, "legacy")
                validate_legacy(legacy_warm, expected_total)
                samples.append(metric("legacy", "warm", region, legacy_warm))

                cards_warm, filters_warm, warm_wall = split_pair(region)
                validate_equivalence(legacy_warm, cards_warm, filters_warm, expected_total)
                samples.extend([
                    metric("cards", "warm", region, cards_warm),
                    metric("filters", "warm", region, filters_warm),
                ])
                pair_samples.append({
                    "route": "split_pair", "phase": "warm", "region": region,
                    "wall_ms": warm_wall,
                    "response_bytes": cards_warm["response_bytes"] + filters_warm["response_bytes"],
                })
        else:
            # Remote/staging mode is read-only and reports steady-state measurements only.
            warmup = request_one(region, "legacy")
            validate_legacy(warmup, expected_total)
            cards, filters, _wall = split_pair(region)
            validate_equivalence(warmup, cards, filters, expected_total)
            for cycle in range(args.cycles):
                legacy_warm = request_one(region, "legacy")
                validate_legacy(legacy_warm, expected_total)
                samples.append(metric("legacy", "warm", region, legacy_warm))
                cards_warm, filters_warm, warm_wall = split_pair(region)
                validate_equivalence(legacy_warm, cards_warm, filters_warm, expected_total)
                samples.extend([
                    metric("cards", "warm", region, cards_warm),
                    metric("filters", "warm", region, filters_warm),
                ])
                pair_samples.append({
                    "route": "split_pair", "phase": "warm", "region": region,
                    "wall_ms": warm_wall,
                    "response_bytes": cards_warm["response_bytes"] + filters_warm["response_bytes"],
                })

    # Warm one region, then switch to another without clearing the shared card cache.
    first_region, second_region = regions[:2]
    cards_first, filters_first, _ = split_pair(first_region)
    cards_second, filters_second, cross_wall = split_pair(second_region)
    legacy_second = request_one(second_region, "legacy")
    validate_cards(cards_first, expected_total)
    validate_filters(filters_first)
    validate_equivalence(legacy_second, cards_second, filters_second, expected_total)
    samples.extend([
        metric("cards", "cross_region", second_region, cards_second),
        metric("filters", "cross_region", second_region, filters_second),
        metric("legacy", "cross_region", second_region, legacy_second),
    ])
    pair_samples.append({
        "route": "split_pair", "phase": "cross_region", "region": second_region,
        "wall_ms": cross_wall,
        "response_bytes": cards_second["response_bytes"] + filters_second["response_bytes"],
    })

    # Change sort order without changing the filter context; split output must match legacy.
    for region in regions:
        legacy_sorted = request_one(region, "legacy", "name", "asc")
        cards_sorted = request_one(region, "cards", "name", "asc")
        filters_sorted = request_one(region, "filters")
        validate_equivalence(legacy_sorted, cards_sorted, filters_sorted, expected_total)
        samples.extend([
            metric("legacy", "sort_switch", region, legacy_sorted),
            metric("cards", "sort_switch", region, cards_sorted),
            metric("filters", "sort_switch", region, filters_sorted),
        ])

    # Read-only concurrent load: alternate cards-only and facets requests across VUs.
    for region in regions:
        split_pair(region)
        tasks = []
        with ThreadPoolExecutor(max_workers=args.vus) as pool:
            for vu in range(args.vus):
                for iteration in range(args.iterations):
                    route = "cards" if (vu + iteration) % 2 == 0 else "filters"
                    tasks.append(pool.submit(request_one, region, route))
            for future in as_completed(tasks):
                response = future.result()
                route = "cards" if response["url"].split("/api/v1/")[1].startswith("products?") else "filters"
                if route == "cards":
                    validate_cards(response, expected_total)
                else:
                    validate_filters(response)
                samples.append(metric(route, "concurrent", region, response))

    pair_summary = []
    pair_groups: dict[tuple[str, int], list[dict]] = {}
    for sample in pair_samples:
        pair_groups.setdefault((sample["phase"], sample["region"]), []).append(sample)
    for (phase, region), group in sorted(pair_groups.items()):
        pair_summary.append({
            "phase": phase,
            "region": region,
            "wall_ms": stats([item["wall_ms"] for item in group]),
            "combined_response_bytes": stats([item["response_bytes"] for item in group]),
        })

    report = {
        "scope": "synthetic isolated CI or explicitly supplied read-only staging URL; not production",
        "base_url_host": host,
        "mode": "cold_and_warm_local_cache" if args.clear_cache else "warm_only_read_only",
        "fixture": fixture,
        "load": {"vus": args.vus, "iterations_per_vu": args.iterations, "cycles": args.cycles},
        "routes": summarize(samples),
        "split_pair": pair_summary,
        "assertions": {
            "cards_only_omits_facets": True,
            "legacy_meta_filters_compatible": True,
            "split_facets_match_legacy": True,
            "split_card_ids_match_legacy": True,
            "region_switch_matches_legacy": True,
            "sort_switch_matches_legacy": True,
            "concurrent_gets_all_returned_200": True,
            "mutating_requests_sent": 0,
        },
    }
    (output_dir / "samples.json").write_text(json.dumps(samples, indent=2), encoding="utf-8")
    (output_dir / "report.json").write_text(json.dumps(report, indent=2), encoding="utf-8")
    print(json.dumps(report, indent=2))


if __name__ == "__main__":
    main()
