#!/usr/bin/env python3
"""
PHP kurulu olmayan ortamlarda EBSIS (ebsis-core, updates, scripts, docs ve platforms)
icin kapsamli statik dogrulama betigi:
1. Core JSON dosyalari, 81 il plaka kodu (01-81), manifest.schema.json (^https://) ve
   manifest.example.json kanonik platform/paket/surum (0.1.0) denetimi
2. XML well-formed kontrolu (phpunit.xml.dist ve platforms/**/*.xml)
3. Core ve platforms/**/*.php dosyalarinda UTF-8, BOM, <?php acilis etiketi,
   parantez/suslu parantez dengesi ve ebsis-core/src PSR-4 denetimi
4. Ortak Entegrasyon Sozlesmesi (Contracts, Models, Services, Updater, HTTPS) denetimi
5. platforms/**/composer.json ve package-meta.json dosyalarinda ebsis/core surum kisiti
   (^0.1 / 0.1.0) ve kanonik platform/package tutarliligi denetimi

Kullanim:
  python3 scripts/validate_static.py              # Tum repo (core + platforms)
  python3 scripts/validate_static.py --core-only  # Yalnizca ebsis-core, updates, scripts
"""

import argparse
import json
import re
import sys
import xml.etree.ElementTree as ET
from pathlib import Path
from typing import List, Optional, Tuple

ROOT = Path(__file__).resolve().parent.parent
CORE_ERRORS: List[str] = []
PLATFORM_ERRORS: List[str] = []

CANONICAL_PACKAGES = {
    "core": "ebsis/core",
    "opencart-3x": "ebsis/opencart-3x",
    "opencart-4x": "ebsis/opencart-4x",
    "magento2": "ebsis/magento2-compliance",
    "prestashop": "ebsis/prestashop-compliance",
    "wordpress-woocommerce": "ebsis/woocommerce-compliance",
}

CANONICAL_VERSION = "0.1.0"
VALID_CORE_CONSTRAINTS = {"^0.1", "^0.1.0", "0.1.0", "~0.1.0", ">=0.1.0"}


def core_err(msg: str) -> None:
    CORE_ERRORS.append(msg)
    print(f"[CORE-ERROR] {msg}")


def plat_err(msg: str) -> None:
    PLATFORM_ERRORS.append(msg)
    print(f"[PLAT-ERROR] {msg}")


def ok(msg: str) -> None:
    print(f"[OK]         {msg}")


def read_utf8_no_bom(path: Path, report_fn) -> Optional[str]:
    try:
        raw = path.read_bytes()
    except Exception as exc:
        report_fn(f"Dosya okunamadi ({path.relative_to(ROOT)}): {exc}")
        return None

    has_bom = raw.startswith(b"\xef\xbb\xbf")
    if has_bom and path.suffix.lower() == ".php":
        report_fn(f"PHP dosyasinda UTF-8 BOM yasaktir: {path.relative_to(ROOT)}")

    try:
        text = raw.decode("utf-8-sig" if has_bom else "utf-8")
    except UnicodeDecodeError as exc:
        report_fn(f"Gecersiz UTF-8 kodlamasi ({path.relative_to(ROOT)}): {exc}")
        return None

    return text


