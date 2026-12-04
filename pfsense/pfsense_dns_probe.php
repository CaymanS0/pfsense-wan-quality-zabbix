<?php
/* DNS probe for the Zabbix agent on pfSense. Requires PHP 7.3+; no extra package.
 * Usage: php pfsense_dns_probe.php SERVER_IP PORT DOMAIN
 * Queries A records over UDP, falling back to TCP on a truncated reply.
 */
declare(strict_types=1);

function dnsProbeName(string $domain): string {
    $domain = rtrim($domain, '.');
    if ($domain === '' || strlen($domain) > 253) {
        throw new RuntimeException('configuration: invalid domain');
    }
    $wire = '';
    foreach (explode('.', $domain) as $label) {
        if (!preg_match('/^[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?$/D', $label)) {
            throw new RuntimeException('configuration: invalid domain label');
        }
        $wire .= chr(strlen($label)) . $label;
    }
    return $wire . "\0";
}

function dnsProbeSkipName(string $packet, int &$offset): void {
    $size = strlen($packet);
    for ($labels = 0; $labels < 128; $labels++) {
        if ($offset >= $size) throw new RuntimeException('protocol: short DNS name');
        $length = ord($packet[$offset++]);
        if ($length === 0) return;
        if (($length & 0xc0) === 0xc0) {
            if ($offset >= $size) throw new RuntimeException('protocol: short DNS pointer');
            $pointer = (($length & 0x3f) << 8) | ord($packet[$offset++]);
            if ($pointer >= $size) throw new RuntimeException('protocol: invalid DNS pointer');
            return;
        }
        if (($length & 0xc0) !== 0 || $offset + $length > $size) {
            throw new RuntimeException('protocol: invalid DNS label');
        }
        $offset += $length;
    }
    throw new RuntimeException('protocol: too many DNS labels');
}

function dnsProbeParse(string $packet, int $id): array {
    if (strlen($packet) < 12) throw new RuntimeException('protocol: short DNS header');
    $h = unpack('nid/nflags/nquestions/nanswers/nauthority/nadditional', substr($packet, 0, 12));
    if ($h['id'] !== $id) throw new RuntimeException('protocol: DNS transaction ID mismatch');
    if (($h['flags'] & 0x8000) === 0 || ($h['flags'] & 0x7800) !== 0) {
        throw new RuntimeException('protocol: invalid DNS response flags');
    }
    $result = ['rcode' => $h['flags'] & 15, 'truncated' => ($h['flags'] & 0x0200) !== 0, 'answer_ips' => []];
    if ($result['truncated']) return $result;
    if ($h['questions'] !== 1 || $h['answers'] > 512) {
        throw new RuntimeException('protocol: invalid DNS record counts');
    }
    $offset = 12;
    dnsProbeSkipName($packet, $offset);
    if ($offset + 4 > strlen($packet)) throw new RuntimeException('protocol: short DNS question');
    $offset += 4;
    for ($i = 0; $i < $h['answers']; $i++) {
        dnsProbeSkipName($packet, $offset);
        if ($offset + 10 > strlen($packet)) throw new RuntimeException('protocol: short DNS answer');
        $rr = unpack('ntype/nclass/Nttl/nlength', substr($packet, $offset, 10));
        $offset += 10;
        if ($offset + $rr['length'] > strlen($packet)) throw new RuntimeException('protocol: short DNS data');
        if ($rr['type'] === 1 && $rr['class'] === 1 && $rr['length'] === 4) {
            $result['answer_ips'][] = inet_ntop(substr($packet, $offset, 4));
        }
        $offset += $rr['length'];
    }
    return $result;
}

