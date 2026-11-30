#!/usr/bin/env bash
# v2 port: tests/api_smoke.sh (clean URLs)
# Dev server: php -S 127.0.0.1:8000 -t public public/router.php
# Usage: BASE_URL=http://127.0.0.1:8000 bash tests/api_smoke.sh
set -euo pipefail

BASE_URL="${BASE_URL:-http://127.0.0.1:8000}"

echo "Running API smoke on ${BASE_URL}"

code=$(curl -s -o /dev/null -w "%{http_code}" "${BASE_URL}/api/push")
if [[ "${code}" != "405" ]]; then
  echo "Expected 405 on GET /api/push, got ${code}"
  exit 1
fi

code=$(curl -s -o /dev/null -w "%{http_code}" -X POST -H "Content-Type: application/json" -d '{}' "${BASE_URL}/api/push")
if [[ "${code}" != "403" ]]; then
  echo "Expected 403 on POST /api/push without token, got ${code}"
  exit 1
fi

code=$(curl -s -o /dev/null -w "%{http_code}" "${BASE_URL}/api/status")
if [[ "${code}" != "200" ]]; then
  echo "Expected 200 on GET /api/status, got ${code}"
  exit 1
fi

health_code=$(curl -s -o /dev/null -w "%{http_code}" "${BASE_URL}/api/health")
if [[ "${health_code}" != "200" && "${health_code}" != "503" ]]; then
  echo "Expected 200/503 on GET /api/health, got ${health_code}"
  exit 1
fi

if [[ -n "${TEST_PUSH_TOKEN:-}" ]]; then
  payload='{
    "server_id": '"${TEST_SERVER_ID:-1}"',
    "uptime": 123,
    "ram_total": 1024,
    "ram_used": 512,
    "hdd_total": 2048,
    "hdd_used": 1024,
    "cpu_load": 0.5,
    "network": {"in_bps": 1000, "out_bps": 2000},
    "mail": {"mta": "none", "queue_total": 0},
    "services": [
      {"group":"webserver","service_key":"nginx","unit_name":"nginx","status":"up","source":"systemctl"},
      {"group":"ssh","service_key":"sshd","unit_name":"sshd","status":"down","source":"service"}
    ]
  }'
  code=$(curl -s -o /dev/null -w "%{http_code}" -X POST \
    -H "Content-Type: application/json" \
    -H "X-Server-Token: ${TEST_PUSH_TOKEN}" \
    -d "${payload}" \
    "${BASE_URL}/api/push")
  if [[ "${code}" != "400" ]]; then
    echo "Expected 400 on unsigned POST /api/push (agent_push_signature_required=1 by default), got ${code}"
    exit 1
  fi

  if [[ "${TEST_SIGNED_PUSH:-0}" == "1" ]]; then
    if ! command -v openssl >/dev/null 2>&1; then
      echo "Skipping signed push smoke: openssl not found"
    else
      ts=$(date +%s)
      sig=$(printf '%s.%s' "${ts}" "${payload}" | openssl dgst -sha256 -hmac "${TEST_PUSH_TOKEN}" | awk '{print $2}')
      code=$(curl -s -o /dev/null -w "%{http_code}" -X POST \
        -H "Content-Type: application/json" \
        -H "X-Server-Token: ${TEST_PUSH_TOKEN}" \
        -H "X-Server-Timestamp: ${ts}" \
        -H "X-Server-Signature: ${sig}" \
        -d "${payload}" \
        "${BASE_URL}/api/push")
      if [[ "${code}" != "200" ]]; then
        echo "Expected 200 on signed POST /api/push, got ${code}"
        exit 1
      fi

      bad_sig="0000000000000000000000000000000000000000000000000000000000000000"
      bad_code=$(curl -s -o /dev/null -w "%{http_code}" -X POST \
        -H "Content-Type: application/json" \
        -H "X-Server-Token: ${TEST_PUSH_TOKEN}" \
        -H "X-Server-Timestamp: ${ts}" \
        -H "X-Server-Signature: ${bad_sig}" \
        -d "${payload}" \
        "${BASE_URL}/api/push")
      if [[ "${bad_code}" != "403" && "${bad_code}" != "400" ]]; then
        echo "Expected 403/400 on invalid signed POST /api/push, got ${bad_code}"
        exit 1
      fi
    fi
  fi
fi