def extract_php_code_segments(text: str) -> str:
    """
    Saf PHP veya HTML+PHP karisik (ornegin WP view .php) dosyalardan yalnizca
    <?php ... ?> bloklarini cikarir; boylece HTML icindeki parantezler yanlis alarm uretmez.
    """
    segments: List[str] = []
    pos = 0
    n = len(text)
    while pos < n:
        start = text.find("<?", pos)
        if start == -1:
            break
        # <?xml is not PHP
        if text[start:start + 5].lower() == "<?xml":
            pos = start + 5
            continue
        if text[start:start + 5].lower() == "<?php":
            code_start = start + 5
        elif text[start:start + 3] == "<?=":
            code_start = start + 3
        else:
            pos = start + 2
            continue

        # Find closing ?> outside strings/comments
        i = code_start
        closed = False
        while i < n:
            ch = text[i]
            nxt = text[i:i + 2]
            if nxt == "?>":
                segments.append(text[code_start:i])
                pos = i + 2
                closed = True
                break
            if nxt == "//":
                nl = text.find("\n", i)
                q_end = text.find("?>", i)
                if q_end != -1 and (nl == -1 or q_end < nl):
                    segments.append(text[code_start:q_end])
                    pos = q_end + 2
                    closed = True
                    break
                i = n if nl == -1 else nl + 1
                continue
            if nxt == "/*":
                end = text.find("*/", i + 2)
                if end == -1:
                    segments.append(text[code_start:])
                    return "\n".join(segments)
                i = end + 2
                continue
            if text[i:i + 3] == "<<<":
                m = re.match(r"<<<[ \t]*(['\"]?)([A-Za-z_][A-Za-z0-9_]*)\1\r?\n", text[i:])
                if m:
                    label = m.group(2)
                    start_body = i + m.end()
                    end_m = re.search(rf"(?m)^[ \t]*{re.escape(label)};?", text[start_body:])
                    if end_m:
                        i = start_body + end_m.end()
                        continue
            if ch in ("'", '"'):
                quote = ch
                i += 1
                while i < n:
                    if text[i] == "\\":
                        i += 2
                        continue
                    if text[i] == quote:
                        i += 1
                        break
                    i += 1
                continue
            i += 1
        if not closed:
            segments.append(text[code_start:])
            break

    return "\n".join(segments)


def strip_php_strings_and_comments(code: str, report_fn, rel_path: str) -> str:
    out: List[str] = []
    i = 0
    n = len(code)
    while i < n:
        ch = code[i]
        nxt = code[i:i + 2]
        if nxt == "//":
            nl = code.find("\n", i)
            if nl == -1:
                break
            i = nl + 1
            continue
        if ch == "#" and code[i:i + 2] != "#[":
            nl = code.find("\n", i)
            if nl == -1:
                break
            i = nl + 1
            continue
        if nxt == "/*":
            end = code.find("*/", i + 2)
            if end == -1:
                report_fn(f"Kapatilmamis /* ... */ blogu: {rel_path}")
                break
            i = end + 2
            continue
        if code[i:i + 3] == "<<<":
            m = re.match(r"<<<[ \t]*(['\"]?)([A-Za-z_][A-Za-z0-9_]*)\1\r?\n", code[i:])
            if m:
                label = m.group(2)
                start_body = i + m.end()
                end_m = re.search(rf"(?m)^[ \t]*{re.escape(label)};?", code[start_body:])
                if end_m:
                    i = start_body + end_m.end()
                    continue
        if ch in ("'", '"'):
            quote = ch
            i += 1
            while i < n:
                if code[i] == "\\":
                    i += 2
                    continue
                if code[i] == quote:
                    i += 1
                    break
                i += 1
            continue
        out.append(ch)
        i += 1
    return "".join(out)


def check_php_file_basic(path: Path, report_fn, require_leading_tag: bool = True) -> Optional[str]:
    rel = str(path.relative_to(ROOT))
    text = read_utf8_no_bom(path, report_fn)
    if text is None:
        return None

    if require_leading_tag:
        if not text.lstrip().startswith("<?php"):
            report_fn(f"PHP acilis etiketi (<?php) baslangicta eksik: {rel}")
            return text
    else:
        if "<?php" not in text and "<?=" not in text:
            report_fn(f"PHP acilis etiketi (<?php) bulunamadi: {rel}")
            return text

    php_only = extract_php_code_segments(text)
    stripped = strip_php_strings_and_comments(php_only, report_fn, rel)
    stack: List[str] = []
    pairs = {")": "(", "}": "{", "]": "["}
    for c in stripped:
        if c in "({[":
            stack.append(c)
        elif c in ")}]":
            if not stack or stack[-1] != pairs[c]:
                report_fn(f"Dengesiz parantez/suslu parantez ('{c}'): {rel}")
                break
            stack.pop()
    else:
        if stack:
            report_fn(f"Kapatilmamis parantez/suslu parantez ({stack}): {rel}")

    return text


