# pfSense WAN Quality for Zabbix

**Deeper WAN link monitoring for pfSense firewalls, plus a wall-screen board that shows which link is best for each client.**

Built for MSPs (Managed Service Providers) that run many client pfSense firewalls from one Zabbix server, and for anyone who wants more than "the gateway is up".

---

## Why

The usual pfSense templates for Zabbix tell you whether a gateway is online and give you its latency. That leaves a lot unanswered:

- **Is the link actually good?** Loss, jitter and latency under load, with sensible thresholds and per-link tuning.
- **Is the backup link usable?** An idle failover link is never really tested. You find out it is dead when you need it.
- **Did the ISP throttle the link?** A link cut to 1 Mbps (for example after an unpaid bill) still answers pings, so pfSense keeps it "online".
- **Which link is better right now, and which one is carrying traffic?** Comparing links means opening several graphs per firewall.
- **Is the internet up, or only the modem?** If the monitor IP is the ISP's modem or gateway, an internet outage behind it never shows up.

This project adds those answers on top of what you already have. It does not replace the official templates; it runs alongside them.

![WAN Quality Board](docs/board.png)

*The board with anonymised data from a real deployment. Clients with problems are pinned first; each link gets a score, ACTIVE/BEST badges and a suggestion.*

## What you get

**Collection (pfSense + Zabbix template)**

- Automatic discovery of every gateway: no fixed "link 1 / link 2" slots, any number of WANs.
- dpinger state mapped correctly: online, degraded (`loss`/`delay`), down (`down`, `highloss`, `highdelay`), manually disabled.
- Latency, jitter and packet loss with hysteresis (separate raise/recovery thresholds) and per-gateway overrides through macro context.
- **Per-WAN HTTPS probe** and **lightweight throughput test**, sent with `curl --interface <WAN IP>`, so each link is tested on its own, **including idle backup links**.
- The throughput test runs in the background with a cache, so it works on old agents (6.0/6.4) without hitting agent timeouts.
- **Active link detection** from the gateway group tiers (failover and load balance).
- WAN traffic per link, with download and upload saturation alerts based on the contracted bandwidth.
- Local DNS resolver check.
- Trigger dependencies: when a link is down you get one "link down" alert, not a cascade.

**WAN Quality Board (web dashboard)**

- One screen for all clients, made for a NOC wall TV: a status strip with every client plus large tiles that rotate.
- **Clients with problems are pinned first** and stay on screen while the problem lasts.
- A **0–100 score per link**, with **ACTIVE**, **backup** and **BEST** badges, and a warning when the backup performs better than the active link.
- **Actionable suggestions**, such as "backup has no internet: check modem/ISP" or "possible throttling: check billing/ISP".
- 24 h latency and loss charts with the links overlaid, and 24 h availability per link.
- Sign-in with Zabbix credentials (read through the Zabbix API, no separate user database).
- Contracted bandwidth is read from the Zabbix macros, so Zabbix stays the single source of truth.
- New firewalls appear automatically once the template is linked.
- A demo mode (`?demo=1`) with an anonymised sample, to try the board without a Zabbix server.

```
 pfSense (each client)                    Zabbix server                       Wall TV / browser
┌──────────────────────────┐   agent    ┌──────────────────────────┐  API   ┌──────────────────────┐
│ wan_quality.php          │──────────▶│ template "pfSense WAN     │◀──────│ WAN Quality Board    │
│  gw     → dpinger, tiers │           │ Quality": discovery,     │       │ score, ACTIVE/BEST,  │
│  https  → curl per WAN   │           │ items, triggers, macros  │       │ suggestions, charts  │
│  speed  → bg test + cache│           └──────────────────────────┘       └──────────────────────┘
│ pfsense_dns_probe.php    │
└──────────────────────────┘
```

## Requirements

