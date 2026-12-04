#!/usr/bin/env python3
"""Creates the 'pfSense WAN Quality' template through the Zabbix API (tested on 7.4).
Usage: ZABBIX_URL=... ZABBIX_TOKEN=... python3 build_template.py [--recreate]"""
import sys, os
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from zapi import api

NAME = "pfSense WAN Quality"
T = NAME
GROUP = "Templates/Network"

old = api("template.get", {"filter": {"host": NAME}, "output": ["templateid"]})
if old:
    if api("host.get", {"templateids": old[0]["templateid"], "output": ["hostid"]}):
        raise SystemExit("template already exists and is linked to hosts; aborting")
    if "--recreate" not in sys.argv:
        raise SystemExit("template already exists; use --recreate")
    api("template.delete", [old[0]["templateid"]])

g = api("templategroup.get", {"filter": {"name": GROUP}, "output": ["groupid"]})
gid = g[0]["groupid"] if g else api("templategroup.create", {"name": GROUP})["groupids"][0]

M = [  # macro, value, description
 ("{$WANQ.GW.MATCHES}", ".*", "Regex of gateways to include."),
 ("{$WANQ.GW.NOT_MATCHES}", "^$", "Regex of gateways to exclude."),
 ("{$WANQ.LOSS.WARN}", "2", "Average loss % over 5 min for a warning. Supports gateway-name context."),
 ("{$WANQ.LOSS.CRIT}", "5", "Average loss % over 5 min for average severity."),
 ("{$WANQ.LOSS.RECOVERY}", "1", "Loss % that closes the loss alerts."),
 ("{$WANQ.RTT.WARN}", "100", "Average latency (ms) over 5 min for a warning."),
 ("{$WANQ.RTT.RECOVERY}", "80", "Latency (ms) that closes the alert."),
 ("{$WANQ.JITTER.WARN}", "20", "Average latency standard deviation (ms) over 5 min for a warning."),
 ("{$WANQ.JITTER.RECOVERY}", "15", "Standard deviation (ms) that closes the alert."),
 ("{$WANQ.FLAP.CHANGES}", "4", "Gateway state changes in 15 min that raise the flapping alert."),
 ("{$WANQ.SPEED.MIN}", "5", "Minimum expected throughput (Mb/s). Below this in 2 consecutive tests = throttled link. Supports context."),
 ("{$WANQ.SPEED.RECOVERY}", "10", "Throughput (Mb/s) that closes the throttled-link alert."),
 ("{$WANQ.SPEED.BYTES}", "2000000", "Download size of the throughput test (bytes)."),
 ("{$WANQ.SPEED.INTERVAL}", "30", "Minimum interval between throughput tests (minutes)."),
 ("{$WANQ.BW.MBPS}", "200", "Contracted download bandwidth (Mb/s). Supports gateway-name context."),
 ("{$WANQ.BW.UP.MBPS}", "0", "Contracted upload bandwidth (Mb/s). 0 disables the upload saturation alert. Supports gateway-name context."),
 ("{$WANQ.BW.UTIL.MAX}", "80", "Bandwidth usage % over 10 min for the saturation alerts."),
 ("{$WANQ.HTTPS.HOST}", "speed.cloudflare.com", "Host for the per-link HTTPS probe (path /cdn-cgi/trace)."),
 ("{$WANQ.DNS.SERVER}", "127.0.0.1", "IP where the pfSense resolver listens."),
 ("{$WANQ.DNS.PORT}", "53", "Resolver port."),
 ("{$WANQ.DNS.DOMAIN}", "cloudflare.com", "Domain queried by the DNS test."),
 ("{$WANQ.DNS.WARN}", "0.5", "Average resolution time (s) over 5 min for a warning."),
]

tid = api("template.create", {
    "host": NAME, "name": NAME, "groups": [{"groupid": gid}],
    "description": ("WAN link quality for pfSense: dpinger state/latency/jitter/loss, "
                    "HTTPS probe and throughput test per WAN (curl --interface), WAN traffic and local DNS. "
                    "Requires the Zabbix agent on pfSense, /conf/zabbix/wan_quality.php, /conf/zabbix/pfsense_dns_probe.php "
                    "and the UserParameters from the README. Independent from other templates."),
    "macros": [{"macro": a, "value": b, "description": c} for a, b, c in M],
    "tags": [{"tag": "class", "value": "network"}, {"tag": "target", "value": "pfsense"}],
})["templateids"][0]