def check_core_json_files() -> None:
    targets = [
        ROOT / "ebsis-core" / "composer.json",
        ROOT / "updates" / "manifest.schema.json",
        ROOT / "updates" / "manifest.example.json",
    ]
    targets.extend(sorted((ROOT / "ebsis-core" / "schemas" / "codes").glob("*.json")))
    targets.extend(sorted((ROOT / "ebsis-core" / "schemas" / "templates").glob("*.json")))

    for path in targets:
        if not path.is_file():
            core_err(f"Eksik JSON dosyasi: {path.relative_to(ROOT)}")
            continue
        text = read_utf8_no_bom(path, core_err)
        if text is None:
            continue
        try:
            data = json.loads(text)
        except Exception as exc:
            core_err(f"Gecersiz JSON ({path.relative_to(ROOT)}): {exc}")
            continue

        if path.parent.name == "codes":
            for req in ("schema_version", "updated_at", "source_note"):
                if req not in data:
                    core_err(f"Kod listesinde eksik alan '{req}': {path.name}")
        elif path.parent.name == "templates":
            for req in ("template_id", "schema_version", "delimiter", "decimal_separator", "columns"):
                if req not in data:
                    core_err(f"Sablonda eksik alan '{req}': {path.name}")
            if data.get("decimal_separator") != ".":
                core_err(f"Sablon decimal_separator '.' olmali: {path.name}")

    # 81 il kontrolu
    prov_path = ROOT / "ebsis-core" / "schemas" / "codes" / "tr_provinces.json"
    if prov_path.is_file():
        prov = json.loads(prov_path.read_text(encoding="utf-8"))
        codes = [it.get("code") for it in prov.get("items", [])]
        expected = [f"{i:02d}" for i in range(1, 82)]
        if codes != expected:
            core_err(f"tr_provinces.json 01-81 tam eslesmiyor (bulunan: {len(codes)})")
        else:
            ok("tr_provinces.json 81 il plaka kodu (01-81) eksiksiz")

    # 249 ISO 3166-1 ulke kodu kontrolu
    countries_path = ROOT / "ebsis-core" / "schemas" / "codes" / "countries.json"
    if countries_path.is_file():
        countries = json.loads(countries_path.read_text(encoding="utf-8"))
        c_items = countries.get("items", [])
        c_codes = [it.get("code") for it in c_items if isinstance(it, dict)]
        missing_names = [
            it.get("code") for it in c_items
            if not isinstance(it, dict) or not it.get("name_tr") or not it.get("name_en")
        ]
        if len(c_items) != 249 or len(set(c_codes)) != 249:
            core_err(f"countries.json 249 benzersiz ISO ulke kodu icermeli (bulunan: {len(c_items)})")
        elif missing_names:
            core_err(f"countries.json name_tr/name_en eksik kayitlar: {missing_names[:5]}")
        else:
            ok("countries.json 249 ISO 3166-1 alpha-2 ulke kodu (TR + EN) eksiksiz")

    # manifest.schema.json HTTPS pattern kontrolu
    schema_path = ROOT / "updates" / "manifest.schema.json"
    if schema_path.is_file():
        schema = json.loads(schema_path.read_text(encoding="utf-8"))
        for loc_name, props in [
            ("root", schema.get("properties", {})),
            ("$defs.releaseEntry", schema.get("$defs", {}).get("releaseEntry", {}).get("properties", {})),
        ]:
            for url_field in ("download_url", "changelog_url"):
                pat = props.get(url_field, {}).get("pattern")
                if pat != "^https://":
                    core_err(f"manifest.schema.json {loc_name}.{url_field} pattern '^https://' olmali (bulunan: {pat!r})")
        ok("updates/manifest.schema.json ^https:// zorunlulugu dogrulandi")

    # manifest.example.json kanonik kontrol
    manifest_path = ROOT / "updates" / "manifest.example.json"
    if manifest_path.is_file():
        manifest = json.loads(manifest_path.read_text(encoding="utf-8"))
        required_fields = [
            "package", "platform", "version", "min_php",
            "min_platform_version", "min_core_version", "released_at",
            "channel", "download_url", "sha256", "changelog_url",
            "notes", "requires_migration",
        ]
        entries: List[Tuple[str, dict]] = [("root", manifest)]
        for idx, pkg in enumerate(manifest.get("packages", [])):
            entries.append((f"packages[{idx}]", pkg))

        seen_platforms = set()
        for label, entry in entries:
            for field in required_fields:
                if field not in entry:
                    core_err(f"manifest.example.json {label} eksik alan: {field}")
            plat = entry.get("platform")
            pkg_name = entry.get("package")
            seen_platforms.add(plat)
            if plat not in CANONICAL_PACKAGES:
                core_err(f"manifest.example.json {label} kanonik olmayan platform: {plat!r}")
            elif CANONICAL_PACKAGES[plat] != pkg_name:
                core_err(
                    f"manifest.example.json {label} paket uyusmazligi: platform={plat!r} icin "
                    f"beklenen {CANONICAL_PACKAGES[plat]!r}, bulunan {pkg_name!r}"
                )
            if entry.get("version") != CANONICAL_VERSION:
                core_err(f"manifest.example.json {label} version {CANONICAL_VERSION!r} olmali (bulunan: {entry.get('version')!r})")
            if entry.get("min_core_version") != CANONICAL_VERSION:
                core_err(f"manifest.example.json {label} min_core_version {CANONICAL_VERSION!r} olmali (bulunan: {entry.get('min_core_version')!r})")
            for url_field in ("download_url", "changelog_url"):
                val = str(entry.get(url_field, ""))
                if not val.startswith("https://"):
                    core_err(f"manifest.example.json {label}.{url_field} https:// ile baslamali: {val!r}")

        missing_plats = set(CANONICAL_PACKAGES.keys()) - seen_platforms
        if missing_plats:
            core_err(f"manifest.example.json eksik kanonik platformlar: {sorted(missing_plats)}")
        else:
            ok("updates/manifest.example.json tum kanonik platform/paket/0.1.0/HTTPS kurallarina uygun")

    ok(f"Toplam {len(targets)} core/updates JSON dosyasi dogrulandi")


