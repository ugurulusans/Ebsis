#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
CORE_DIR="${ROOT_DIR}/ebsis-core"
PLATFORMS_DIR="${ROOT_DIR}/platforms"
DIST_DIR="${ROOT_DIR}/dist"

VERSION="0.1.0"
DRY_RUN=false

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
        -h|--help)
            cat <<EOF
Kullanim: bash scripts/build-packages.sh [--dry-run] [--version X.Y.Z]

Secenekler:
  --dry-run         Dosya/zip olusturmadan paketleme planini ve kaynak dizinleri dogrular.
  --version X.Y.Z   Paket surum etiketini belirler (varsayilan: 0.1.0).
EOF
            exit 0
            ;;
        *)
            echo "Bilinmeyen arguman: $1" >&2
            exit 1
            ;;
    esac
done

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

echo "== EBSIS Paketleme Betigi =="
echo "Kok Dizin   : ${ROOT_DIR}"
echo "Surum       : ${VERSION}"
echo "Mod         : $([[ "${DRY_RUN}" == "true" ]] && echo "DRY-RUN" || echo "BUILD")"
echo "Arsiv Araci : ${ARCHIVE_TOOL}"
echo ""

# Format: target_id|source_rel_path|zip_root_prefix|core_dest_rel_in_zip|archive_filename
# zip_root_prefix '.' ise kaynak dizin icerigi dogrudan ZIP kokune kopyalanir.
# zip_root_prefix bir klasor adi ise ZIP icinde o klasor kok olur (orn. ebsiscompliance/).
TARGETS=(
    "opencart-3x|opencart/opencart-3x|.|upload/system/library/ebsis-core/|ebsis-opencart-3x-v${VERSION}.ocmod.zip"
    "opencart-4x|opencart/opencart-4x|.|system/library/ebsis-core/|ebsis-opencart-4x-v${VERSION}.ocmod.zip"
    "magento2|magento|.|lib/ebsis-core/|ebsis-magento2-v${VERSION}.zip"
    "prestashop|prestashop/ebsiscompliance|ebsiscompliance|ebsiscompliance/vendor/ebsis/core/|ebsis-prestashop-v${VERSION}.zip"
    "wordpress-woocommerce|wordpress-woocommerce/ebsis-compliance|ebsis-compliance|ebsis-compliance/vendor/ebsis/core/|ebsis-woocommerce-v${VERSION}.zip"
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
            rel = os.path.relpath(full, stage_dir)
            zf.write(full, rel)
PY
    fi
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

if [[ "${DRY_RUN}" == "false" ]]; then
    mkdir -p "${DIST_DIR}"
fi

for entry in "${TARGETS[@]}"; do
    IFS='|' read -r target_id src_rel zip_root_prefix core_dest_rel archive_name <<< "${entry}"
    src_dir="${PLATFORMS_DIR}/${src_rel}"
    out_path="${DIST_DIR}/${archive_name}"
    core_dest_clean="${core_dest_rel%/}"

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
        echo "       Cikti Paketi  : ${out_path}"
        BUILT_COUNT=$((BUILT_COUNT + 1))
        continue
    fi

    tmp_stage="$(mktemp -d)"
    trap 'rm -rf "${tmp_stage}"' EXIT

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
    digest="$(sha256_file "${out_path}")"
    printf '%s  %s\n' "${digest}" "${archive_name}" > "${out_path}.sha256"

    rm -rf "${tmp_stage}"
    trap - EXIT

    echo "[OK]   ${target_id} -> ${out_path} (core: ${core_dest_rel}, sha256: ${digest})"
    BUILT_COUNT=$((BUILT_COUNT + 1))
done

echo ""
echo "Ozet: Hazir/Planlanan=${BUILT_COUNT}, Atlanan=${SKIPPED_COUNT}"