vm = api("valuemap.create", {"hostid": tid, "name": "WAN gateway state", "mappings": [
    {"value": "0", "newvalue": "Online"}, {"value": "1", "newvalue": "Degraded"},
    {"value": "2", "newvalue": "Down"}, {"value": "3", "newvalue": "Manually disabled"},
    {"value": "4", "newvalue": "Not monitored"}, {"value": "5", "newvalue": "Unknown"}]})["valuemapids"][0]

DISCARD = {"error_handler": "1", "error_handler_params": ""}
def js(code, discard=False):
    return {"type": "21", "params": code, "error_handler": "0", "error_handler_params": ""}

def jsd(code):
    """Zabbix 7.4 JS steps cannot 'discard on fail': if the code throws, return {} and the JSONPath $.v step discards the value."""
    wrapped = "try{var r=(function(value){" + code + "})(value);return JSON.stringify({v:r});}catch(e){return '{}';}"
    return [{"type": "21", "params": wrapped, "error_handler": "0", "error_handler_params": ""},
            {"type": "12", "params": "$.v", "error_handler": "1", "error_handler_params": ""}]

# ---------- template items ----------
raw = api("item.create", {"hostid": tid, "name": "Gateways: raw data (JSON)", "key_": "wanq.gw.raw",
    "type": "0", "value_type": "4", "delay": "30s", "history": "1d", "trends": "0",
    "preprocessing": [{"type": "12", "params": "$.gateways", "error_handler": "0", "error_handler_params": ""}],
    "tags": [{"tag": "component", "value": "raw"}]})["itemids"][0]

dnsraw = api("item.create", {"hostid": tid, "name": "DNS {$WANQ.DNS.DOMAIN}: result (JSON)",
    "key_": "pfsense.dns.raw[{$WANQ.DNS.SERVER},{$WANQ.DNS.PORT},{$WANQ.DNS.DOMAIN}]",
    "type": "0", "value_type": "4", "delay": "1m", "history": "1d", "trends": "0",
    "preprocessing": [js("var p=JSON.parse(value);if(p.schema_version!==1)throw 'invalid DNS JSON';return value;")],
    "tags": [{"tag": "component", "value": "dns"}]})["itemids"][0]
dns_ok = api("item.create", {"hostid": tid, "name": "DNS {$WANQ.DNS.DOMAIN}: success", "key_": "wanq.dns.success",
    "type": "18", "master_itemid": dnsraw, "value_type": "3", "history": "30d",
    "preprocessing": [{"type": "12", "params": "$.success", "error_handler": "0", "error_handler_params": ""}],
    "tags": [{"tag": "component", "value": "dns"}]})
api("item.create", {"hostid": tid, "name": "DNS {$WANQ.DNS.DOMAIN}: resolution time", "key_": "wanq.dns.time",
    "type": "18", "master_itemid": dnsraw, "value_type": "0", "units": "s", "history": "30d",
    "preprocessing": jsd("var p=JSON.parse(value);if(p.success!==1)throw 'failed';return p.elapsed;"),
    "tags": [{"tag": "component", "value": "dns"}]})
api("item.create", {"hostid": tid, "name": "DNS {$WANQ.DNS.DOMAIN}: error", "key_": "wanq.dns.error",
    "type": "18", "master_itemid": dnsraw, "value_type": "4", "history": "7d", "trends": "0",
    "preprocessing": [js("var p=JSON.parse(value);return p.error||'ok';")],
    "tags": [{"tag": "component", "value": "dns"}]})