def check_core_xml_and_php() -> None:
    xml_path = ROOT / "ebsis-core" / "phpunit.xml.dist"
    if not xml_path.is_file():
        core_err("Eksik XML dosyasi: ebsis-core/phpunit.xml.dist")
    else:
        try:
            ET.parse(xml_path)
            ok("ebsis-core/phpunit.xml.dist XML well-formed")
        except Exception as exc:
            core_err(f"Gecersiz XML (ebsis-core/phpunit.xml.dist): {exc}")

    php_files = sorted((ROOT / "ebsis-core").rglob("*.php")) + [ROOT / "scripts" / "validate-all.php"]
    src_root = ROOT / "ebsis-core" / "src"

    for path in php_files:
        text = check_php_file_basic(path, core_err, require_leading_tag=True)
        if text is None:
            continue

        if src_root in path.parents and path.name != "autoload.php":
            rel = path.relative_to(src_root)
            expected_ns = "Ebsis\\Core"
            if len(rel.parts) > 1:
                expected_ns += "\\" + "\\".join(rel.parts[:-1])
            expected_symbol = rel.stem

            ns_m = re.search(r"(?m)^namespace\s+([^;]+);", text)
            if not ns_m or ns_m.group(1).strip() != expected_ns:
                core_err(f"PSR-4 namespace uyusmazligi ({path.relative_to(ROOT)}): beklenen '{expected_ns}'")

            sym_m = re.search(
                rf"(?m)^(?:final\s+|abstract\s+|readonly\s+)*(?:class|interface|trait|enum)\s+{re.escape(expected_symbol)}\b",
                text,
            )
            if not sym_m:
                core_err(f"PSR-4 sinif/arayuz adi uyusmazligi ({path.relative_to(ROOT)}): beklenen '{expected_symbol}'")

    ok(f"Toplam {len(php_files)} core/scripts PHP dosyasi statik yapi ve PSR-4 acisindan dogrulandi")


