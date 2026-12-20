#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CORE_DIR="${ROOT_DIR}/ebsis-core"
PLATFORMS_DIR="${ROOT_DIR}/platforms"
DIST_DIR="${ROOT_DIR}/dist"

VERSION="0.1.0"
CHANNEL="stable"
DRY_RUN=false
BASE_URL=""
CHANGELOG_URL="https://github.com/ugurulusans/Ebsis/blob/main/CHANGELOG.md"

while [[ $# -gt 0 ]]; do
    case "$1" in
        --dry-run)
            DRY_RUN=true
            shift
            ;;
        --version)
            VERSION="${2:-}"
            if [[ -z "${VERSION}" ]]; then
                echo "Hata: --version bir deger gerektirir." >&2
                exit 1
            fi
            shift 2
            ;;
        --channel)
            CHANNEL="${2:-}"
            shift 2
            ;;
        --base-url)
            BASE_URL="${2:-}"
            shift 2
            ;;
        --changelog-url)
            CHANGELOG_URL="${2:-}"
            shift 2
            ;;
        -h|--help)
            cat <<EOF
Kullanim: bash scripts/build-packages.sh [--dry-run] [--version X.Y.Z] [--channel stable] [--base-url URL]

Secenekler:
  --dry-run             Dosya/zip olusturmadan paketleme planini ve kaynak dizinleri dogrular.
  --version X.Y.Z       Paket surum etiketini belirler (varsayilan: 0.1.0).
  --channel NAME        Manifest kanali (varsayilan: stable).
  --base-url HTTPS_URL  Manifest download_url taban adresi
                        (varsayilan: https://github.com/ugurulusans/Ebsis/releases/download/v<VERSION>).
  --changelog-url URL   Manifest changelog_url adresi.
EOF
            exit 0
            ;;
        *)
            echo "Bilinmeyen arguman: $1" >&2
            exit 1
            ;;
    esac
done

if [[ -z "${BASE_URL}" ]]; then
    BASE_URL="https://github.com/ugurulusans/Ebsis/releases/download/v${VERSION}"
fi
BASE_URL="${BASE_URL%/}"

if [[ ! -d "${CORE_DIR}/src" || ! -d "${CORE_DIR}/schemas" ]]; then
    echo "Hata: ebsis-core/src veya ebsis-core/schemas bulunamadi (${CORE_DIR})." >&2
    exit 1
fi

ARCHIVE_TOOL=""
if command -v zip >/dev/null 2>&1; then
    ARCHIVE_TOOL="zip"
elif command -v python3 >/dev/null 2>&1; then
    ARCHIVE_TOOL="python3-zipfile"
else
    if [[ "${DRY_RUN}" == "false" ]]; then
        echo "Hata: Arsiv olusturmak icin zip veya python3 gereklidir." >&2
        exit 1
    fi
    ARCHIVE_TOOL="none"
fi

echo "== EBSIS Tek-ZIP Paketleme Betigi =="
echo "Kok Dizin   : ${ROOT_DIR}"
echo "Surum       : ${VERSION}"
echo "Kanal       : ${CHANNEL}"
echo "Mod         : $([[ "${DRY_RUN}" == "true" ]] && echo "DRY-RUN" || echo "BUILD")"
echo "Arsiv Araci : ${ARCHIVE_TOOL}"
echo "Base URL    : ${BASE_URL}"
echo ""

# Format:
# target_id|package_name|min_platform_version|source_rel_path|zip_root_prefix|core_dest_rel_in_zip|archive_filename|notes
TARGETS=(
    "opencart-3x|ebsis/opencart-3x|3.0.3.8|opencart/opencart-3x|.|upload/system/library/ebsis-core/|ebsis-opencart-3x-v${VERSION}.ocmod.zip|OpenCart 3.x tek-ZIP OCMOD paketi (gomulu ebsis-core ve store_id multistore)."
    "opencart-4x|ebsis/opencart-4x|4.0.2.0|opencart/opencart-4x|.|system/library/ebsis-core/|ebsis-opencart-4x-v${VERSION}.ocmod.zip|OpenCart 4.x tek-ZIP extension paketi (install.json, Event sistemi, gomulu ebsis-core)."
    "magento2|ebsis/magento2-compliance|2.4.6|magento|.|lib/ebsis-core/|ebsis-magento2-v${VERSION}.zip|Magento 2.4.x / Adobe Commerce tek-ZIP modulu (Declarative Schema, gomulu ebsis-core)."
    "prestashop|ebsis/prestashop-compliance|8.0.0|prestashop/ebsiscompliance|ebsiscompliance|ebsiscompliance/vendor/ebsis/core/|ebsis-prestashop-v${VERSION}.zip|PrestaShop 8.x/9.x tek-ZIP modulu (ebsiscompliance/ koku, Shop multistore, gomulu ebsis-core)."
    "wordpress-woocommerce|ebsis/woocommerce-compliance|8.0.0|wordpress-woocommerce/ebsis-compliance|ebsis-compliance|ebsis-compliance/vendor/ebsis/core/|ebsis-woocommerce-v${VERSION}.zip|WordPress / WooCommerce HPOS uyumlu tek-ZIP eklentisi (ebsis-compliance/ koku, gomulu ebsis-core)."
)

