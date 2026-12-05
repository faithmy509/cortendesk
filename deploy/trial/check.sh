#!/usr/bin/env bash
set -euo pipefail

IP="${1:?Usage: bash check.sh <SERVER_PUBLIC_IP>}"

echo -n "live:  "
curl -fsS "http://${IP}:8080/health/live" >/dev/null && echo OK
echo -n "ready: "
curl -fsS "http://${IP}:8080/health/ready" >/dev/null && echo OK
