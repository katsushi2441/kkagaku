#!/usr/bin/env bash
# 手元で画面を試す: tests/serve_local.sh ポート [demo]
# ポートは決める前に ss -ltn で空きを確かめる（18300番台→18400番台の空きの最若番号）。
# outputs/local/ に public の写し（シンボリックリンク）と試験用の設定を置いて php -S で開く。データは outputs/local/kkagaku_data（demo のときは outputs/local_demo/）
set -euo pipefail
cd "$(dirname "$0")/.."
port=${1:?ポート}; d=outputs/local${2:+_$2}; mkdir -p "$d"
for f in kkagaku.php kkagaku_list.php kkagaku_seido.php kkagaku_xlsx.php kkagaku-mascot.png; do ln -sf "$PWD/public/$f" "$d/$f"; done
ln -sfn "$PWD/demo/demo_seed" "$d/demo_seed"
ln -sf "$PWD/demo/index.php" "$d/index.php"
[ -f outputs/kkagaku-ogp.png ] && ln -sf "$PWD/outputs/kkagaku-ogp.png" "$d/kkagaku-ogp.png"
if [ "${2:-}" = demo ]; then
  printf "<?php\ndefine('KK_DEMO', true);\ndefine('KK_ORG_NAME', 'くらげ金属加工（デモ・架空）');\n" > "$d/kkagaku_config.php"
else
  printf "<?php\ndefine('KK_API_TOKEN', 'testtoken123');\ndefine('KK_PASS', 'localtest');\ndefine('KK_ORG_NAME', '試験工業株式会社');\n" > "$d/kkagaku_config.php"
fi
exec php -d upload_max_filesize=20M -d post_max_size=40M -S 127.0.0.1:$port -t "$d"
