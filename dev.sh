#!/usr/bin/env bash
set -Eeuo pipefail

ROOT_DIR="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd)"
API_DIR="$ROOT_DIR/apps/api"
WEB_DIR="$ROOT_DIR/apps/web"
PHP_BIN="${PHP_BIN:-php}"
NVM_SCRIPT="${NVM_DIR:-$HOME/.nvm}/nvm.sh"
WEB_NODE_VERSION="$(<"$WEB_DIR/.nvmrc")"

if ! command -v "$PHP_BIN" >/dev/null 2>&1; then
  echo "PHP не найден по команде '$PHP_BIN'. Установите PHP или задайте PHP_BIN и повторите запуск." >&2
  exit 1
fi

php_version="$("$PHP_BIN" -r 'echo PHP_VERSION;')"
if ! "$PHP_BIN" -r 'exit(version_compare(PHP_VERSION, "8.4.1", ">=") ? 0 : 1);'; then
  echo "Для API нужен PHP 8.4.1 или новее; '$PHP_BIN' сообщает версию $php_version. Задайте PHP_BIN для подходящего бинарника." >&2
  exit 1
fi

if ! command -v curl >/dev/null 2>&1; then
  echo "curl не найден. Установите curl, чтобы скрипт мог проверить запуск API и web." >&2
  exit 1
fi

if [[ ! -f "$API_DIR/vendor/autoload.php" ]]; then
  echo "Не найдены зависимости API: $API_DIR/vendor. Сначала выполните composer install." >&2
  exit 1
fi

if [[ ! -x "$WEB_DIR/node_modules/.bin/nuxt" ]]; then
  echo "Не найдены зависимости web: $WEB_DIR/node_modules. Сначала выполните npm install." >&2
  exit 1
fi

if [[ -s "$NVM_SCRIPT" ]]; then
  # Load nvm for this script even when the caller's shell has not loaded it.
  # shellcheck disable=SC1090
  source "$NVM_SCRIPT"
  if ! nvm use "$WEB_NODE_VERSION" >/dev/null; then
    echo "Требуемый Node.js $WEB_NODE_VERSION не установлен для nvm. Выполните: nvm install $WEB_NODE_VERSION" >&2
    exit 1
  fi
fi

if ! command -v node >/dev/null 2>&1; then
  echo "Node.js не найден. Установите Node.js $WEB_NODE_VERSION или другой поддерживаемый релиз." >&2
  exit 1
fi

if ! node -e 'const [major, minor, patch] = process.versions.node.split(".").map(Number); const supported = (major === 22 && (minor > 22 || (minor === 22 && patch >= 3))) || (major === 24 && minor >= 15) || major >= 26; process.exit(supported ? 0 : 1)'; then
  echo "Node.js $(node --version) не поддерживается установленной версией Nuxt. Используйте Node.js $WEB_NODE_VERSION (apps/web/.nvmrc)." >&2
  exit 1
fi

api_pid=''
web_pid=''
api_reused=false
web_reused=false

stop_servers() {
  trap - INT TERM HUP EXIT
  if [[ -n "$api_pid" ]]; then kill "$api_pid" 2>/dev/null || true; fi
  if [[ -n "$web_pid" ]]; then kill "$web_pid" 2>/dev/null || true; fi
  if [[ -n "$api_pid" ]]; then wait "$api_pid" 2>/dev/null || true; fi
  if [[ -n "$web_pid" ]]; then wait "$web_pid" 2>/dev/null || true; fi
}

trap stop_servers EXIT
trap 'exit 130' INT TERM
trap 'exit 129' HUP

port_available() {
  local port="$1"
  "$PHP_BIN" -r '
    $socket = @stream_socket_server("tcp://127.0.0.1:".$argv[1], $errno, $error);
    if ($socket !== false) { fclose($socket); exit(0); }
    if ($errno === 98 || $errno === 10048 || stripos($error, "address already in use") !== false) exit(1);
    fwrite(STDERR, "Не удалось проверить TCP-порт ".$argv[1].": ".$error." (код ".$errno.").\n");
    exit(2);
  ' "$port"
}

