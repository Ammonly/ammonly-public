#!/usr/bin/env bash
# ==============================================================================
#  Ammonly Unified Console Installer — Linux / POSIX Bootstrapper
#  For full copyright and license information, please see the LICENSE.md file.
# ==============================================================================

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$SCRIPT_DIR"

ARGS=("$@")
WAS_PRE_INSTALLED=0
if [ -f "$SCRIPT_DIR/config/settings/installed.php" ] || [ -f "$SCRIPT_DIR/storage/installed.lock" ]; then
    WAS_PRE_INSTALLED=1
fi
if [ ${#ARGS[@]} -eq 0 ]; then
    if [ -t 0 ] && [ -z "${CI:-}" ] && [ "${DEBIAN_FRONTEND:-}" != "noninteractive" ]; then
        if [ "$WAS_PRE_INSTALLED" -eq 1 ]; then
            ARGS=()
        else
            ARGS=("--wizard")
        fi
    else
        echo "[ERROR] Non-interactive execution requires --config=<file.json>," \
            "--package=<release.zip>, or --default --email=... --pass-stdin" >&2
        exit 1
    fi
fi

FORWARD_ARGS=()
EXTERNAL_MOUNTS=()
SECRETS_ENV_ARGS=()
HOTFIX_TARGET=""
HOTFIX_TIER=""
SKIP_DOCKER_REFRESH=0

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

register_config_referenced_mounts() {
    local cfg_file="$1"
    if [ -z "$cfg_file" ] || [ ! -f "$cfg_file" ]; then
        return 0
    fi
    local ref_path
    local path_keys="cert_path|key_path|ssh_key_path|known_hosts_path|ssh_known_hosts_path"
    while IFS= read -r ref_path; do
        [ -n "$ref_path" ] && register_external_file_mount "$ref_path"
    done < <(
        grep -oE "\"($path_keys)\"[[:space:]]*:[[:space:]]*\"[^\"]+\"" "$cfg_file" 2>/dev/null \
            | sed -E 's/^"[^"]+"[[:space:]]*:[[:space:]]*"([^"]+)"$/\1/' || true
    )
}

idx=0
while [ "$idx" -lt "${#ARGS[@]}" ]; do
    arg="${ARGS[$idx]}"
    idx=$((idx + 1))
    if [ "$arg" = "-y" ] || [ "$arg" = "--yes" ]; then
        continue
    fi
    case "$arg" in
        --hotfix=*)
            HOTFIX_TARGET="${arg#--hotfix=}"
            register_external_file_mount "$HOTFIX_TARGET"
            continue
            ;;
        --hotfix)
            if [ "$idx" -lt "${#ARGS[@]}" ]; then
                HOTFIX_TARGET="${ARGS[$idx]}"
                idx=$((idx + 1))
                register_external_file_mount "$HOTFIX_TARGET"
            fi
            continue
            ;;
        --tier=*)
            HOTFIX_TIER="${arg#--tier=}"
            ;;
        --config=*)
            cfg_file="${arg#--config=}"
            register_external_file_mount "$cfg_file"
            register_config_referenced_mounts "$cfg_file"
            ;;
        --package=*)
            pkg_file="${arg#--package=}"
            register_external_file_mount "$pkg_file"
            register_external_file_mount "${pkg_file}.sig"
            ;;
        *.zip)
            register_external_file_mount "$arg"
            register_external_file_mount "${arg}.sig"
            ;;
        --secrets=*)
            sec_file="${arg#--secrets=}"
            register_external_file_mount "$sec_file"
            if [ -f "$sec_file" ]; then
                SECRETS_ENV_ARGS+=("--env-file" "$sec_file")
            fi
            ;;
        --status|--check|--dry-run|--help|-h|--join-token|--join-token=*|--version|-V)
            SKIP_DOCKER_REFRESH=1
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
    [ "$ver_id" -ge 80600 ]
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
        echo "[INFO] Clean host detected without PHP 8.6+ or Docker. Installing Docker Engine..."
        apt-get update -qq
        apt-get install -y -qq docker.io docker-compose-v2 openssh-client sshpass tar openssl
        systemctl enable --now docker >/dev/null 2>&1 || true
        return 0
    fi
    echo "[ERROR] Neither PHP 8.6+ CLI nor Docker Engine was found on this host." >&2
    echo "        Run './install.sh' as root on Ubuntu/Debian to bootstrap Docker automatically," >&2
    echo "        or install Docker Engine / PHP 8.6+ CLI first." >&2
    exit 1
}

