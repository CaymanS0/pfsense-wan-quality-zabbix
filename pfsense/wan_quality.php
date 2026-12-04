<?php
/*
 * pfSense WAN Quality - collector for the Zabbix Agent on pfSense.
 * Location: /conf/zabbix/wan_quality.php   (pfSense 2.7+ / PHP 8)
 *
 * Modes:
 *   gw                         JSON with state/latency/jitter/loss/source IP/interface of every gateway
 *   https GATEWAY [HOST]       short HTTPS probe leaving through the gateway's WAN IP (curl --interface)
 *   speed GATEWAY [BYTES] [MIN] returns the last cached throughput test and starts a new one
 *                              in the background when the cache is older than MIN minutes
 *   speedrun GATEWAY [BYTES]   (internal) runs the throughput test and writes the cache
 *
 * Always prints JSON; errors are returned as {"error": "..."} for Zabbix to handle.
 */
declare(strict_types=1);

const WANQ_CURL       = '/usr/local/bin/curl';
const WANQ_PHP        = '/usr/local/bin/php';
const WANQ_DAEMON     = '/usr/sbin/daemon';
const WANQ_CACHE_DIR  = '/tmp';
const WANQ_SPEED_URL  = 'https://speed.cloudflare.com/__down?bytes=%d';
const WANQ_HTTPS_PATH = '/cdn-cgi/trace';

/* Optional overrides in /conf/zabbix/wan_quality.conf (INI), e.g.:
 *   speed_url  = "https://speed.example.net/file?bytes=%d"   ; %d = bytes requested
 *   https_path = "/cdn-cgi/trace"
 */
function wanq_cfg(string $key, string $default): string {
    static $ini = null;
    if ($ini === null) {
        $f = __DIR__ . '/wan_quality.conf';
        $ini = is_file($f) ? (parse_ini_file($f, false, INI_SCANNER_RAW) ?: []) : [];
    }
    $v = isset($ini[$key]) ? trim((string)$ini[$key], " \"'") : '';
    return $v !== '' ? $v : $default;
}

function out(array $data): never {
    echo json_encode($data, JSON_UNESCAPED_SLASHES), PHP_EOL;
    exit(0);
}

function metric($v): ?float {
    if (is_int($v) || is_float($v)) return (float)$v;
    if (!is_string($v)) return null;
    if (!preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)\s*(ms|us|s|%)?\s*$/', $v, $m)) return null;
    $n = (float)$m[1];
    $u = $m[2] ?? '';
    if ($u === 'us') $n /= 1000;
    if ($u === 's')  $n *= 1000;
    return $n;
}

/* 0 online | 1 degraded (loss/delay) | 2 down (down/highloss/highdelay)
 * 3 manually disabled (force_down) | 4 not monitored | 5 unknown */
function state_code(string $status, string $sub): int {
    $s = strtolower($status);
    if ($s === 'force_down') return 3;
    if (in_array($s, ['down', 'offline', 'highloss', 'highdelay'], true)) return 2;
    if (in_array($s, ['loss', 'delay'], true)) return 1;
    if ($s === 'online') return 0;
    if ($s === 'none' || $s === '') return 4;
    return 5;
}

function gateways(): array {
    require_once('/etc/inc/gwlb.inc');
    $status = return_gateways_status(true);
    $conf   = return_gateways_array();
    if (!is_array($status)) $status = [];
    $list = [];
    foreach ($status as $key => $g) {
        if (!is_array($g)) continue;
        $name = (string)($g['name'] ?? $key);
        $c    = $conf[$name] ?? [];
        $st   = (string)($g['status'] ?? '');
        $sub  = (string)($g['substatus'] ?? 'none');
        $loss = metric($g['loss'] ?? null);
        $rtt  = metric($g['delay'] ?? null);
        $dev  = metric($g['stddev'] ?? null);
        if ($loss !== null && $loss >= 100) { $rtt = null; $dev = null; }
        $list[] = [
            'name'      => $name,
            'descr'     => (string)($c['descr'] ?? ''),
            'interface' => (string)($c['interface'] ?? ''),
            'iface_descr' => wanq_iface_descr($c),
            'source_ip' => (string)($g['srcip'] ?? ''),
            'monitor_ip'=> (string)($g['monitorip'] ?? ''),
            'gateway_ip'=> (string)($c['gateway'] ?? ''),
            'status'    => $st,
            'substatus' => $sub,
            'state'     => state_code($st, $sub),
            'rtt_ms'    => $rtt,
            'stddev_ms' => $dev,
            'loss_pct'  => $loss,
        ];
    }
    return wanq_mark_active($list);
}