# ---------- gateway discovery ----------
lld = api("discoveryrule.create", {"hostid": tid, "name": "Gateway discovery (dpinger)", "key_": "wanq.gw.discovery",
    "type": "18", "master_itemid": raw, "lifetime_type": "0", "lifetime": "7d",
    "enabled_lifetime_type": "1",
    "preprocessing": [
        js("var a=JSON.parse(value),o=[];for(var i=0;i<a.length;i++){o.push({'{#GW.NAME}':a[i].name,"
           "'{#GW.IF}':a[i].interface,'{#GW.DESCR}':a[i].descr||a[i].name});}return JSON.stringify(o);"),
        {"type": "20", "params": "1h", "error_handler": "0", "error_handler_params": ""}],
    "filter": {"evaltype": "1", "conditions": [
        {"macro": "{#GW.NAME}", "operator": "8", "value": "{$WANQ.GW.MATCHES}"},
        {"macro": "{#GW.NAME}", "operator": "9", "value": "{$WANQ.GW.NOT_MATCHES}"}]},
})["itemids"][0]

GWTAG = [{"tag": "gateway", "value": "{#GW.NAME}"}]
def pick(field, check_null=True):
    return ("var a=JSON.parse(value);for(var i=0;i<a.length;i++){if(a[i].name==='{#GW.NAME}'){var v=a[i]." + field +
            ";if(v===null||v===undefined)throw 'no value';return v;}}throw 'gateway missing';")

def proto(name, key, vt, **kw):
    p = {"hostid": tid, "ruleid": lld, "name": name, "key_": key, "value_type": vt,
         "tags": kw.pop("tags", GWTAG)}
    p.update(kw)
    return api("itemprototype.create", p)["itemids"][0]

proto("Link {#GW.DESCR}: state", 'wanq.gw.state["{#GW.NAME}"]', "3", type="18", master_itemid=raw,
      valuemapid=vm, history="90d", preprocessing=jsd(pick("state")))
proto("Link {#GW.DESCR}: latency", 'wanq.gw.rtt["{#GW.NAME}"]', "0", type="18", master_itemid=raw,
      units="ms", history="30d", preprocessing=jsd(pick("rtt_ms")))
proto("Link {#GW.DESCR}: jitter (latency std dev)", 'wanq.gw.jitter["{#GW.NAME}"]', "0", type="18",
      master_itemid=raw, units="ms", history="30d", preprocessing=jsd(pick("stddev_ms")))
proto("Link {#GW.DESCR}: packet loss", 'wanq.gw.loss["{#GW.NAME}"]', "0", type="18", master_itemid=raw,
      units="%", history="30d", preprocessing=jsd(pick("loss_pct")))
proto("Link {#GW.DESCR}: state changes in 15 min", 'wanq.gw.flaps["{#GW.NAME}"]', "3", type="15",
      delay="1m", history="30d", params='changecount(//wanq.gw.state["{#GW.NAME}"],15m)')

https = proto("Link {#GW.DESCR}: HTTPS probe (JSON)", 'wanq.link.https[{#GW.NAME},{$WANQ.HTTPS.HOST}]', "4",
      type="0", delay="1m", history="1d", trends="0",
      preprocessing=[js("var p=JSON.parse(value);if(p.success===undefined)throw (p.error||'invalid response');return value;")])
proto("Link {#GW.DESCR}: HTTPS probe success", 'wanq.link.https.success["{#GW.NAME}"]', "3", type="18",
      master_itemid=https, history="30d",
      preprocessing=[{"type": "12", "params": "$.success", "error_handler": "0", "error_handler_params": ""}])
proto("Link {#GW.DESCR}: HTTPS probe total time", 'wanq.link.https.time["{#GW.NAME}"]', "0", type="18",
      master_itemid=https, units="s", history="30d",
      preprocessing=jsd("var p=JSON.parse(value);if(p.success!==1)throw 'failed';return p.time_total;"))
proto("Link {#GW.DESCR}: HTTPS probe TCP connect", 'wanq.link.https.tcp["{#GW.NAME}"]', "0", type="18",
      master_itemid=https, units="s", history="30d",
      preprocessing=jsd("var p=JSON.parse(value);if(p.success!==1)throw 'failed';return Math.max(0,p.time_connect-p.time_namelookup);"))
proto("Link {#GW.DESCR}: HTTPS probe error", 'wanq.link.https.error["{#GW.NAME}"]', "4", type="18",
      master_itemid=https, history="7d", trends="0",
      preprocessing=[js("var p=JSON.parse(value);return p.errormsg||p.error||'ok';")])

