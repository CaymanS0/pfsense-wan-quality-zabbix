<?php
// WAN Quality Board - configuration. Adjust here; no need to touch the other files.
return [
    'zabbix_api'     => 'http://localhost/zabbix/api_jsonrpc.php',
    'template_name'  => 'pfSense WAN Quality',
    'host_prefix'    => '',             // prefix stripped from host names on screen, e.g. '[FW] '
    'exclude_hosts'  => [],             // exact Zabbix host names to hide
    'allow_demo'     => true,           // index.php?demo=1 shows the anonymised sample in demo/ without login

    // Screen
    'tiles_per_page' => 4,              // clients per screen
    'rotate_seconds' => 120,            // time each screen stays up
    'refresh_seconds'=> 60,             // data refresh
    'cache_seconds'  => 50,             // server-side cache (eases load on Zabbix)
    'chart_hours'    => 24,
    'bw_mbps'        => 200,            // fallback download bandwidth when the {$WANQ.BW.MBPS} macro is missing
    'bw_util_tip'    => 0.8,            // share of the contracted bandwidth that triggers "close to its limit"

    // Link score 0-100 (window: last hour). Penalties:
    'score' => [
        'degraded'          => 30,      // pfSense "degraded" state
        'loss_per_pct'      => 8,  'loss_max'   => 40,
        'jitter_free_ms'    => 5,  'jitter_per_ms' => 1,   'jitter_max' => 20,
        'rtt_free_ms'       => 20, 'rtt_per_ms'    => 0.5, 'rtt_max'    => 15,
        'https_fail_max'    => 30,      // proportional to the HTTPS probe failure rate
        'speed_ok_mbps'     => 20, 'speed_max'     => 25,  // below this, lose up to speed_max
        'better_margin'     => 10,      // backup "better than active" when the gap exceeds this
    ],
    // Client colour
    'red_below'    => 50,
    'yellow_below' => 80,
];