/* Marks, for every gateway, whether it is active in a gateway group (failover/load balance)
 * and whether it holds the firewall's default route. Defensive: if pfSense internals change,
 * the fields become null instead of breaking collection. */
function wanq_mark_active(array $list): array {
    // Derived from the gateway group configuration (tier of each member) + current state of each gateway.
    // Read-only: never calls pfSense functions that touch routes. Active = online/degraded members in the lowest available tier.
    $groupsOf = []; $activeIn = []; $groupsOk = false;
    try {
        $conf = function_exists('config_get_path') ? config_get_path('gateways/gateway_group', [])
                                                   : ($GLOBALS['config']['gateways']['gateway_group'] ?? []);
        if (is_array($conf)) {
            $groupsOk = true;
            $state = [];
            foreach ($list as $g) $state[$g['name']] = $g['state'];
            foreach ($conf as $grp) {
                $gname = (string)($grp['name'] ?? '');
                $tiers = [];
                foreach ((array)($grp['item'] ?? []) as $item) {
                    $p = explode('|', (string)$item);
                    $member = $p[0]; $tier = (int)($p[1] ?? 1);
                    $groupsOf[$member][] = $gname;
                    if (in_array($state[$member] ?? null, [0, 1], true)) $tiers[$tier][] = $member;
                }
                if ($tiers) { ksort($tiers); foreach (reset($tiers) as $member) $activeIn[$member][] = $gname; }
            }
        }
    } catch (Throwable $e) { $groupsOk = false; }

    $defIf = null;
    // netstat works without root (route get needs root and pollutes the output on non-root agents)
    $out = shell_exec('/usr/bin/netstat -rn -f inet 2>&1');
    if (is_string($out) && preg_match('/^default\s+\S+\s+\S+\s+(\S+)/m', $out, $m)) $defIf = $m[1];

    foreach ($list as &$g) {
        $g['groups']        = $groupsOk ? array_values(array_unique($groupsOf[$g['name']] ?? [])) : null;
        $g['active_groups'] = $groupsOk ? array_values(array_unique($activeIn[$g['name']] ?? [])) : null;
        $g['active']        = $groupsOk ? (count($activeIn[$g['name']] ?? []) > 0 ? 1 : 0) : null;
        $g['default_route'] = $defIf === null ? null : ($defIf === $g['interface'] ? 1 : 0);
    }
    unset($g);
    return $list;
}

/* Interface description in pfSense (Interfaces > Assignments), e.g. "ISP_A". */
function wanq_iface_descr(array $c): string {
    if (!empty($c['friendlyifdescr'])) return (string)$c['friendlyifdescr'];
    $f = (string)($c['friendlyiface'] ?? '');
    if ($f === '') return '';
    try {
        if (function_exists('convert_friendly_interface_to_friendly_descr'))
            return (string)convert_friendly_interface_to_friendly_descr($f);
    } catch (Throwable $e) {}
    return strtoupper($f);
}

function find_gw(string $name): array {
    if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $name)) out(['error' => 'invalid gateway name']);
    foreach (gateways() as $g) {
        if ($g['name'] === $name) {
            if (!filter_var($g['source_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                out(['error' => 'gateway has no IPv4 source address', 'gateway' => $name, 'state' => $g['state']]);
            }
            return $g;
        }
    }
    out(['error' => 'gateway not found', 'gateway' => $name]);
}

function curl_json(array $args): array {
    $cmd = escapeshellcmd(WANQ_CURL) . ' ' . implode(' ', array_map('escapeshellarg', $args)) . ' 2>/dev/null';
    $raw = shell_exec($cmd);
    $j = is_string($raw) ? json_decode(trim($raw), true) : null;
    if (!is_array($j)) return ['error' => 'curl returned no JSON'];
    return $j;
}

function mode_https(string $gwName, string $host): void {
    if (!preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host)) out(['error' => 'invalid host']);
    $g = find_gw($gwName);
    $j = curl_json(['-q', '-s', '-o', '/dev/null', '--noproxy', '*', '--proto', '=https',
        '--interface', $g['source_ip'], '--connect-timeout', '4', '--max-time', '8',
        '-w', '%{json}', 'https://' . $host . wanq_cfg('https_path', WANQ_HTTPS_PATH)]);
    $keep = ['exitcode', 'errormsg', 'http_code', 'time_namelookup', 'time_connect',
             'time_appconnect', 'time_starttransfer', 'time_total', 'local_ip', 'remote_ip'];
    $res = ['gateway' => $gwName, 'source_ip' => $g['source_ip']];
    foreach ($keep as $k) if (array_key_exists($k, $j)) $res[$k] = $j[$k];
    if (isset($j['error'])) $res['error'] = $j['error'];
    $code = (int)($res['http_code'] ?? 0);
    $res['success'] = (($res['exitcode'] ?? 1) === 0 && $code >= 200 && $code < 400) ? 1 : 0;
    out($res);
}