def check_shared_contract() -> None:
    src = ROOT / "ebsis-core" / "src"
    contracts = {
        "Contracts/StoreRepositoryInterface.php": [
            r"function\s+getStores\(\s*\)\s*:\s*array",
            r"function\s+getStore\(\s*string\s+\$storeKey\s*\)\s*:\s*\?StoreContext",
            r"function\s+getActiveStores\(\s*\)\s*:\s*array",
        ],
        "Contracts/OrderProviderInterface.php": [
            r"function\s+getOrders\(\s*string\s+\$storeKey,\s*\\DateTimeImmutable\s+\$from,\s*\\DateTimeImmutable\s+\$to\s*\)\s*:\s*array",
        ],
        "Contracts/ConfigStorageInterface.php": [
            r"function\s+get\(\s*string\s+\$storeKey,\s*string\s+\$key,\s*mixed\s+\$default\s*=\s*null\s*\)\s*:\s*mixed",
            r"function\s+set\(\s*string\s+\$storeKey,\s*string\s+\$key,\s*mixed\s+\$value\s*\)\s*:\s*void",
            r"function\s+getLatestSnapshot\(\s*string\s+\$storeKey\s*\)\s*:\s*\?ConfigSnapshot",
            r"function\s+saveSnapshot\(\s*ConfigSnapshot\s+\$snapshot\s*\)\s*:\s*void",
            r"function\s+getAllSnapshots\(\s*string\s+\$storeKey\s*\)\s*:\s*array",
        ],
        "Contracts/ExchangeRateProviderInterface.php": [
            r"function\s+convertToTry\(\s*float\s+\$amount,\s*string\s+\$currencyCode,\s*\\DateTimeImmutable\s+\$date\s*\)\s*:\s*float",
            r"function\s+getRate\(\s*string\s+\$currencyCode,\s*\\DateTimeImmutable\s+\$date\s*\)\s*:\s*float",
        ],
        "Contracts/VendorProviderInterface.php": [
            r"function\s+getVendors\(\s*string\s+\$storeKey,\s*\\DateTimeImmutable\s+\$from,\s*\\DateTimeImmutable\s+\$to\s*\)\s*:\s*array",
        ],
        "Contracts/UpdateFeedClientInterface.php": [
            r"function\s+fetchManifest\(\s*string\s+\$channel\s*=\s*'stable'\s*\)\s*:\s*array",
        ],
    }

    for rel, patterns in contracts.items():
        path = src / rel
        if not path.is_file():
            core_err(f"Eksik contract dosyasi: {rel}")
            continue
        text = path.read_text(encoding="utf-8")
        for pat in patterns:
            if not re.search(pat, text):
                core_err(f"Contract imzasi bulunamadi ({rel}): {pat}")

    required_classes = [
        "autoload.php",
        "Models/StoreContext.php",
        "Models/OrderRecord.php",
        "Models/CrossBorderSummaryRow.php",
        "Models/ConfigSnapshot.php",
        "Models/ChangeEvent.php",
        "Models/VendorSummaryRecord.php",
        "Models/ComplianceAlert.php",
        "Models/ReminderItem.php",
        "Models/LegacyQrFinding.php",
        "Services/CrossBorderReportBuilder.php",
        "Services/CsvExporter.php",
        "Services/CsvValidator.php",
        "Services/ChangeDetector.php",
        "Services/ComplianceCalendar.php",
        "Services/LegacyQrScanner.php",
        "Services/TemplateRegistry.php",
        "Services/Updater.php",
        "Updater/MigrationInterface.php",
        "Updater/MigrationRunner.php",
    ]
    for rel in required_classes:
        if not (src / rel).is_file():
            core_err(f"Eksik zorunlu sinif/dosya: ebsis-core/src/{rel}")

    sc_text = (src / "Models/StoreContext.php").read_text(encoding="utf-8")
    for role in ("'hs'", "'hs_export'", "'ahs'", "'infrastructure'"):
        if role not in sc_text:
            core_err(f"StoreContext icinde rol sabiti eksik: {role}")

    updater_text = (src / "Services/Updater.php").read_text(encoding="utf-8")
    if "isValidHttpsUrl" not in updater_text or "https://" not in updater_text:
        core_err("Updater.php icinde HTTPS manifest URL dogrulamasi bulunamadi")

    ok("Ortak Entegrasyon Sozlesmesi (Contracts, Models, Services, Updater, HTTPS) dogrulandi")


