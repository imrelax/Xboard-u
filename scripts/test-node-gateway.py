"""Exercise error and opt-in access logs without exposing ports or retaining raw requests."""
from pathlib import Path
import base64
import secrets
import subprocess
from urllib.parse import quote_plus

ROOT = Path(__file__).resolve().parents[1]
CHECK = r"""
set -eu
conf=/etc/caddy/Caddyfile
caddy adapt --adapter caddyfile --config "$conf" >/dev/null
caddy validate --adapter caddyfile --config "$conf" >/dev/null 2>&1
# Use the same logger for optional access logs. No upstream runs in this namespace.
sed '/@ws path/i\    log' "$conf" >/tmp/logged
caddy run --adapter caddyfile --config /tmp/logged > /tmp/out 2>/tmp/err </dev/null &
pid=$!
i=0
until nc -z 127.0.0.1 7001; do
  i=$((i+1))
  test "$i" -lt 50 || exit 2
  sleep .1
done
while IFS=" " read -r status request; do
  # Keep stdin open while Caddy responds, otherwise nc closes early and reports 499.
  { printf '%b' "$request"; sleep .25; } | nc -w 3 127.0.0.1 7001 | head -n 1 | grep -q " $status " || exit 3
done </tmp/requests
kill -TERM "$pid"
wait "$pid" || test "$?" = 143
cat /tmp/out /tmp/err
"""


def check(filename):
    token = secrets.token_hex(16) + '+/?='
    encoded = base64.urlsafe_b64encode(token.encode()).decode().rstrip('=')
    query = quote_plus(token)
    requests = []
    for path in ['/ws', '/api/v1/server/UniProxy/config', '/api/v2/server/user']:
        for count in (0, 1, 2):
            target = path + '?node_id=1' + ('' if count else '&token=' + query)
            lines = [f'GET {target} HTTP/1.1', 'Host: localhost', 'Connection: close',
                     f'X-Original-URI: /ws?token={query}', f'Referer: http://localhost/?k={encoded}']
            lines.extend(['Authorization: Bearer xbnode1.' + encoded] * count)
            # Reject duplicates at the gateway before an upstream can retain only one value.
            status = 400 if count == 2 else 502
            requests.append(f'{status} ' + r'\r\n'.join(lines + ['', '']))
    script = "cat >/tmp/requests <<'END'\n" + '\n'.join(requests) + '\nEND\n' + CHECK
    result = subprocess.run(
        ['docker', 'run', '--rm', '-i', '--log-driver', 'none', '--network', 'none',
         '--add-host', 'web:192.0.2.1', '--add-host', 'ws-server:192.0.2.2',
         '--mount', f'type=bind,src={ROOT / ".docker/caddy" / filename},dst=/etc/caddy/Caddyfile,readonly',
         '--entrypoint', 'sh', 'caddy:2-alpine', '-s'],
        input=script.encode(), capture_output=True, timeout=120, check=False,
    )
    logs = result.stdout + result.stderr
    failures = sum(line.startswith('502 ') for line in requests)
    if result.returncode or logs.count(b'http.log.error') < failures or logs.count(b'http.log.access') < len(requests):
        raise SystemExit(f'{filename}: missing upstream failures or log records (exit {result.returncode})')
    if any(value.encode() in logs for value in (token, query, encoded, 'xbnode1.', 'token=')):
        raise SystemExit(f'{filename}: credential found in log output')
    print(f'{filename}: {failures} upstream errors, {len(requests) - failures} duplicate headers rejected, no credentials in error or access logs')


if __name__ == '__main__':
    for name in ['Caddyfile', 'Caddyfile.split']:
        check(name)
