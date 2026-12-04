<?php
declare(strict_types=1);
require_once __DIR__ . '/lib.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

// Demo mode: serves the anonymised snapshot in demo/ (no login, no Zabbix access). Disable with 'allow_demo' => false.
if (!empty($_GET['demo']) && !empty($CFG['allow_demo'])) { serve_demo(); exit; }

$tok = auth();
if (!$tok) { http_response_code(401); echo json_encode(['error' => 'login']); exit; }
session_write_close();

function gwname(string $key): ?string {
    return preg_match('/\["?([^",\]]+)"?(?:,[^\]]*)?\]/', $key, $m) ? $m[1] : null;
}

try {
    $mode = $_GET['mode'] ?? 'summary';
    if ($mode === 'summary') {
        $c = cache_get('summary', $CFG['cache_seconds']);
        if ($c === null) { $c = summary($tok); cache_put('summary', $c); }
        echo json_encode($c);
    } elseif ($mode === 'detail') {
        $hid = preg_replace('/\D/', '', (string)($_GET['hostid'] ?? ''));
        $c = cache_get('detail' . $hid, 240);
        if ($c === null) { $c = detail($tok, $hid); cache_put('detail' . $hid, $c); }
        echo json_encode($c);
    }
} catch (Throwable $e) {
    if (stripos($e->getMessage(), 'session') !== false || stripos($e->getMessage(), 'not authorized') !== false) {
        session_start(); unset($_SESSION['zbx']); http_response_code(401);
    } else http_response_code(500);
    echo json_encode(['error' => $e->getMessage()]);
}