def expected_platform_for_path(path: Path) -> Optional[str]:
    rel = path.relative_to(ROOT / "platforms").parts
    if not rel:
        return None
    top = rel[0]
    if top == "magento":
        return "magento2"
    if top == "prestashop":
        return "prestashop"
    if top == "wordpress-woocommerce":
        return "wordpress-woocommerce"
    if top == "opencart":
        if len(rel) > 1 and rel[1] == "opencart-3x":
            return "opencart-3x"
        if len(rel) > 1 and rel[1] == "opencart-4x":
            return "opencart-4x"
        return "opencart-multi"
    return None


def check_platforms() -> None:
    platforms_dir = ROOT / "platforms"
    if not platforms_dir.is_dir():
        plat_err("platforms/ dizini bulunamadi")
        return

    php_count = 0
    xml_count = 0
    json_count = 0

    for path in sorted(platforms_dir.rglob("*")):
        if path.is_dir():
            continue
        if "vendor" in path.relative_to(platforms_dir).parts:
            continue

        ext = path.suffix.lower()
        rel = str(path.relative_to(ROOT))

        if ext == ".php":
            php_count += 1
            # View/template dosyalari HTML ile baslayabilir; diger tum .php dosyalari <?php ile baslamali
            is_view_template = any(part in ("views", "templates", "view") for part in path.parts)
            check_php_file_basic(path, plat_err, require_leading_tag=not is_view_template)

        elif ext == ".xml":
            xml_count += 1
            text = read_utf8_no_bom(path, plat_err)
            if text is not None:
                try:
                    ET.fromstring(text)
                except Exception as exc:
                    plat_err(f"Gecersiz XML ({rel}): {exc}")

        elif ext == ".json":
            json_count += 1
            text = read_utf8_no_bom(path, plat_err)
            if text is None:
                continue
            try:
                data = json.loads(text)
            except Exception as exc:
                plat_err(f"Gecersiz JSON ({rel}): {exc}")
                continue

            if path.name == "composer.json":
                check_platform_composer(path, data)
            elif path.name == "package-meta.json":
                check_platform_package_meta(path, data)

    ok(f"platforms/ tarandi: {php_count} PHP, {xml_count} XML, {json_count} JSON dosyasi incelendi")


def check_platform_composer(path: Path, data: dict) -> None:
    rel = str(path.relative_to(ROOT))
    expected_plat = expected_platform_for_path(path)
    expected_pkg = CANONICAL_PACKAGES.get(expected_plat or "")

    pkg_name = data.get("name")
    if expected_pkg and pkg_name != expected_pkg:
        plat_err(f"{rel}: composer 'name' kanonik degil (beklenen {expected_pkg!r}, bulunan {pkg_name!r})")

    req = data.get("require", {})
    if isinstance(req, dict):
        core_ver = req.get("ebsis/core")
        if core_ver is not None and core_ver not in VALID_CORE_CONSTRAINTS:
            plat_err(f"{rel}: require['ebsis/core'] surum kisiti ^0.1 / 0.1.0 olmali (bulunan: {core_ver!r})")

    ver = data.get("version")
    if ver is not None and ver != CANONICAL_VERSION:
        plat_err(f"{rel}: composer 'version' {CANONICAL_VERSION!r} olmali (bulunan: {ver!r})")

    extra_ebsis = data.get("extra", {}).get("ebsis", {}) if isinstance(data.get("extra"), dict) else {}
    if isinstance(extra_ebsis, dict) and extra_ebsis:
        if expected_plat and extra_ebsis.get("platform") and extra_ebsis.get("platform") != expected_plat:
            plat_err(
                f"{rel}: extra.ebsis.platform kanonik degil "
                f"(beklenen {expected_plat!r}, bulunan {extra_ebsis.get('platform')!r})"
            )
        min_core = extra_ebsis.get("min_core_version")
        if min_core is not None and min_core != CANONICAL_VERSION:
            plat_err(f"{rel}: extra.ebsis.min_core_version {CANONICAL_VERSION!r} olmali (bulunan: {min_core!r})")


