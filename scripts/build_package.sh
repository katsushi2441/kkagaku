#!/usr/bin/env bash
# 配布用の zip を作る（設定の見本・説明書つき。合言葉・データ・デモの設定と見本は入れない）
set -euo pipefail
cd "$(dirname "$0")/.."
out=outputs/kurage-kagaku.zip; tmp=$(mktemp -d); d="$tmp/kurage-kagaku"
mkdir -p "$d/docs" "$d/scripts"
cp public/kkagaku.php public/kkagaku_list.php public/kkagaku_seido.php public/kkagaku_xlsx.php public/kkagaku_mcp.php public/kkagaku_config.php.example public/kkagaku-mascot.png public/.htaccess README.md LICENSE "$d/"
cp data/NOTICE.md "$d/NOTICE.md"
cp docs/01_setup.md docs/02_ai_mcp.md docs/03_seido.md "$d/docs/"
cp scripts/mhlw_list_to_csv.py scripts/xlsx_rows.py "$d/scripts/"
for f in kkagaku.php kkagaku_list.php kkagaku_seido.php kkagaku_xlsx.php kkagaku_mcp.php; do php -l "$d/$f" >/dev/null; done
[ ! -e "$d/kkagaku_config.php" ] && [ ! -e "$d/kkagaku_data" ] && [ ! -e "$d/demo_seed" ] || { echo "設定かデータが混ざった。止める" >&2; exit 1; }
# 同梱の一覧は法令の番号と名称だけ。CAS 番号（CAS の知的財産）は入れない
if grep -qP '(?<![0-9-])[0-9]{2,7}-[0-9]{2}-[0-9](?![0-9])' "$d/kkagaku_list.php"; then echo "一覧に CAS らしい番号がある。止める" >&2; exit 1; fi
if grep -rqE 'sk-[A-Za-z0-9]{20}|KK_API_TOKEN'"'"', *'"'"'[0-9a-f]{16}' "$d"; then echo "鍵らしい文字がある。止める" >&2; exit 1; fi
rm -f "$out"; (cd "$tmp" && zip -qr - kurage-kagaku) > "$out"; rm -rf "$tmp"
unzip -l "$out" | tail -3