function dnsProbeRead($socket, int $length, float $deadline): string {
    $data = '';
    while (strlen($data) < $length) {
        $left = $deadline - microtime(true);
        if ($left <= 0) throw new RuntimeException('timeout: DNS response');
        $sec = (int) $left;
        stream_set_timeout($socket, $sec, max(1, (int)(($left - $sec) * 1000000)));
        $chunk = @fread($socket, $length - strlen($data));
        if ($chunk === false || $chunk === '') {
            $meta = stream_get_meta_data($socket);
            throw new RuntimeException(!empty($meta['timed_out']) ? 'timeout: DNS response' : 'transport: DNS connection closed');
        }
        $data .= $chunk;
    }
    return $data;
}

function dnsProbeExchange(string $server, int $port, string $query, string $transport): string {
    $address = strpos($server, ':') !== false ? '[' . $server . ']' : $server;
    $socket = @stream_socket_client($transport . '://' . $address . ':' . $port, $errno, $error, 2);
    if (!$socket) throw new RuntimeException('transport: cannot open DNS socket (' . $errno . ')');
    try {
        stream_set_timeout($socket, 2);
        $payload = $transport === 'tcp' ? pack('n', strlen($query)) . $query : $query;
        if (@fwrite($socket, $payload) !== strlen($payload)) throw new RuntimeException('transport: short DNS write');
        $deadline = microtime(true) + 2;
        if ($transport === 'tcp') {
            $prefix = dnsProbeRead($socket, 2, $deadline);
            $length = unpack('nlength', $prefix)['length'];
            if ($length < 12 || $length > 16384) throw new RuntimeException('protocol: invalid DNS TCP length');
            return dnsProbeRead($socket, $length, $deadline);
        }
        $response = @fread($socket, 16384);
        if ($response === false || $response === '') {
            $meta = stream_get_meta_data($socket);
            throw new RuntimeException(!empty($meta['timed_out']) ? 'timeout: DNS response' : 'transport: no DNS response');
        }
        return $response;
    } finally {
        fclose($socket);
    }
}

function dnsProbeMain(array $args): array {
    $started = microtime(true);
    $out = ['schema_version' => 1, 'server' => $args[1] ?? '', 'port' => $args[2] ?? '',
        'query' => $args[3] ?? '', 'transport' => 'udp', 'success' => 0, 'rcode' => null,
        'elapsed' => 0, 'answer_ips' => [], 'error' => null];
    try {
        if (count($args) !== 4 || !filter_var($out['server'], FILTER_VALIDATE_IP)
            || !ctype_digit($out['port']) || (int)$out['port'] < 1 || (int)$out['port'] > 65535) {
            throw new RuntimeException('configuration: expected SERVER_IP PORT DOMAIN');
        }
        $id = random_int(0, 65535);
        $query = pack('nnnnnn', $id, 0x0100, 1, 0, 0, 0) . dnsProbeName($out['query']) . pack('nn', 1, 1);
        $parsed = dnsProbeParse(dnsProbeExchange($out['server'], (int)$out['port'], $query, 'udp'), $id);
        if ($parsed['truncated']) {
            $out['transport'] = 'tcp';
            $parsed = dnsProbeParse(dnsProbeExchange($out['server'], (int)$out['port'], $query, 'tcp'), $id);
            if ($parsed['truncated']) throw new RuntimeException('protocol: truncated DNS TCP reply');
        }
        $out['rcode'] = $parsed['rcode'];
        $out['answer_ips'] = $parsed['answer_ips'];
        if ($out['rcode'] !== 0) {
            $labels = [1 => 'FORMERR', 2 => 'SERVFAIL', 3 => 'NXDOMAIN', 4 => 'NOTIMP', 5 => 'REFUSED'];
            throw new RuntimeException('DNS: ' . ($labels[$out['rcode']] ?? ('RCODE ' . $out['rcode'])));
        }
        if (count($out['answer_ips']) === 0) throw new RuntimeException('DNS: NOERROR without an A record');
        $out['success'] = 1;
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }
    $out['elapsed'] = round(microtime(true) - $started, 6);
    return $out;
}

if (!defined('PFSENSE_DNS_PROBE_TEST')) {
    echo json_encode(dnsProbeMain($argv), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES), PHP_EOL;
}