discover_installed_tiers() {
    local manifest dir slug
    for manifest in "$SCRIPT_DIR"/profiles/*/install.php "$SCRIPT_DIR"/extensions/*/tiers/*/install.php; do
        [ -f "$manifest" ] || continue
        dir="$(dirname "$manifest")"
        slug="$(basename "$dir")"
        case "$slug" in
            [a-z]* ) echo "$slug" ;;
        esac
    done
}

is_valid_hotfix_tier() {
    local candidate="$1"
    [ "$candidate" = "all" ] && return 0
    case "$candidate" in
        *[!a-z0-9_-]*|""|[0-9_-]*) return 1 ;;
    esac
    local known
    for known in $(discover_installed_tiers); do
        [ "$known" = "$candidate" ] && return 0
    done
    return 1
}

discover_compose_tiers() {
    if [ -f "$SCRIPT_DIR/docker-compose.generated.yml" ]; then
        grep -oE '^  app_[a-z][a-z0-9_-]*:' "$SCRIPT_DIR/docker-compose.generated.yml" 2>/dev/null \
            | sed -E 's/^  app_([a-z][a-z0-9_-]*):$/\1/' || true
        return 0
    fi
    discover_installed_tiers
}

resolve_default_hotfix_tier() {
    local t first=""
    for t in $(discover_compose_tiers); do
        [ "$t" = "panel" ] && { echo "panel"; return 0; }
        [ -z "$first" ] && first="$t"
    done
    [ -n "$first" ] && { echo "$first"; return 0; }
    for t in $(discover_installed_tiers); do
        [ "$t" = "panel" ] && { echo "panel"; return 0; }
        [ -z "$first" ] && first="$t"
    done
    echo "${first:-panel}"
}

refresh_docker_tier_after_hotfix() {
    local tier="$1"
    if [ ! -f "$SCRIPT_DIR/docker-compose.generated.yml" ] || ! command -v docker >/dev/null 2>&1; then
        return 0
    fi
    if [ "$tier" = "all" ]; then
        for t in $(discover_compose_tiers); do
            echo "[INFO] Rebuilding read-only container app_${t}..."
            docker compose --env-file "$SCRIPT_DIR/.env.docker" -f "$SCRIPT_DIR/docker-compose.generated.yml" \
                up -d --build "app_${t}" || true
        done
        docker compose --env-file "$SCRIPT_DIR/.env.docker" -f "$SCRIPT_DIR/docker-compose.generated.yml" \
            up -d ingress gotenberg >/dev/null 2>&1 || true
    else
        echo "[INFO] Rebuilding read-only container app_${tier} and reloading Nginx ingress..."
        docker compose --env-file "$SCRIPT_DIR/.env.docker" -f "$SCRIPT_DIR/docker-compose.generated.yml" \
            up -d --build "app_${tier}"
    fi
    docker exec ammonly_ingress nginx -s reload >/dev/null 2>&1 || true
    docker image prune -f >/dev/null 2>&1 || true
    docker builder prune -f --filter "until=168h" >/dev/null 2>&1 || true
}

if [ -n "$HOTFIX_TARGET" ]; then
    if [ -z "$HOTFIX_TIER" ]; then
        HOTFIX_TIER="$(resolve_default_hotfix_tier)"
    fi
    if ! is_valid_hotfix_tier "$HOTFIX_TIER"; then
        echo "[ERROR] Invalid --tier='$HOTFIX_TIER' (expected an installed tier slug or 'all')." >&2
        exit 1
    fi
    ensure_composer_vendor
    HF_CONTAINER_TARGET="$HOTFIX_TARGET"
    HF_FILE_MOUNT=()
    if [ -f "$HOTFIX_TARGET" ]; then
        ABS_HF="$(cd "$(dirname "$HOTFIX_TARGET")" && pwd)/$(basename "$HOTFIX_TARGET")"
        HF_FILE_MOUNT=("-v" "$ABS_HF:/tmp/ammonly_hotfix.zip:ro")
        HF_CONTAINER_TARGET="/tmp/ammonly_hotfix.zip"
    fi
    if [ -f "$SCRIPT_DIR/docker-compose.generated.yml" ] \
        && [ -f "$SCRIPT_DIR/.env.docker" ] \
        && command -v docker >/dev/null 2>&1; then
        HF_RUN_TIER="$HOTFIX_TIER"
        if [ "$HF_RUN_TIER" = "all" ]; then
            HF_RUN_TIER="$(resolve_default_hotfix_tier)"
        fi
        HF_CODE_MOUNTS=()
        for d in bin config extensions licenses profiles public resources runtime src vendor; do
            if [ -d "$SCRIPT_DIR/$d" ]; then
                HF_CODE_MOUNTS+=("-v" "$SCRIPT_DIR/$d:/var/www/html/$d")
            fi
        done
        HF_VOL_MOUNTS=(
            "-v" "ammonly_vol_${HF_RUN_TIER}_storage:/var/www/html/storage"
            "-v" "ammonly_vol_${HF_RUN_TIER}_cluster:/var/www/html/storage/cluster"
            "-v" "ammonly_vol_${HF_RUN_TIER}_settings:/var/www/html/config/settings"
        )
        HF_LOCK_ENV=()
        if grep -q "ammonly_vol_maintenance_lock" "$SCRIPT_DIR/docker-compose.generated.yml"; then
            HF_VOL_MOUNTS+=("-v" "ammonly_vol_maintenance_lock:/var/www/html/storage/maintenance-lock")
            HF_LOCK_ENV+=("-e" "AMMONLY_MAINTENANCE_LOCK_DIR=/var/www/html/storage/maintenance-lock")
        fi
        HF_TRAP='chown -R www-data:www-data /var/www/html/storage/updates'
        HF_TRAP="$HF_TRAP /var/www/html/storage/backups /var/www/html/storage/maintenance-lock 2>/dev/null || true"
        docker compose --env-file "$SCRIPT_DIR/.env.docker" -f "$SCRIPT_DIR/docker-compose.generated.yml" \
            run --rm --user root \
            "${HF_CODE_MOUNTS[@]}" \
            "${HF_VOL_MOUNTS[@]}" \
            "${HF_LOCK_ENV[@]}" \
            "${HF_FILE_MOUNT[@]}" \
            "${EXTERNAL_MOUNTS[@]}" \
            -w /var/www/html "app_${HF_RUN_TIER}" \
            sh -c "trap '$HF_TRAP' EXIT; php /var/www/html/bin/yii system:hotfix \"\$1\" --profile=\"\$2\" --force" \
            _ "$HF_CONTAINER_TARGET" "$HOTFIX_TIER"
        refresh_docker_tier_after_hotfix "$HOTFIX_TIER"
        exit 0
    fi
    if has_valid_host_php; then
        set +e
        php "$SCRIPT_DIR/bin/yii" system:hotfix "$HOTFIX_TARGET" --profile="$HOTFIX_TIER" --force
        HF_RC=$?
        set -e
        if [ "$(id -u)" -eq 0 ] && id -u www-data >/dev/null 2>&1; then
            for hf_dir in \
                "$SCRIPT_DIR/storage/updates" \
                "$SCRIPT_DIR/storage/backups" \
                "$SCRIPT_DIR/storage/maintenance-lock"; do
                if [ -e "$hf_dir" ]; then
                    chown -R www-data:www-data "$hf_dir" 2>/dev/null || true
                fi
            done
        fi
        if [ "$HF_RC" -ne 0 ]; then
            exit "$HF_RC"
        fi
        refresh_docker_tier_after_hotfix "$HOTFIX_TIER"
        exit 0
    fi
    ensure_docker_for_clean_host
    docker build --pull --target installer -t ammonly/installer-cli:local "$SCRIPT_DIR" >/dev/null
    docker run --rm -i \
        --user root \
        --network host \
        -v "$SCRIPT_DIR:/var/www/html" \
        "${HF_FILE_MOUNT[@]}" \
        "${EXTERNAL_MOUNTS[@]}" \
        "${SECRETS_ENV_ARGS[@]}" \
        -w /var/www/html \
        ammonly/installer-cli:local \
        php /var/www/html/bin/yii system:hotfix "$HF_CONTAINER_TARGET" --profile="$HOTFIX_TIER" --force
    refresh_docker_tier_after_hotfix "$HOTFIX_TIER"
    exit 0
fi

if has_valid_host_php; then
    ensure_composer_vendor
    set +e
    php "$SCRIPT_DIR/bin/install" "${FORWARD_ARGS[@]}"
    INSTALL_RC=$?
    set -e
    if [ "$INSTALL_RC" -eq 0 ] && [ "$WAS_PRE_INSTALLED" -eq 1 ] && [ "$SKIP_DOCKER_REFRESH" -eq 0 ]; then
        refresh_docker_tier_after_hotfix "all"
    fi
    exit "$INSTALL_RC"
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
        AMMONLY_*|SQL_PASS_*|*_PASS|*_PASSWORD|*_SECRET|*_TOKEN)
            PASSTHROUGH_ENV+=("-e" "$env_key")
            ;;
    esac
done < <(env)

if [ -d /etc/letsencrypt ]; then
    EXTERNAL_MOUNTS+=("-v" "/etc/letsencrypt:/etc/letsencrypt:ro")
fi
if [ -n "${HOME:-}" ] && [ -f "$HOME/.ssh/known_hosts" ]; then
    register_external_file_mount "$HOME/.ssh/known_hosts"
    if [ "$HOME/.ssh/known_hosts" != "/root/.ssh/known_hosts" ]; then
        EXTERNAL_MOUNTS+=("-v" "$HOME/.ssh/known_hosts:/root/.ssh/known_hosts:ro")
    fi
fi

echo "[INFO] Executing Ammonly Console Installer inside isolated PHP 8.6 container..."
docker build --pull --target installer -t ammonly/installer-cli:local "$SCRIPT_DIR" >/dev/null
set +e
docker run --rm "${TTY_FLAGS[@]}" \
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
INSTALL_RC=$?
set -e
if [ "$INSTALL_RC" -eq 0 ] && [ "$WAS_PRE_INSTALLED" -eq 1 ] && [ "$SKIP_DOCKER_REFRESH" -eq 0 ]; then
    refresh_docker_tier_after_hotfix "all"
fi
exit "$INSTALL_RC"
