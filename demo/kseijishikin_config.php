<?php
/** デモの設定。訪問者ごとに別のデータを作り、2日で消す。
 *  領収書を読む AI は、当社サーバーの gemma4 の共通の中継。合言葉は deploy_demo.sh が入れる（リポジトリに置かない）。
 *  手元の試験では、環境変数 SK_TEST_AI_BASE で送り先を変える。 */
define('SK_OFFICE_NAME', 'くらげ事務所（見本）');
define('SK_DEMO', true);
define('SK_AI_BASE', getenv('SK_TEST_AI_BASE') ?: 'http://exbridge.ddns.net:18343/v1');
define('SK_AI_KEY', getenv('SK_TEST_AI_BASE') ? '' : '__SK_AI_KEY__');
define('SK_AI_IMG_MAX', 900);