function summary(string $tok): array {
    global $CFG;
    $tpl = zapi('template.get', ['filter' => ['host' => $CFG['template_name']], 'output' => ['templateid']], $tok);
    if (!$tpl) throw new RuntimeException('template not found');
    $hosts = zapi('host.get', ['templateids' => $tpl[0]['templateid'], 'output' => ['hostid', 'name'],
        'filter' => ['status' => 0]], $tok);
    $hosts = array_values(array_filter($hosts, fn($h) => !in_array($h['name'], $CFG['exclude_hosts'], true)));
    $hids = array_column($hosts, 'hostid');
    if (!$hids) return ['clients' => [], 'ts' => time()];

    $items = zapi('item.get', ['hostids' => $hids, 'output' => ['itemid', 'hostid', 'key_', 'lastvalue', 'lastclock', 'value_type'],
        'search' => ['key_' => ['wanq.gw.raw', 'wanq.gw.rtt[', 'wanq.gw.jitter[', 'wanq.gw.loss[', 'wanq.link.https.success[',
            'wanq.link.speed.mbps[', 'net.if.in["', 'net.if.out["', 'wanq.dns.success']],
        'searchByAny' => true], $tok);

    // Contracted bandwidth comes from the template/host macros, so Zabbix stays the single source of truth.
    $macros = macro_index(zapi('usermacro.get', ['hostids' => $hids, 'output' => ['hostid', 'macro', 'value']], $tok),
                          zapi('usermacro.get', ['templateids' => $tpl[0]['templateid'], 'output' => ['macro', 'value']], $tok));

    $byHost = []; $hist = ['0' => [], '3' => []];
    foreach ($items as $i) {
        $byHost[$i['hostid']][$i['key_']] = $i;
        if (preg_match('/^wanq\.gw\.(rtt|jitter|loss)\[/', $i['key_'])) $hist['0'][] = $i['itemid'];
        if (str_starts_with($i['key_'], 'wanq.link.https.success[')) $hist['3'][] = $i['itemid'];
    }
    $vals = [];
    foreach ($hist as $vt => $ids) {
        if (!$ids) continue;
        foreach (zapi('history.get', ['itemids' => $ids, 'history' => (int)$vt, 'time_from' => time() - 3600,
            'output' => ['itemid', 'value']], $tok) as $r) $vals[$r['itemid']][] = (float)$r['value'];
    }

    $out = [];
    foreach ($hosts as $h) {
        $it = $byHost[$h['hostid']] ?? [];
        $gws = json_decode($it['wanq.gw.raw']['lastvalue'] ?? '[]', true) ?: [];
        $links = [];
        foreach ($gws as $g) {
            $n = $g['name'];
            $get = function (string $k) use ($it, $n) { return $it[sprintf('wanq.%s["%s"]', $k, $n)] ?? null; };
            $series = function (string $k) use ($get, $vals) { $i = $get($k); return $i ? ($vals[$i['itemid']] ?? []) : []; };
            $https = $series('link.https.success');
            $sp = $get('link.speed.mbps');
            $in = $it[sprintf('net.if.in["%s",bytes]', $g['interface'])] ?? null;
            $outI = $it[sprintf('net.if.out["%s",bytes]', $g['interface'])] ?? null;
            $m = [
                'state'      => isset($g['state']) ? (int)$g['state'] : null,
                'rtt'        => avg($series('gw.rtt')),
                'jitter'     => avg($series('gw.jitter')),
                'loss'       => avg($series('gw.loss')),
                'https_rate' => $https ? array_sum($https) / count($https) : null,
                'speed'      => ($sp && $sp['lastclock'] !== '0') ? (float)$sp['lastvalue'] : null,
            ];
            $sc = score($m);
            $links[] = $m + $sc + [
                'name' => $n,
                'bw_down_mbps' => macro_value($macros, $h['hostid'], '{$WANQ.BW.MBPS}', $n, (float)$CFG['bw_mbps']),
                'bw_up_mbps'   => macro_value($macros, $h['hostid'], '{$WANQ.BW.UP.MBPS}', $n, 0.0),
                // label: interface description > gateway description (if set) > technical name
                'label' => (($f = trim((string)($g['iface_descr'] ?? ''))) !== '') ? $f
                    : ((($d = trim((string)($g['descr'] ?? ''))) !== '' && !preg_match('/^Interface .* Gateway$/i', $d)) ? $d : $n),
                'status' => $g['status'] ?? '', 'active' => $g['active'] ?? null,
                'default_route' => $g['default_route'] ?? null, 'interface' => $g['interface'],
                'rx_bps' => $in ? (float)$in['lastvalue'] : null, 'tx_bps' => $outI ? (float)$outI['lastvalue'] : null,
            ];
        }
        // active link: gateway group; otherwise default route; otherwise the only link
        $active = null;
        foreach ($links as $k => $l) if ($l['active'] === 1) { $active = $k; break; }
        if ($active === null) foreach ($links as $k => $l) if ($l['default_route'] === 1) { $active = $k; break; }
        if ($active === null && count($links) === 1) $active = 0;
        $inferred = false;   // older collector: infer the active link from traffic (the one carrying much more than the others)
        if ($active === null && count($links) > 1) {
            $rx = array_map(fn($l) => (float)($l['rx_bps'] ?? 0) + (float)($l['tx_bps'] ?? 0), $links);
            arsort($rx); $k = array_keys($rx);
            if ($rx[$k[0]] > 200000 && $rx[$k[0]] > 3 * $rx[$k[1]]) { $active = $k[0]; $inferred = true; }
        }
        $multi = array_keys(array_filter($links, fn($l) => $l['active'] === 1));   // load balance: several active links
        foreach ($links as $k => &$l) {
            $l['is_active'] = count($multi) > 1 ? in_array($k, $multi, true) : ($k === $active);
            $l['active_inferred'] = $inferred && $k === $active;
        } unset($l);
        $activeKnown = $active !== null;

        $best = null;
        foreach ($links as $k => $l) if ($best === null || $l['score'] > $links[$best]['score']) $best = $k;
        $warn = [];
        if ($active !== null && $best !== null && $best !== $active
            && $links[$best]['score'] - $links[$active]['score'] >= $CFG['score']['better_margin'])
            $warn[] = 'Backup (' . $links[$best]['label'] . ') is better than the active link';
        foreach ($links as $l) if ($l['state'] === 2) $warn[] = 'Link ' . $l['label'] . ' down';
        $dns = $it['wanq.dns.success']['lastvalue'] ?? null;
        if ($dns === '0') $warn[] = 'Firewall DNS failing';

        // Actionable suggestions, most to least severe (the board shows at most 2)
        $tips = [];
        foreach ($links as $l) {
            $role = $l['is_active'] ? 'active' : 'backup';
            if ($l['state'] === 2) $tips[] = [0, $l['is_active'] ? "Active link {$l['label']} down: contact the ISP now"
                : "{$l['label']} has no internet: backup unavailable, check modem/ISP"];
            if ($l['speed'] !== null && $l['speed'] < $CFG['score']['speed_ok_mbps'] / 4)
                $tips[] = [1, "{$l['label']} slow in throughput test ({$l['speed']} Mb/s): possible throttling, check billing/ISP"];
            if ($l['state'] !== 2 && $l['loss'] !== null && $l['loss'] >= 2)
                $tips[] = [$l['is_active'] ? 1 : 3, round($l['loss'], 1) . "% packet loss on $role {$l['label']}: open a ticket with the ISP"];
            if ($l['state'] !== 2 && $l['https_rate'] !== null && $l['https_rate'] < 0.9)
                $tips[] = [2, "{$l['label']} HTTPS access failing (" . round($l['https_rate'] * 100) . "% ok)"];
            if ($l['jitter'] !== null && $l['jitter'] >= 20)
                $tips[] = [$l['is_active'] ? 2 : 4, "High jitter on $role {$l['label']}: video calls may suffer"];
            $util = (float)$CFG['bw_util_tip'];
            if ($l['bw_down_mbps'] > 0 && $l['rx_bps'] !== null && $l['rx_bps'] > $util * $l['bw_down_mbps'] * 1e6)
                $tips[] = [2, "{$l['label']} download close to its limit ({$l['bw_down_mbps']} Mb/s)"];
            if ($l['bw_up_mbps'] > 0 && $l['tx_bps'] !== null && $l['tx_bps'] > $util * $l['bw_up_mbps'] * 1e6)
                $tips[] = [2, "{$l['label']} upload close to its limit ({$l['bw_up_mbps']} Mb/s)"];
        }
        if ($active !== null && $best !== null && $best !== $active
            && $links[$best]['score'] - $links[$active]['score'] >= $CFG['score']['better_margin'])
            $tips[] = [2, "{$links[$best]['label']} is performing better than the active link: consider swapping failover priority"];
        if ($dns === '0') $tips[] = [2, 'Firewall DNS failing: check the resolver'];
        usort($tips, fn($x, $y) => $x[0] <=> $y[0]);
        $tips = array_values(array_unique(array_column($tips, 1)));

        $ref = $active !== null ? $links[$active]["score"] : ($links ? max(array_column($links, 'score')) : 0);
        $min = $links ? min(array_column($links, 'score')) : 0;
        $level = 'green';
        if (!$links || $ref < $CFG['red_below'] || ($active === null && $links && max(array_column($links, "score")) < $CFG["red_below"])) $level = 'red';
        elseif ($min < $CFG['yellow_below'] || $warn) $level = 'yellow';
        if (array_filter($links, fn($l) => $l['state'] === 2) && $level === 'green') $level = 'yellow';

        $out[] = ['hostid' => $h['hostid'],
            'name' => str_starts_with($h['name'], $CFG['host_prefix']) ? substr($h['name'], strlen($CFG['host_prefix'])) : $h['name'],
            'level' => $level, 'warnings' => $warn, 'active_known' => $activeKnown, 'tips' => $tips, 'links' => $links, 'best' => $best !== null ? $links[$best]['name'] : null];
    }
    $rank = ['red' => 0, 'yellow' => 1, 'green' => 2];
    usort($out, fn($a, $b) => [$rank[$a['level']], $a['name']] <=> [$rank[$b['level']], $b['name']]);
    return ['clients' => $out, 'ts' => time(), 'cfg' => ['tiles' => $CFG['tiles_per_page'],
        'rotate' => $CFG['rotate_seconds'], 'refresh' => $CFG['refresh_seconds']]];
}

