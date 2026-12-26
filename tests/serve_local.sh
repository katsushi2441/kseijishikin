#!/usr/bin/env bash
# 手元で画面を試す: tests/serve_local.sh ポート [demo]
# ポートは決める前に ss -ltn で空きを確かめる。常駐させない。試験が終わったら止める。
# outputs/local/（demo は outputs/local_demo/）に public の写し（リンク）と試験用の設定を置いて php -S で開く。
# 普通のほうは a/・b/ の2つを同じホストに置き、合言葉が混ざらないことを並べて試せるようにする。
set -euo pipefail
cd "$(dirname "$0")/.."
port=${1:?ポート}; base=outputs/local${2:+_$2}; rm -rf "$base"
put() { mkdir -p "$1"; for f in kseijishikin.php kseijishikin_seido.php kseijishikin_houkoku.php kseijishikin_ryoshu.php kseijishikin_koza.php kseijishikin_soumu.php kseijishikin-mascot.png; do ln -sf "$PWD/public/$f" "$1/$f"; done; }
if [ "${2:-}" = demo ] && [ -d demo ]; then   # 配布の zip には demo/ が無い
  put "$base"; ln -sfn "$PWD/demo/demo_seed" "$base/demo_seed"; ln -sf "$PWD/demo/index.php" "$base/index.php"; ln -sf "$PWD/demo/kseijishikin_config.php" "$base/kseijishikin_config.php"
  [ -f outputs/kseijishikin-ogp.png ] && ln -sf "$PWD/outputs/kseijishikin-ogp.png" "$base/kseijishikin-ogp.png"
else
  for x in a b; do put "$base/$x"; printf "<?php\ndefine('SK_API_TOKEN', 'testtoken-$x');\ndefine('SK_PASS', 'localtest-$x');\ndefine('SK_OFFICE_NAME', '試験事務所');\n" > "$base/$x/kseijishikin_config.php"; done
fi
PHP_CLI_SERVER_WORKERS=8 exec php -d upload_max_filesize=16M -d post_max_size=40M -S 127.0.0.1:$port -t "$base"