function cache_file(string $gw): string { return WANQ_CACHE_DIR . '/wanq_speed_' . $gw . '.json'; }

function mode_speed(string $gwName, int $bytes, int $maxMin): void {
    if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $gwName)) out(['error' => 'invalid gateway name']);
    $file = cache_file($gwName);
    $age  = is_file($file) ? time() - (int)filemtime($file) : PHP_INT_MAX;
    if ($age >= $maxMin * 60) {
        // start in the background; the lock inside speedrun prevents concurrent runs
        $cmd = escapeshellcmd(WANQ_DAEMON) . ' -f ' . escapeshellarg(WANQ_PHP) . ' ' . escapeshellarg(__FILE__)
             . ' speedrun ' . escapeshellarg($gwName) . ' ' . (int)$bytes . ' >/dev/null 2>&1';
        exec($cmd);
    }
    if (!is_file($file)) out(['pending' => 1, 'gateway' => $gwName]);
    $j = json_decode((string)file_get_contents($file), true);
    if (!is_array($j)) out(['error' => 'invalid cache', 'gateway' => $gwName]);
    out($j);
}

function mode_speedrun(string $gwName, int $bytes): void {
    if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $gwName)) exit(1);
    $lock = fopen(WANQ_CACHE_DIR . '/wanq_speed_' . $gwName . '.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX | LOCK_NB)) exit(0);
    $res = ['gateway' => $gwName, 'ts' => time(), 'bytes_requested' => $bytes];
    try {
        $g = null;
        foreach (gateways() as $x) if ($x['name'] === $gwName) $g = $x;
        if ($g === null || !filter_var($g['source_ip'], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $res['error'] = 'gateway has no IPv4 source address';
            $res['success'] = 0;
        } else {
            $j = curl_json(['-q', '-s', '-o', '/dev/null', '--noproxy', '*', '--proto', '=https',
                '--interface', $g['source_ip'], '--connect-timeout', '5', '--max-time', '20',
                '-w', '%{json}', sprintf(wanq_cfg('speed_url', WANQ_SPEED_URL), $bytes)]);
            $res['source_ip']     = $g['source_ip'];
            $res['exitcode']      = $j['exitcode'] ?? null;
            $res['errormsg']      = $j['errormsg'] ?? ($j['error'] ?? null);
            $res['http_code']     = $j['http_code'] ?? null;
            $res['size_download'] = $j['size_download'] ?? 0;
            $res['time_total']    = $j['time_total'] ?? null;
            $speed = isset($j['speed_download']) ? (float)$j['speed_download'] * 8 / 1000000 : null;
            // exitcode 28 = hit the 20 s limit: partial throughput is still valid (slow link)
            $ok = in_array($res['exitcode'], [0, 28], true) && (int)$res['size_download'] > 0;
            $res['speed_mbps'] = $ok ? round($speed, 3) : null;
            $res['success']    = $ok ? 1 : 0;
        }
    } catch (Throwable $e) {
        $res['error'] = 'internal error: ' . $e->getMessage();
        $res['success'] = 0;
    }
    $file = cache_file($gwName);
    file_put_contents($file . '.tmp', json_encode($res, JSON_UNESCAPED_SLASHES));
    rename($file . '.tmp', $file);
    flock($lock, LOCK_UN);
    exit(0);
}

$mode = $argv[1] ?? '';
try {
    switch ($mode) {
        case 'gw':       out(['gateways' => gateways()]);
        case 'https':    mode_https($argv[2] ?? '', $argv[3] ?? 'speed.cloudflare.com');
        case 'speed':    mode_speed($argv[2] ?? '', max(100000, min(20000000, (int)($argv[3] ?? 2000000))),
                                    max(5, (int)($argv[4] ?? 30)));
        case 'speedrun': mode_speedrun($argv[2] ?? '', max(100000, min(20000000, (int)($argv[3] ?? 2000000))));
        default:         out(['error' => 'usage: gw | https GATEWAY [HOST] | speed GATEWAY [BYTES] [MIN]']);
    }
} catch (Throwable $e) {
    out(['error' => 'internal error: ' . $e->getMessage()]);
}