wait_for_existing_http() {
  local service_name="$1"
  local url="$2"
  local max_attempts="${3:-15}"

  for ((attempt = 1; attempt <= max_attempts; attempt++)); do
    if curl --noproxy '*' --fail --silent --output /dev/null --connect-timeout 1 --max-time 2 "$url"; then
      return 0
    fi
    sleep 1
  done

  echo "Порт занят, но $service_name не ответил по адресу $url." >&2
  return 1
}

wait_for_http() {
  local service_name="$1"
  local url="$2"
  local process_id="$3"
  local max_attempts="${4:-45}"

  for ((attempt = 1; attempt <= max_attempts; attempt++)); do
    if ! kill -0 "$process_id" 2>/dev/null; then
      echo "$service_name завершился до готовности. Проверьте сообщение об ошибке выше." >&2
      return 1
    fi
    if curl --noproxy '*' --fail --silent --output /dev/null --connect-timeout 1 --max-time 2 "$url"; then
      return 0
    fi
    sleep 1
  done

  echo "$service_name не ответил за $max_attempts проверок. Проверьте сообщение об ошибке выше." >&2
  return 1
}

if port_available 8000; then
  :
else
  port_status=$?
  if [[ "$port_status" -ne 1 ]]; then
    echo "Не удалось определить, свободен ли порт API 8000. Проверьте права на TCP-сокеты и повторите запуск в обычной оболочке." >&2
    exit 1
  fi
  if wait_for_existing_http "API" "http://127.0.0.1:8000/api/v1/health/ready"; then
    api_reused=true
    echo "API уже запущен и готов: http://localhost:8000"
  else
    echo "Освободите порт 8000 или проверьте уже запущенный API." >&2
    exit 1
  fi
fi

if port_available 3000; then
  :
else
  port_status=$?
  if [[ "$port_status" -ne 1 ]]; then
    echo "Не удалось определить, свободен ли порт web 3000. Проверьте права на TCP-сокеты и повторите запуск в обычной оболочке." >&2
    exit 1
  fi
  if wait_for_existing_http "Web" "http://127.0.0.1:3000/health/ready"; then
    web_reused=true
    echo "Web уже запущен и готов: http://localhost:3000"
  else
    echo "Освободите порт 3000 или проверьте уже запущенный Nuxt." >&2
    exit 1
  fi
fi

if [[ "$api_reused" == false ]]; then
  (
    cd "$API_DIR"
    exec "$PHP_BIN" artisan serve --host=127.0.0.1 --port=8000
  ) &
  api_pid=$!
fi

if [[ "$web_reused" == false ]]; then
  (
    cd "$WEB_DIR"
    # Nuxt SSR only calls this app's Laravel API. Inherit neither a possibly
    # unavailable system proxy nor Node's experimental proxy dispatcher.
    unset HTTP_PROXY HTTPS_PROXY ALL_PROXY http_proxy https_proxy all_proxy
    exec npm run dev -- --host 127.0.0.1 --port 3000
  ) &
  web_pid=$!
fi

if [[ -n "$api_pid" ]] && ! wait_for_http "API и БД" "http://127.0.0.1:8000/api/v1/health/ready" "$api_pid" 15; then
  echo "Проверка конфигурации API:" >&2
  echo "Если Database connection не проходит, запустите MySQL/MariaDB и проверьте DB_* в apps/api/.env." >&2
  (cd "$API_DIR" && "$PHP_BIN" artisan runtime:preflight) || true
  stop_servers
  exit 1
fi

if [[ -n "$web_pid" ]] && ! wait_for_http "Web" "http://127.0.0.1:3000/health/ready" "$web_pid"; then
  stop_servers
  exit 1
fi

echo "API готов: http://localhost:8000"
echo "Web готов: http://localhost:3000"
if [[ -z "$api_pid" && -z "$web_pid" ]]; then
  trap - EXIT
  exit 0
fi
echo "Для остановки серверов, запущенных этим скриптом, нажмите Ctrl+C."
if [[ "$api_reused" == true || "$web_reused" == true ]]; then
  echo "Сервисы, работавшие до запуска скрипта, продолжат работу."
fi

set +e
server_pids=()
[[ -n "$api_pid" ]] && server_pids+=("$api_pid")
[[ -n "$web_pid" ]] && server_pids+=("$web_pid")
wait -n "${server_pids[@]}"
server_status=$?
set -e
stop_servers
exit "$server_status"