- pfSense 2.7 or 2.8 (tested on 2.7.2 and 2.8.1).
- The Zabbix agent package on pfSense (tested with 6.0, 6.4 and 7.0).
- Zabbix server 7.0 or later (tested on 7.4).
- Outbound HTTPS from the firewall to `speed.cloudflare.com` on every WAN.
- For the board: a web server with PHP 8 and the curl extension that can reach the Zabbix API (the Zabbix server itself works well).

## Installation

### 1. On each pfSense

1. Create the folder: in **Diagnostics > Command Prompt**, run `mkdir -p /conf/zabbix`. **Diagnostics > Edit File** does not create folders.
2. Copy `pfsense/wan_quality.php` and `pfsense/pfsense_dns_probe.php` to `/conf/zabbix/`, for example with **Diagnostics > Edit File**. `/conf` survives pfSense upgrades.
3. In **Services > Zabbix Agent > Advanced Options > User Parameters**, add the content of `pfsense/userparameters.conf`.
4. Set the agent **Timeout** to **10**.
5. Recommended: set the monitor IP of each gateway to a public address, one per gateway, for example `1.1.1.1` and `1.0.0.1` (**System > Routing > Gateways**). pfSense adds a static route to the monitor IP through that WAN, so do not use an IP that the firewall or the clients use as DNS.
6. Test. The output must start with `{"gateways":`. The second command runs as the agent user, because on many installs the agent is not root:
   ```sh
   php /conf/zabbix/wan_quality.php gw
   su -m zabbix -c "/usr/local/bin/php /conf/zabbix/wan_quality.php gw"
   ```

### 2. In Zabbix

- Import `zabbix/template_pfsense_wan_quality.yaml` in **Data collection > Templates > Import**, or create the template through the API:
  ```sh
  cd zabbix
  ZABBIX_URL=https://zabbix.example.com/api_jsonrpc.php ZABBIX_TOKEN=xxxx python3 build_template.py
  ```
- Link **pfSense WAN Quality** to your pfSense hosts. It works next to the official templates.
- Set the contracted bandwidth per host, or per gateway with context: `{$WANQ.BW.MBPS}` for download and `{$WANQ.BW.UP.MBPS}` for upload, for example `{$WANQ.BW.MBPS:"WAN_DHCP"}` = 500. The upload alert stays off while the upload macro is 0.

### 3. The board

```sh
sudo mkdir -p /var/www/wan-board
sudo cp dashboard/*.php /var/www/wan-board/
sudo cp dashboard/apache-wan-board.conf /etc/apache2/conf-available/
sudo a2enconf apache-wan-board && sudo systemctl reload apache2
```

Open `https://<your-zabbix-host>/wan-board` and sign in with a Zabbix user. To try it first, open `/wan-board/?demo=1`. It shows the anonymised sample from `dashboard/demo/` without logging in. Set `'allow_demo' => false` in `config.php` to turn this off. For a wall TV, create a read-only Zabbix user with auto-logout disabled. Serve the board over HTTPS: the session cookie is long-lived so a TV stays signed in, and it is only marked Secure on HTTPS. Failed logins are rate-limited by Zabbix itself. Adjust `dashboard/config.php` to taste: tiles per screen, rotation time, host prefix to hide (for example `[FW] `), hosts to exclude and score weights.

## Macros

