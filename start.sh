#!/bin/sh
mkdir -p /app/data

# 1. Самовосстанавливающийся фоновый планировщик рассылки (worker.php)
(
  while true; do
    php /app/worker.php &
    WPID=$!
    echo "$WPID" > /tmp/worker.pid
    wait "$WPID"
    echo "[WATCHDOG] worker.php exited, restarting in 3s..." >&2
    sleep 3
  done
) &

# 2. Healthcheck-сторож
(
  sleep 10
  HTTP_FAILS=0
  while true; do
    sleep 25
    if php -r '$c=@stream_context_create(["http"=>["timeout"=>4]]); $r=@file_get_contents("http://127.0.0.1:8080/health",false,$c); exit(trim((string)$r)==="ok"?0:1);'; then
      HTTP_FAILS=0
    else
      HTTP_FAILS=$((HTTP_FAILS + 1))
      if [ "$HTTP_FAILS" -ge 2 ]; then
        echo "[WATCHDOG] Restarting php -S..." >&2
        [ -f /tmp/http.pid ] && kill -9 "$(cat /tmp/http.pid)" 2>/dev/null || true
        pkill -9 -f "php -S 0.0.0.0:8080" 2>/dev/null || true
        HTTP_FAILS=0
      fi
    fi
  done
) &

# 3. Веб-сервер Callback API
while true; do
  php -S 0.0.0.0:8080 /app/bot.php &
  HPID=$!
  echo "$HPID" > /tmp/http.pid
  wait "$HPID"
  echo "[WATCHDOG] php -S exited, restarting in 1s..." >&2
  sleep 1
done