def check_platform_package_meta(path: Path, data: dict) -> None:
    rel = str(path.relative_to(ROOT))
    expected_plat = expected_platform_for_path(path)

    # OpenCart tekil veya coklu variant destekleyebilir
    if expected_plat == "opencart-multi":
        variants = data.get("variants")
        if isinstance(variants, dict):
            for var_key in ("opencart-3x", "opencart-4x"):
                if var_key not in variants:
                    plat_err(f"{rel}: variants icinde '{var_key}' eksik")
                else:
                    vdata = variants[var_key]
                    vpkg = vdata.get("package")
                    if vpkg is not None and vpkg != CANONICAL_PACKAGES[var_key]:
                        plat_err(
                            f"{rel}: variants.{var_key}.package kanonik degil "
                            f"(beklenen {CANONICAL_PACKAGES[var_key]!r}, bulunan {vpkg!r})"
                        )
        ver = data.get("version")
        if ver != CANONICAL_VERSION:
            plat_err(f"{rel}: version {CANONICAL_VERSION!r} olmali (bulunan: {ver!r})")
        min_core = data.get("min_core_version")
        if min_core != CANONICAL_VERSION:
            plat_err(f"{rel}: min_core_version {CANONICAL_VERSION!r} olmali (bulunan: {min_core!r})")
        return

    expected_pkg = CANONICAL_PACKAGES.get(expected_plat or "")
    plat = data.get("platform")
    pkg = data.get("package")

    if expected_plat and plat != expected_plat:
        plat_err(f"{rel}: platform kanonik degil (beklenen {expected_plat!r}, bulunan {plat!r})")
    if expected_pkg and pkg != expected_pkg:
        plat_err(f"{rel}: package kanonik degil (beklenen {expected_pkg!r}, bulunan {pkg!r})")
    if data.get("version") != CANONICAL_VERSION:
        plat_err(f"{rel}: version {CANONICAL_VERSION!r} olmali (bulunan: {data.get('version')!r})")
    if data.get("min_core_version") != CANONICAL_VERSION:
        plat_err(f"{rel}: min_core_version {CANONICAL_VERSION!r} olmali (bulunan: {data.get('min_core_version')!r})")

    for url_field in ("download_url", "changelog_url"):
        val = data.get(url_field)
        if isinstance(val, str) and val.strip() != "" and not val.startswith("https://"):
            plat_err(f"{rel}: {url_field} https:// ile baslamali (bulunan: {val!r})")


def main() -> int:
    parser = argparse.ArgumentParser(description="EBSIS statik dogrulama betigi")
    parser.add_argument("--core-only", action="store_true", help="Yalnizca core/updates/scripts katmanini denetle")
    args = parser.parse_args()

    print("== EBSIS Statik Dogrulama (Python 3) ==")
    check_core_json_files()
    check_core_xml_and_php()
    check_shared_contract()

    if not args.core_only:
        print("\n== Platform Adaptorleri Statik Denetimi (platforms/) ==")
        check_platforms()

    print("\n== OZET ==")
    print(f"Core/Updates/Scripts hatalari : {len(CORE_ERRORS)}")
    if not args.core_only:
        print(f"Platform bulgulari            : {len(PLATFORM_ERRORS)}")

    total_errors = len(CORE_ERRORS) + (0 if args.core_only else len(PLATFORM_ERRORS))
    if total_errors > 0:
        return 1
    print("Tum statik kontroller basariyla gecti (0 hata).")
    return 0


if __name__ == "__main__":
    sys.exit(main())