create_zip() {
    local stage_dir="$1"
    local out_zip="$2"

    if [[ "${ARCHIVE_TOOL}" == "zip" ]]; then
        (cd "${stage_dir}" && zip -qr "${out_zip}" .)
    else
        python3 - "${stage_dir}" "${out_zip}" <<'PY'
import os, sys, zipfile
stage_dir, out_zip = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(out_zip, 'w', compression=zipfile.ZIP_DEFLATED) as zf:
    for root, _, files in os.walk(stage_dir):
        for fname in sorted(files):
            full = os.path.join(root, fname)
            rel = os.path.relpath(full, stage_dir).replace(os.sep, '/')
            zf.write(full, rel)
PY
    fi
}

verify_zip_entry() {
    local zip_path="$1"
    local expected_entry="$2"

    python3 - "${zip_path}" "${expected_entry}" <<'PY'
import sys, zipfile
zip_path, expected = sys.argv[1], sys.argv[2]
with zipfile.ZipFile(zip_path, 'r') as zf:
    names = set(zf.namelist())
    if expected not in names:
        print(f"HATA: {zip_path} icinde beklenen dosya bulunamadi: {expected}", file=sys.stderr)
        sys.exit(1)
PY
}

sha256_file() {
    local target="$1"
    if command -v sha256sum >/dev/null 2>&1; then
        sha256sum "${target}" | awk '{print $1}'
    else
        python3 - "${target}" <<'PY'
import hashlib, sys
h = hashlib.sha256()
with open(sys.argv[1], 'rb') as f:
    for chunk in iter(lambda: f.read(65536), b''):
        h.update(chunk)
print(h.hexdigest())
PY
    fi
}

BUILT_COUNT=0
SKIPPED_COUNT=0
MANIFEST_RECORDS_FILE=""

if [[ "${DRY_RUN}" == "false" ]]; then
    mkdir -p "${DIST_DIR}"
    MANIFEST_RECORDS_FILE="$(mktemp)"
fi

cleanup_tmp() {
    if [[ -n "${MANIFEST_RECORDS_FILE}" && -f "${MANIFEST_RECORDS_FILE}" ]]; then
        rm -f "${MANIFEST_RECORDS_FILE}"
    fi
}
trap cleanup_tmp EXIT

# 1. Core ZIP paketi (manifest kok girdisi icin gercek SHA-256)
CORE_ARCHIVE_NAME="ebsis-core-v${VERSION}.zip"
CORE_OUT_PATH="${DIST_DIR}/${CORE_ARCHIVE_NAME}"
CORE_SHA256=""

if [[ "${DRY_RUN}" == "true" ]]; then
    echo "[PLAN] core:"
    echo "       Kaynak        : ${CORE_DIR}"
    echo "       ZIP Koku      : (root)"
    echo "       Core Hedefi   : src/autoload.php"
    echo "       Cikti Paketi  : ${CORE_OUT_PATH}"
else
    tmp_core="$(mktemp -d)"
    cp -R "${CORE_DIR}/src" "${tmp_core}/src"
    cp -R "${CORE_DIR}/schemas" "${tmp_core}/schemas"
    cp "${CORE_DIR}/composer.json" "${tmp_core}/composer.json"
    rm -f "${CORE_OUT_PATH}"
    create_zip "${tmp_core}" "${CORE_OUT_PATH}"
    rm -rf "${tmp_core}"
    verify_zip_entry "${CORE_OUT_PATH}" "src/autoload.php"
    CORE_SHA256="$(sha256_file "${CORE_OUT_PATH}")"
    printf '%s  %s\n' "${CORE_SHA256}" "${CORE_ARCHIVE_NAME}" > "${CORE_OUT_PATH}.sha256"
    echo "[OK]   core -> ${CORE_OUT_PATH} (dogrulandi: src/autoload.php, sha256: ${CORE_SHA256})"
fi