speed = proto("Link {#GW.DESCR}: throughput test (JSON)",
      'wanq.link.speed[{#GW.NAME},{$WANQ.SPEED.BYTES},{$WANQ.SPEED.INTERVAL}]', "4", type="0", delay="5m",
      history="7d", trends="0",
      preprocessing=[js("var p=JSON.parse(value);if(p.pending)throw 'waiting for the first test';"
                        "if(p.ts===undefined)throw (p.error||'invalid response');return value;"),
                     {"type": "19", "params": "", "error_handler": "0", "error_handler_params": ""}])
proto("Link {#GW.DESCR}: measured throughput", 'wanq.link.speed.mbps["{#GW.NAME}"]', "0", type="18",
      master_itemid=speed, units="Mbps", history="90d",
      preprocessing=jsd("var p=JSON.parse(value);if(p.success!==1||p.speed_mbps===null)throw 'failed';return p.speed_mbps;"))
proto("Link {#GW.DESCR}: throughput test success", 'wanq.link.speed.success["{#GW.NAME}"]', "3", type="18",
      master_itemid=speed, history="90d",
      preprocessing=[{"type": "12", "params": "$.success", "error_handler": "0", "error_handler_params": ""}])

for d, k in (("download", "in"), ("upload", "out")):
    proto("Link {#GW.DESCR}: " + d + " traffic", 'net.if.' + k + '["{#GW.IF}",bytes]', "3", type="0", delay="1m",
          units="bps", history="30d",
          preprocessing=[{"type": "10", "params": "", "error_handler": "0", "error_handler_params": ""},
                         {"type": "1", "params": "8", "error_handler": "0", "error_handler_params": ""}])

# ---------- triggers ----------
def k(key): return "/" + T + "/" + key
ST, LOSS, RTT, JIT = (k('wanq.gw.%s["{#GW.NAME}"]' % x) for x in ("state", "loss", "rtt", "jitter"))
FLAP = k('wanq.gw.flaps["{#GW.NAME}"]')
HOK = k('wanq.link.https.success["{#GW.NAME}"]')
SPD = k('wanq.link.speed.mbps["{#GW.NAME}"]')
IN = k('net.if.in["{#GW.IF}",bytes]')
OUT = k('net.if.out["{#GW.IF}",bytes]')
C = ':"{#GW.NAME}"'

def tp(desc, expr, prio, rec=None, opdata="", comments=""):
    p = {"description": desc, "expression": expr, "priority": str(prio), "opdata": opdata,
         "comments": comments, "tags": [{"tag": "gateway", "value": "{#GW.NAME}"}]}
    if rec:
        p.update({"recovery_mode": "1", "recovery_expression": rec})
    return api("triggerprototype.create", p)["triggerids"][0]

t_down = tp("Link {#GW.DESCR} down ({#GW.NAME})",
    "count(%s,#2,\"eq\",2)=2" % ST, 4, "count(%s,#2,\"ne\",2)=2" % ST, "State: {ITEM.LASTVALUE1}",
    "pfSense marked the gateway as down (outage, or loss/latency above the dpinger limits).")
t_flap = tp("Link {#GW.DESCR} flapping ({#GW.NAME})",
    "last(%s)>={$WANQ.FLAP.CHANGES%s}" % (FLAP, C), 3, "last(%s)=0" % FLAP, "Changes in 15 min: {ITEM.LASTVALUE1}")
t_lossc = tp("Link {#GW.DESCR}: critical packet loss ({#GW.NAME})",
    "avg(%s,5m)>{$WANQ.LOSS.CRIT%s} and count(%s,5m)>=8" % (LOSS, C, LOSS), 3,
    "avg(%s,5m)<{$WANQ.LOSS.RECOVERY%s}" % (LOSS, C), "Average loss 5 min: {ITEM.VALUE1}")
t_lossw = tp("Link {#GW.DESCR}: high packet loss ({#GW.NAME})",
    "avg(%s,5m)>{$WANQ.LOSS.WARN%s} and count(%s,5m)>=8" % (LOSS, C, LOSS), 2,
    "avg(%s,5m)<{$WANQ.LOSS.RECOVERY%s}" % (LOSS, C), "Average loss 5 min: {ITEM.VALUE1}")
