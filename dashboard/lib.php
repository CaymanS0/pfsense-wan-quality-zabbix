<?php
declare(strict_types=1);
$CFG = require __DIR__ . '/config.php';

session_name('wanboard');
$https = (($_SERVER['HTTPS'] ?? '') !== '' && $_SERVER['HTTPS'] !== 'off') || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
// Long-lived session so a wall TV stays signed in; the cookie is HttpOnly and Secure when served over HTTPS.
session_set_cookie_params(['lifetime' => 86400 * 365, 'httponly' => true, 'secure' => $https, 'samesite' => 'Lax']);
ini_set('session.gc_maxlifetime', (string)(86400 * 365));
session_start();

function zapi(string $method, array $params, ?string $auth = null) {
    global $CFG;
    $h = ['Content-Type: application/json-rpc'];
    if ($auth) $h[] = 'Authorization: Bearer ' . $auth;
    $ch = curl_init($CFG['zabbix_api']);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $h,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_POSTFIELDS => json_encode(['jsonrpc' => '2.0', 'method' => $method, 'params' => $params, 'id' => 1])]);
    $r = curl_exec($ch);
    curl_close($ch);
    $d = json_decode((string)$r, true);
    if (!is_array($d)) throw new RuntimeException('no response from the Zabbix API');
    if (isset($d['error'])) throw new RuntimeException($d['error']['data'] ?? $d['error']['message']);
    return $d['result'];
}

function auth(): ?string { return $_SESSION['zbx'] ?? null; }

function avg(array $v): ?float { return $v ? array_sum($v) / count($v) : null; }

/* Link score 0-100. $m = metrics from the last hour. */
function score(array $m): array {
    global $CFG; $s = $CFG['score']; $pen = [];
    if (($m['state'] ?? null) === 2) return ['score' => 0, 'why' => ['link down']];
    $n = 100.0;
    if (($m['state'] ?? null) === 1) { $n -= $s['degraded']; $pen[] = 'degraded'; }
    if ($m['loss'] !== null && $m['loss'] > 0) {
        $p = min($s['loss_max'], $m['loss'] * $s['loss_per_pct']); $n -= $p; if ($p >= 4) $pen[] = 'loss';
    }
    if ($m['jitter'] !== null && $m['jitter'] > $s['jitter_free_ms']) {
        $p = min($s['jitter_max'], ($m['jitter'] - $s['jitter_free_ms']) * $s['jitter_per_ms']); $n -= $p; if ($p >= 4) $pen[] = 'jitter';
    }
    if ($m['rtt'] !== null && $m['rtt'] > $s['rtt_free_ms']) {
        $p = min($s['rtt_max'], ($m['rtt'] - $s['rtt_free_ms']) * $s['rtt_per_ms']); $n -= $p; if ($p >= 4) $pen[] = 'latency';
    }
    if ($m['https_rate'] !== null && $m['https_rate'] < 1) {
        $p = (1 - $m['https_rate']) * $s['https_fail_max']; $n -= $p; if ($p >= 4) $pen[] = 'HTTPS failing';
    }
    if ($m['speed'] !== null && $m['speed'] < $s['speed_ok_mbps']) {
        $p = ($s['speed_ok_mbps'] - $m['speed']) / $s['speed_ok_mbps'] * $s['speed_max']; $n -= $p; if ($p >= 4) $pen[] = 'low throughput';
    }
    return ['score' => (int)round(max(0, $n)), 'why' => $pen];
}

function cache_get(string $k, int $ttl) {
    $f = sys_get_temp_dir() . '/wanboard_' . md5($k) . '.json';
    if (is_file($f) && time() - filemtime($f) < $ttl) return json_decode((string)file_get_contents($f), true);
    return null;
}
function cache_put(string $k, $v): void {
    $f = sys_get_temp_dir() . '/wanboard_' . md5($k) . '.json';
    file_put_contents($f . '.tmp', json_encode($v)); rename($f . '.tmp', $f);
}
