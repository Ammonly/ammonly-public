#!/usr/bin/env bash
# ==============================================================================
#  Ammonly Unified Console Installer — Linux / POSIX Bootstrapper
#  For full copyright and license information, please see the LICENSE.md file.
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

ARGS=("$@")
if [ ${#ARGS[@]} -eq 0 ]; then
    if [ -t 0 ] && [ -z "${CI:-}" ] && [ "${DEBIAN_FRONTEND:-}" != "noninteractive" ]; then
        ARGS=("--wizard")
    else
        echo "[ERROR] Non-interactive execution requires --config=<file.json> or --default --email=... --pass=..." >&2
        exit 1
    fi
fi

FORWARD_ARGS=()
EXTERNAL_MOUNTS=()
SECRETS_ENV_ARGS=()

register_external_file_mount() {
    local raw_path="$1"
    if [ -z "$raw_path" ] || [ ! -e "$raw_path" ]; then
        return 0
    fi
    local abs_path
    abs_path="$(cd "$(dirname "$raw_path")" && pwd)/$(basename "$raw_path")"
    case "$abs_path" in
        "$SCRIPT_DIR"/*) ;;
        *) EXTERNAL_MOUNTS+=("-v" "$abs_path:$abs_path:ro") ;;
    esac
}

for arg in "${ARGS[@]}"; do
    if [ "$arg" = "-y" ] || [ "$arg" = "--yes" ]; then
        continue
    fi
    case "$arg" in
        --config=*)
            register_external_file_mount "${arg#--config=}"
            ;;
        --secrets=*)
            sec_file="${arg#--secrets=}"
            register_external_file_mount "$sec_file"
            if [ -f "$sec_file" ]; then
                SECRETS_ENV_ARGS+=("--env-file" "$sec_file")
            fi
            ;;
    esac
    FORWARD_ARGS+=("$arg")
done

has_valid_host_php() {
    if ! command -v php >/dev/null 2>&1; then
        return 1
    fi
    local ver_id
    ver_id="$(php -r 'echo PHP_VERSION_ID;' 2>/dev/null || echo 0)"
    [ "$ver_id" -ge 80400 ]
}

ensure_composer_vendor() {
    if [ -f "$SCRIPT_DIR/vendor/autoload.php" ]; then
        return 0
    fi
    if command -v composer >/dev/null 2>&1; then
        echo "[INFO] Installing Composer dependencies..."
        composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist
        return 0
    fi
    if command -v docker >/dev/null 2>&1; then
        echo "[INFO] Hydrating vendor/ via Composer container..."
        docker run --rm -v "$SCRIPT_DIR:/app" -w /app composer:2.11 \
            install --no-dev --ignore-platform-req=php+ --optimize-autoloader --no-interaction --prefer-dist
        return 0
    fi
    echo "[ERROR] vendor/autoload.php is missing and neither Composer nor Docker is installed." >&2
    exit 1
}

ensure_docker_for_clean_host() {
    if command -v docker >/dev/null 2>&1; then
        return 0
    fi
    if [ "$(id -u)" -eq 0 ] && command -v apt-get >/dev/null 2>&1; then
        echo "[INFO] Clean host detected without PHP 8.4+ or Docker. Installing Docker Engine..."
        apt-get update -qq
        apt-get install -y -qq docker.io docker-compose-v2 openssh-client sshpass tar openssl
        systemctl enable --now docker >/dev/null 2>&1 || true
        return 0
    fi
    echo "[ERROR] Neither PHP 8.4+ CLI nor Docker Engine was found on this host." >&2
    echo "        Run './install.sh' as root on Ubuntu/Debian to bootstrap Docker automatically," >&2
    echo "        or install Docker Engine / PHP 8.4+ CLI first." >&2
    exit 1
}

if has_valid_host_php; then
    ensure_composer_vendor
    exec php "$SCRIPT_DIR/bin/install" "${FORWARD_ARGS[@]}"
fi

ensure_docker_for_clean_host
ensure_composer_vendor

TTY_FLAGS=("-i")
if [ -t 0 ] && [ -t 1 ]; then
    TTY_FLAGS+=("-t")
fi

PASSTHROUGH_ENV=()
while IFS='=' read -r env_key _; do
    case "$env_key" in
        AMMONLY_*|*_PASS|*_PASSWORD|*_SECRET|*_TOKEN)
            PASSTHROUGH_ENV+=("-e" "$env_key")
            ;;
    esac
done < <(env)

if [ -d /etc/letsencrypt ]; then
    EXTERNAL_MOUNTS+=("-v" "/etc/letsencrypt:/etc/letsencrypt:ro")
fi

echo "[INFO] Executing Ammonly Console Installer inside isolated PHP 8.6 container..."
docker build --pull --target installer -t ammonly/installer-cli:local "$SCRIPT_DIR" >/dev/null
exec docker run --rm "${TTY_FLAGS[@]}" \
    --user root \
    --network host \
    -v "$SCRIPT_DIR:$SCRIPT_DIR" \
    -v /var/run/docker.sock:/var/run/docker.sock \
    "${EXTERNAL_MOUNTS[@]}" \
    "${SECRETS_ENV_ARGS[@]}" \
    "${PASSTHROUGH_ENV[@]}" \
    -w "$SCRIPT_DIR" \
    ammonly/installer-cli:local \
    php "$SCRIPT_DIR/bin/install" "${FORWARD_ARGS[@]}"