function detail(string $tok, string $hid): array {
    global $CFG;
    $from = time() - $CFG['chart_hours'] * 3600;
    $items = zapi('item.get', ['hostids' => $hid, 'output' => ['itemid', 'key_', 'value_type'],
        'search' => ['key_' => ['wanq.gw.rtt[', 'wanq.gw.loss[', 'wanq.gw.jitter[', 'wanq.gw.state[', 'wanq.link.speed.mbps[']],
        'searchByAny' => true], $tok);
    $series = []; $avail = [];
    $bucket = 600;
    foreach ($items as $i) {
        $metric = preg_match('/^wanq\.(?:gw|link)\.(rtt|loss|jitter|state|speed)/', $i['key_'], $m) ? $m[1] : null;
        $gw = gwname($i['key_']);
        if (!$metric || !$gw) continue;
        $rows = zapi('history.get', ['itemids' => $i['itemid'], 'history' => (int)$i['value_type'],
            'time_from' => $from, 'output' => ['clock', 'value'], 'sortfield' => 'clock'], $tok);
        if ($metric === 'state') {
            $ok = count(array_filter($rows, fn($r) => (int)$r['value'] === 0));
            $avail[$gw] = $rows ? round($ok / count($rows) * 100, 2) : null;
            continue;
        }
        $b = [];
        foreach ($rows as $r) $b[intdiv((int)$r['clock'], $bucket) * $bucket][] = (float)$r['value'];
        $pts = [];
        foreach ($b as $t => $v) $pts[] = [$t * 1000, round(array_sum($v) / count($v), 3)];
        $series[$metric][$gw] = $pts;
    }
    return ['hostid' => $hid, 'series' => $series, 'availability' => $avail, 'hours' => $CFG['chart_hours']];
}

