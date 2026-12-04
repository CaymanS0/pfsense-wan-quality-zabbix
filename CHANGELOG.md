# Changelog

## v1.0.0 — 2026-12-04

First public release.

- pfSense collector (`wan_quality.php`): per-gateway discovery, dpinger state mapping, per-WAN HTTPS probe and background throughput test via `curl --interface`, active link detection from gateway group tiers, interface descriptions as labels. Read-only and safe for non-root agents. Optional `wan_quality.conf` to change the test targets.
- Zabbix template `pfSense WAN Quality`: latency, jitter, loss, flapping, throttled link, download and upload saturation, HTTPS probe and DNS alerts with hysteresis, per-gateway macro context and dependencies. YAML export plus an API builder script.
- WAN Quality Board: rotating wall-screen dashboard with link scores, ACTIVE/BEST badges, actionable suggestions, 24 h charts and availability. Contracted bandwidth is read from the Zabbix macros. Demo mode with an anonymised sample.
