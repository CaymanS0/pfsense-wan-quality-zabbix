"""Minimal Zabbix API helper used by build_template.py.

Configuration (environment variables):
  ZABBIX_URL    API endpoint (default: http://localhost/zabbix/api_jsonrpc.php)
  ZABBIX_TOKEN  API token; if unset, the token is read from ~/.zbx_token
"""
import json
import os
import urllib.request

URL = os.environ.get("ZABBIX_URL", "http://localhost/zabbix/api_jsonrpc.php")


def _token():
    tok = os.environ.get("ZABBIX_TOKEN")
    if tok:
        return tok.strip()
    with open(os.path.expanduser("~/.zbx_token")) as f:
        return f.read().strip()


def api(method, params):
    body = json.dumps({"jsonrpc": "2.0", "method": method, "params": params, "id": 1}).encode()
    req = urllib.request.Request(URL, body, {"Content-Type": "application/json-rpc",
                                             "Authorization": "Bearer " + _token()})
    with urllib.request.urlopen(req, timeout=120) as r:
        data = json.load(r)
    if "error" in data:
        raise SystemExit(json.dumps(data["error"]))
    return data["result"]


if __name__ == "__main__":
    import sys
    print(json.dumps(api(sys.argv[1], json.loads(sys.argv[2])), indent=1, ensure_ascii=False))