t_rtt = tp("Link {#GW.DESCR}: high latency ({#GW.NAME})",
    "avg(%s,5m)>{$WANQ.RTT.WARN%s} and count(%s,5m)>=8" % (RTT, C, RTT), 2,
    "avg(%s,5m)<{$WANQ.RTT.RECOVERY%s}" % (RTT, C), "Average latency 5 min: {ITEM.VALUE1}")
t_jit = tp("Link {#GW.DESCR}: high jitter ({#GW.NAME})",
    "avg(%s,5m)>{$WANQ.JITTER.WARN%s} and count(%s,5m)>=8" % (JIT, C, JIT), 2,
    "avg(%s,5m)<{$WANQ.JITTER.RECOVERY%s}" % (JIT, C), "Average jitter 5 min: {ITEM.VALUE1}")
t_slow = tp("Link {#GW.DESCR} possibly throttled by the ISP ({#GW.NAME})",
    "count(%s,#2,\"lt\",{$WANQ.SPEED.MIN%s})=2" % (SPD, C), 4,
    "last(%s)>{$WANQ.SPEED.RECOVERY%s}" % (SPD, C), "Measured throughput: {ITEM.LASTVALUE1}",
    "Two consecutive throughput tests below the minimum. Typical of an ISP speed cut (e.g. unpaid bill) or an ISP-side problem.")
t_sat = tp("Link {#GW.DESCR} saturated ({#GW.NAME})",
    "avg(%s,10m)>{$WANQ.BW.MBPS%s}*10000*{$WANQ.BW.UTIL.MAX}" % (IN, C), 3,
    "avg(%s,10m)<{$WANQ.BW.MBPS%s}*10000*({$WANQ.BW.UTIL.MAX}-10)" % (IN, C), "Average download 10 min: {ITEM.VALUE1}")
t_https = tp("Link {#GW.DESCR}: HTTPS probe failing ({#GW.NAME})",
    "count(%s,#3,\"eq\",0)=3" % HOK, 3, "count(%s,#2,\"eq\",1)=2" % HOK)

t_satup = tp("Link {#GW.DESCR} upload saturated ({#GW.NAME})",
    "{$WANQ.BW.UP.MBPS%s}>0 and avg(%s,10m)>{$WANQ.BW.UP.MBPS%s}*10000*{$WANQ.BW.UTIL.MAX}" % (C, OUT, C), 3,
    "avg(%s,10m)<{$WANQ.BW.UP.MBPS%s}*10000*({$WANQ.BW.UTIL.MAX}-10)" % (OUT, C), "Average upload 10 min: {ITEM.VALUE1}",
    "Upload above the configured share of the contracted upload. A full upload slows down everything, including browsing.")

for t in (t_flap, t_lossc, t_rtt, t_jit, t_slow, t_sat, t_satup, t_https):
    api("triggerprototype.update", {"triggerid": t, "dependencies": [{"triggerid": t_down}]})
api("triggerprototype.update", {"triggerid": t_lossw, "dependencies": [{"triggerid": t_down}, {"triggerid": t_lossc}]})

def tr(desc, expr, prio, rec=None, opdata=""):
    p = {"description": desc, "expression": expr, "priority": str(prio), "opdata": opdata}
    if rec: p.update({"recovery_mode": "1", "recovery_expression": rec})
    return api("trigger.create", p)["triggerids"][0]

t_nod = tr("pfSense: WAN quality collection has no data", "nodata(%s,5m)=1" % k("wanq.gw.raw"), 2)
DOK = k("wanq.dns.success"); DT = k("wanq.dns.time")
t_dnsf = tr("pfSense DNS failing ({$WANQ.DNS.DOMAIN})", "count(%s,#3,\"eq\",0)=3" % DOK, 3,
            "count(%s,#2,\"eq\",1)=2" % DOK)
t_dnsl = tr("pfSense DNS slow ({$WANQ.DNS.DOMAIN})", "avg(%s,5m)>{$WANQ.DNS.WARN} and count(%s,5m)>=4" % (DT, DT), 2,
            "avg(%s,5m)<{$WANQ.DNS.WARN}*0.6" % DT, "Average time: {ITEM.VALUE1}")
api("trigger.update", {"triggerid": t_dnsl, "dependencies": [{"triggerid": t_dnsf}]})

print("OK templateid", tid)
