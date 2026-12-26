# 置き方

必要なもの：PHP 8.1 以上・PDO SQLite・mbstring。

1. `public/` の中の `kseijishikin.php`・`kseijishikin_seido.php`・`kseijishikin_houkoku.php`・`kseijishikin_ryoshu.php`・`kseijishikin-mascot.png`・`.htaccess` を、サーバーの同じフォルダに置きます。
2. `kseijishikin_config.php.example` を `kseijishikin_config.php` という名前で同じ場所に置き、`SK_PASS` に長い合言葉を書きます（空のままでは入れません）。
3. ブラウザで `kseijishikin.php` を開き、合言葉で入ります。初めて開いたときに、データの置き場（`kseijishikin_data/`）ができます。
4. 「帳簿を足す」で、団体の名前・種類・年・前年からの繰越額を入れます。
5. 「収入」「支出」から1行ずつ入れるか、「取り込み」で CSV を取り込みます。
6. 「点検」で結果を見ます。行を開いて直すと、すぐに結果が変わります。

## 領収書を AI で読む設定

`kseijishikin_config.php` に、画像を読める AI の送り先を書きます。OpenAI と同じ形（`/chat/completions`）で受けるものなら使えます。

```php
define('SK_AI_BASE', 'http://127.0.0.1:11434/v1');   // 例：事務所の中で動かす Ollama
define('SK_AI_KEY', '');                             // 合言葉（要らなければ空）
define('SK_AI_MODEL', 'gemma4:12b-it-qat');          // 画像を読めるモデル
define('SK_AI_PER_DAY', 500);                        // 1日に AI で読む枚数の上限
```

- PHP の curl と GD が要ります（GD が無いと、画像を小さくせずに送ります）。
- 領収書の画像は、ここに書いた送り先へ送られます。外のサービスを使うときは、そのサービスが画像をどう扱うかを確かめてください。
- `SK_AI_BASE` を空のままにすると、AI は使わず、読み取りを手で入れます。
- 領収書の写しは、`kseijishikin_data/receipts/` に、推測できない名前で入ります。画面からは、入った人だけが開けます。

## 気をつけること

- https で開ける場所に置いてください。寄附をした人の名前・住所・職業が入ります。
- データは暗号化していません。`SK_DATA_DIR` で、公開フォルダの外に置けるなら、そのほうが安全です。
- `.htaccess` が効かないサーバー（nginx など）では、`kseijishikin_config.php` と `kseijishikin_data/` を外から読めないように、サーバーの側で設定してください。
- 控えは、`kseijishikin_data/` を丸ごと写せば取れます。
- 合言葉を10分に10回まちがえると、その接続元をしばらく止めます。

## CSV の列

収入：`年月日,項目,金額,名前,住所,職業,パーティー,受け方,特例,摘要,メモ`
支出：`年月日,項目,金額,支出を受けた者,住所,目的,領収書等,メモ`

「年月日」「項目」「金額」は必ず入れます。項目・受け方・領収書等は、「取り込み」の画面に出ている言葉のとおりに書きます。
パーティーの対価は、先に「パーティー」で名称を登録し、同じ名称を「パーティー」の列に書きます。
1行でも読めない行があれば、何も入れずに、どの行かを知らせます。