/* Macro lookup with Zabbix precedence: host+context > template+context > host > template > default. */
function macro_index(array $hostMacros, array $tplMacros): array {
    $idx = ['host' => [], 'tpl' => []];
    $parse = function (string $m): array {
        if (preg_match('/^\{\$([A-Z0-9_.]+)(?::"?(.*?)"?)?\}$/', $m, $x)) return ['{$' . $x[1] . '}', $x[2] ?? null];
        return [$m, null];
    };
    foreach ($hostMacros as $m) { [$n, $c] = $parse($m['macro']); $idx['host'][$m['hostid']][$n][$c ?? ''] = $m['value']; }
    foreach ($tplMacros as $m)  { [$n, $c] = $parse($m['macro']); $idx['tpl'][$n][$c ?? ''] = $m['value']; }
    return $idx;
}
function macro_value(array $idx, string $hostid, string $name, string $ctx, float $default): float {
    $h = $idx['host'][$hostid][$name] ?? []; $t = $idx['tpl'][$name] ?? [];
    foreach ([$h[$ctx] ?? null, $t[$ctx] ?? null, $h[''] ?? null, $t[''] ?? null] as $v)
        if ($v !== null && is_numeric($v)) return (float)$v;
    return $default;
}

function serve_demo(): void {
    $dir = __DIR__ . '/demo';
    if (($_GET['mode'] ?? 'summary') === 'detail') {
        $hid = preg_replace('/\D/', '', (string)($_GET['hostid'] ?? ''));
        $d = json_decode((string)@file_get_contents("$dir/detail_$hid.json"), true);
        if (!is_array($d)) { http_response_code(404); echo json_encode(['error' => 'not found']); return; }
        $shift = (time() - (int)($d['snapshot_ts'] ?? time())) * 1000;   // make the charts end "now"
        foreach ($d['series'] as &$byGw) foreach ($byGw as &$pts) foreach ($pts as &$p) $p[0] += $shift;
        unset($byGw, $pts, $p);
        echo json_encode($d);
        return;
    }
    global $CFG;
    $s = json_decode((string)file_get_contents("$dir/summary.json"), true);
    $s['ts'] = time();
    $s['cfg'] = ['tiles' => $CFG['tiles_per_page'], 'rotate' => $CFG['rotate_seconds'], 'refresh' => $CFG['refresh_seconds']];
    echo json_encode($s);
}