| Macro | Default | Meaning |
|---|---|---|
| `{$WANQ.GW.MATCHES}` / `{$WANQ.GW.NOT_MATCHES}` | `.*` / `^$` | Regex filters for discovered gateways |
| `{$WANQ.LOSS.WARN}` / `{$WANQ.LOSS.CRIT}` / `{$WANQ.LOSS.RECOVERY}` | 2 / 5 / 1 | Average loss % over 5 min |
| `{$WANQ.RTT.WARN}` / `{$WANQ.RTT.RECOVERY}` | 100 / 80 | Average latency (ms) over 5 min |
| `{$WANQ.JITTER.WARN}` / `{$WANQ.JITTER.RECOVERY}` | 20 / 15 | Average jitter (latency std dev, ms) over 5 min |
| `{$WANQ.FLAP.CHANGES}` | 4 | State changes in 15 min for the flapping alert |
| `{$WANQ.SPEED.MIN}` / `{$WANQ.SPEED.RECOVERY}` | 5 / 10 | Throughput test (Mb/s) for the throttled-link alert |
| `{$WANQ.SPEED.BYTES}` / `{$WANQ.SPEED.INTERVAL}` | 2000000 / 30 | Download size (bytes) and minimum interval (min) of the throughput test |
| `{$WANQ.BW.MBPS}` / `{$WANQ.BW.UP.MBPS}` | 200 / 0 | Contracted download and upload (Mb/s). Upload 0 = upload alert off |
| `{$WANQ.BW.UTIL.MAX}` | 80 | Usage % over 10 min for the saturation alerts |
| `{$WANQ.HTTPS.HOST}` | `speed.cloudflare.com` | Target of the per-link HTTPS probe (`/cdn-cgi/trace`) |
| `{$WANQ.DNS.SERVER}` / `{$WANQ.DNS.PORT}` / `{$WANQ.DNS.DOMAIN}` | `127.0.0.1` / 53 / `cloudflare.com` | Local DNS check (use port 5353 for AdGuard Home, for example) |
| `{$WANQ.DNS.WARN}` | 0.5 | Average resolution time (s) for the slow-DNS alert |

Every per-link macro accepts gateway-name context, for example `{$WANQ.SPEED.MIN:"LTE_BACKUP"}` = 1 for a slow LTE backup.

## Alerts

| Alert | Severity |
|---|---|
| Link down (pfSense down / highloss / highdelay) | High |
| Link possibly throttled by the ISP (2 throughput tests below the minimum) | High |
| Link flapping | Average |
| Critical packet loss | Average |
| Link saturated (download or upload) | Average |
| HTTPS probe failing | Average |
| pfSense DNS failing | Average |
| High packet loss, high latency, high jitter | Warning |
| pfSense DNS slow, collection has no data | Warning |

All per-link alerts depend on "link down", so an outage produces a single alert.

## How the board decides

**Link score (0–100, last hour).** A link starts at 100 and loses points:

| Factor | Penalty |
|---|---|
| Link down | score 0 |
| Degraded state | −30 |
| Packet loss | −8 per % (max −40) |
| Jitter above 5 ms | −1 per ms (max −20) |
| Latency above 20 ms | −0.5 per ms (max −15) |
| HTTPS probe failures | proportional (max −30) |
| Throughput test below 20 Mb/s | proportional (max −25) |

Weights live in `dashboard/config.php`. They are a sensible starting point chosen by hand, not a statistically validated model: tune them to what your clients actually feel.

**Active link.** The active link is the online (or degraded) member of the lowest tier in the gateway group. In load balance, several links are ACTIVE at once. With an older collector the board infers the active link from traffic and marks it `ACTIVE ~`.

**Throughput is a health test, not a speed test.** It downloads 2 MB. That is too small to reach the real capacity of a fast link, but it clearly separates a healthy link (tens of Mb/s) from a throttled or dead one (1–2 Mb/s, or a failure).

## Notes

- The collector is read-only: it never calls pfSense functions that change routes, and it works when the agent is not root.
- Zabbix 7.4 JavaScript preprocessing cannot "discard value" on failure, so the template uses JavaScript followed by a JSONPath `$.v` step with discard.
- The HTTPS and throughput tests target Cloudflare by default. To use your own server, set `{$WANQ.HTTPS.HOST}` and copy `pfsense/wan_quality.conf.example` to `/conf/zabbix/wan_quality.conf` with your `speed_url`. (The URL lives on the firewall because agent parameters cannot carry `?`.)

## Screenshots

| Board, page 2 of the rotation | Sign-in with Zabbix credentials |
|---|---|
| ![Board page 2](docs/board-page2.png) | ![Login](docs/login.png) |

All names in the screenshots are fictitious; the metrics come from a real deployment.

## Changelog

See [CHANGELOG.md](CHANGELOG.md).

## License

MIT