# 2. 5 Platform Tek-ZIP paketi
for entry in "${TARGETS[@]}"; do
    IFS='|' read -r target_id package_name min_plat_ver src_rel zip_root_prefix core_dest_rel archive_name notes <<< "${entry}"
    src_dir="${PLATFORMS_DIR}/${src_rel}"
    out_path="${DIST_DIR}/${archive_name}"
    core_dest_clean="${core_dest_rel%/}"
    expected_autoload="${core_dest_clean}/src/autoload.php"

    if [[ ! -d "${src_dir}" ]]; then
        echo "[SKIP] ${target_id}: kaynak klasor henuz mevcut degil (${src_dir})"
        SKIPPED_COUNT=$((SKIPPED_COUNT + 1))
        continue
    fi

    if [[ "${DRY_RUN}" == "true" ]]; then
        echo "[PLAN] ${target_id}:"
        echo "       Kaynak        : ${src_dir}"
        echo "       ZIP Koku      : $([[ "${zip_root_prefix}" == "." ]] && echo "(root)" || echo "${zip_root_prefix}/")"
        echo "       Core Hedefi   : ${core_dest_rel}"
        echo "       Dogrulama     : ${expected_autoload}"
        echo "       Cikti Paketi  : ${out_path}"
        BUILT_COUNT=$((BUILT_COUNT + 1))
        continue
    fi

    tmp_stage="$(mktemp -d)"

    if [[ "${zip_root_prefix}" == "." ]]; then
        cp -R "${src_dir}/." "${tmp_stage}/"
    else
        mkdir -p "${tmp_stage}/${zip_root_prefix}"
        cp -R "${src_dir}/." "${tmp_stage}/${zip_root_prefix}/"
    fi

    mkdir -p "${tmp_stage}/${core_dest_clean}"
    cp -R "${CORE_DIR}/src" "${tmp_stage}/${core_dest_clean}/src"
    cp -R "${CORE_DIR}/schemas" "${tmp_stage}/${core_dest_clean}/schemas"
    cp "${CORE_DIR}/composer.json" "${tmp_stage}/${core_dest_clean}/composer.json"

    rm -f "${out_path}"
    create_zip "${tmp_stage}" "${out_path}"
    rm -rf "${tmp_stage}"

    verify_zip_entry "${out_path}" "${expected_autoload}"
    digest="$(sha256_file "${out_path}")"
    printf '%s  %s\n' "${digest}" "${archive_name}" > "${out_path}.sha256"

    printf '%s|%s|%s|%s|%s|%s\n' \
        "${target_id}" "${package_name}" "${min_plat_ver}" "${archive_name}" "${digest}" "${notes}" \
        >> "${MANIFEST_RECORDS_FILE}"

    echo "[OK]   ${target_id} -> ${out_path} (dogrulandi: ${expected_autoload}, sha256: ${digest})"
    BUILT_COUNT=$((BUILT_COUNT + 1))
done

# 3. Gercek SHA-256 degerleriyle dist/manifest.json uret
if [[ "${DRY_RUN}" == "false" ]]; then
    MANIFEST_OUT="${DIST_DIR}/manifest.json"
    python3 - "${VERSION}" "${CHANNEL}" "${BASE_URL}" "${CHANGELOG_URL}" "${CORE_ARCHIVE_NAME}" "${CORE_SHA256}" "${MANIFEST_RECORDS_FILE}" "${MANIFEST_OUT}" <<'PY'
import datetime, json, sys
from pathlib import Path

version, channel, base_url, changelog_url, core_archive, core_sha256, records_file, out_path = sys.argv[1:]
now = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=3)))
released_at = now.strftime("%Y-%m-%d")
generated_at = now.isoformat(timespec="seconds")

packages = []
for line in Path(records_file).read_text(encoding="utf-8").splitlines():
    if not line.strip():
        continue
    target_id, pkg_name, min_plat_ver, archive_name, sha256, notes = line.split("|", 5)
    packages.append({
        "package": pkg_name,
        "platform": target_id,
        "version": version,
        "min_php": "8.1.0",
        "min_platform_version": min_plat_ver,
        "min_core_version": version,
        "released_at": released_at,
        "channel": channel,
        "download_url": f"{base_url}/{archive_name}",
        "sha256": sha256,
        "changelog_url": changelog_url,
        "notes": notes,
        "requires_migration": False,
        "security_or_regulatory_critical": False,
    })

manifest = {
    "manifest_version": "1.0",
    "generated_at": generated_at,
    "package": "ebsis/core",
    "platform": "core",
    "version": version,
    "min_php": "8.1.0",
    "min_platform_version": "0.0.0",
    "min_core_version": version,
    "released_at": released_at,
    "channel": channel,
    "download_url": f"{base_url}/{core_archive}",
    "sha256": core_sha256,
    "changelog_url": changelog_url,
    "notes": "EBSIS cekirdek ve tek-ZIP platform dagitim paketi.",
    "requires_migration": False,
    "security_or_regulatory_critical": False,
    "schema_version": "2026.12.2",
    "packages": packages,
}

Path(out_path).write_text(json.dumps(manifest, ensure_ascii=False, indent=2) + "\n", encoding="utf-8")
print(f"[OK]   manifest -> {out_path} ({len(packages)} platform paketi)")
PY
fi

echo ""
echo "Ozet: Hazir/Planlanan=${BUILT_COUNT}, Atlanan=${SKIPPED_COUNT}"