# --- P1-7: anonymous /api/status must hide host and inactive servers -------
# Enable with TEST_STATUS_INACTIVE_ID=<id of an inactive server>.
# Logged-in cases additionally need TEST_ADMIN_USERNAME and TEST_ADMIN_PASSWORD.
if [[ -n "${TEST_STATUS_INACTIVE_ID:-}" ]]; then
  anon_inactive_code=$(curl -s -o /dev/null -w "%{http_code}" \
    "${BASE_URL}/api/status?id=${TEST_STATUS_INACTIVE_ID}")
  if [[ "${anon_inactive_code}" != "404" ]]; then
    echo "Expected 404 on anonymous GET /api/status?id=<inactive>, got ${anon_inactive_code}"
    exit 1
  fi

  anon_include_inactive=$(curl -s "${BASE_URL}/api/status?include_inactive=1")
  if ! command -v php >/dev/null 2>&1; then
    echo "Skipping anonymous include_inactive check: php not found"
  elif ! printf '%s' "${anon_include_inactive}" | TEST_STATUS_INACTIVE_ID="${TEST_STATUS_INACTIVE_ID}" php -r '
      $rows = json_decode(stream_get_contents(STDIN), true);
      $target = (int) getenv("TEST_STATUS_INACTIVE_ID");
      if (!is_array($rows)) { exit(1); }
      foreach ($rows as $row) {
          if (!is_array($row)) { exit(1); }
          if (array_key_exists("host", $row)) { exit(2); }
          if ((int) ($row["id"] ?? 0) === $target) { exit(3); }
          if ((int) ($row["active"] ?? 1) !== 1) { exit(4); }
      }
      exit(0);
    '; then
    echo "Anonymous GET /api/status?include_inactive=1 must not expose inactive servers or host"
    exit 1
  fi

  if [[ -n "${TEST_ADMIN_USERNAME:-}" && -n "${TEST_ADMIN_PASSWORD:-}" ]]; then
    cookies=$(mktemp)
    trap 'rm -f "${cookies}"' EXIT
    csrf=$(curl -s -c "${cookies}" "${BASE_URL}/login" \
      | sed -n 's/.*name="_csrf_token" value="\([^"]*\)".*/\1/p' | head -n 1)
    login_code=$(curl -s -o /dev/null -w "%{http_code}" -b "${cookies}" -c "${cookies}" \
      -X POST \
      -H "Content-Type: application/x-www-form-urlencoded" \
      --data-urlencode "username=${TEST_ADMIN_USERNAME}" \
      --data-urlencode "password=${TEST_ADMIN_PASSWORD}" \
      --data-urlencode "_csrf_token=${csrf}" \
      "${BASE_URL}/login")
    if [[ "${login_code}" != "302" && "${login_code}" != "303" ]]; then
      echo "Admin login failed (got ${login_code}); skipping logged-in status checks"
    else
      auth_inactive_code=$(curl -s -o /dev/null -w "%{http_code}" -b "${cookies}" \
        "${BASE_URL}/api/status?id=${TEST_STATUS_INACTIVE_ID}")
      if [[ "${auth_inactive_code}" != "200" ]]; then
        echo "Expected 200 on admin GET /api/status?id=<inactive>, got ${auth_inactive_code}"
        exit 1
      fi

      if ! curl -s -b "${cookies}" "${BASE_URL}/api/status" | php -r '
          $rows = json_decode(stream_get_contents(STDIN), true);
          if (!is_array($rows)) { exit(1); }
          foreach ($rows as $row) {
              if (!is_array($row) || !array_key_exists("host", $row)) { exit(2); }
          }
          exit(0);
        '; then
        echo "Expected host in every admin GET /api/status row"
        exit 1
      fi

      if ! curl -s -b "${cookies}" "${BASE_URL}/api/status?include_inactive=1" | TEST_STATUS_INACTIVE_ID="${TEST_STATUS_INACTIVE_ID}" php -r '
          $rows = json_decode(stream_get_contents(STDIN), true);
          $target = (int) getenv("TEST_STATUS_INACTIVE_ID");
          if (!is_array($rows)) { exit(1); }
          foreach ($rows as $row) {
              if (is_array($row) && (int) ($row["id"] ?? 0) === $target) { exit(0); }
          }
          exit(2);
        '; then
        echo "Expected inactive server ${TEST_STATUS_INACTIVE_ID} in admin GET /api/status?include_inactive=1"
        exit 1
      fi
    fi
  fi
fi

echo "api_smoke passed"