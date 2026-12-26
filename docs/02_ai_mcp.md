# AI から読む（MCP）

Claude Code などの AI から、帳簿の一覧・集計・点検の結果を読めます。**読むだけ**で、帳簿を書き換える操作はありません。

## 準備

1. サーバーの `kseijishikin_config.php` に合言葉を入れます（空なら窓口は閉じています）。

   ```php
   define('SK_API_TOKEN', '（php -r "echo bin2hex(random_bytes(32));" で作った文字列）');
   ```

2. 手元の PC に `kseijishikin_mcp.php` を置き、AI に登録します。

   ```
   claude mcp add kseijishikin \
     -e KSEIJISHIKIN_URL=https://example.jp/seiji/kseijishikin.php \
     -e KSEIJISHIKIN_TOKEN=（サーバーに入れた合言葉） \
     -- php /path/to/kseijishikin_mcp.php
   ```

## 読めるもの

| 道具 | 中身 |
|---|---|
| `sk_books` | 帳簿（団体と年）の一覧と、「直す」「確かめる」の件数 |
| `sk_summary` | 項目ごとの収入・支出、繰越し |
| `sk_findings` | 点検の結果と、この台帳で確かめられないこと |
| `sk_report` | 収支報告書の様式の順に並べた下書きの総括表（収入・寄附・支出・資産等の有無）と、出す前に埋めること。名前・住所の入る内訳は出しません |
| `sk_receipts` | 領収書の写しの枚数（読んだ・確かめた・行に付いた）と、帳簿との突き合わせの結果。画像と住所は出しません |
| `sk_bank` | 口座の明細の行数（帳簿と合った・人が付けた・帳簿に入れない・未定）と、帳簿との突き合わせの結果。明細の摘要（振り込んだ人の名前など）が入ります |
| `sk_rules` | 点検に使っている決まりと出どころ |

## 出さないもの

寄附をした者・支出を受けた者の住所、職業、メモは、窓口から出しません。
点検の結果には、名前と金額が出ます（年間5万円以下の寄附をした人の名前も含みます）。AI に渡してよいかを、事務所で決めてから窓口を開けてください。
