---
name: docs-audit
description: >-
  ドキュメントのドリフト監査。「docs監査」「ドキュメント棚卸し」「ドリフト検査」
  「docsレビュー」「ドキュメントと実装の乖離を調べて」等の依頼で必ず使用。
  機械検証(docs-lint)で拾えない意味的ドリフトを検出し、docs/records/ への
  監査レポート出力と、要対応の項目の報告を行う。
---

# docs-audit

自律性: 読み取り・docs-lint 実行・監査レポート（records）作成は確認不要。
生きた文書や台帳の書き換え・records への Superseded 追記・ファイル削除は
提案してユーザーの承認を得てから行う。

## 手順

1. `npm run docs` を実行する。エラーがあればまず修正を提案する
   （機械検証を先にパスさせてから意味的監査に進む）。
2. 意味的ドリフト検査: `tools/docs-policy.json` の `livingDocs` の各文書と、docs-lint が見ない
   README（`git ls-files '*README.md'` のうち `docs/` とルート以外）について、
   - 記載コマンドの実在（package.json / composer.json / `php artisan list` と突合）
   - 記載パス・クラス名の実在
   - 記述された挙動と実装のスポットチェック（乖離が疑われる箇所は該当実装を読んで確認）
3. 台帳の棚卸し:
   - `docs/dependency-debt.md`: 各行の Revisit condition が成立していないか（必要なら Web 検索）
   - `docs/security-audit-debt.md`: 未解消表の残行の生存確認（既に直っていないか）
4. records の世代並立検出: `docs/records/` を日付順に走査し、同一テーマで Superseded
   ラベルのない複数世代を列挙する。最新版以外へのラベル追記を提案する。
5. allowlist 縮小提案: 更新義務を果たせていない生きた文書があれば、
   records 化（日付を付けて凍結）または削除を提案する。
6. 現在形の文書の削除を提案する前に、[docs/README.md](../../../docs/README.md) の
   「『実装が SSOT』を削除の言い訳にする前に」の 4 点を確認する。1 つでも疑わしい場合は
   削除を提案せず、records への凍結か生きた文書の例外化を提案する。
7. 出力:
   - 監査レポートを `docs/records/YYYY-MM-DD_docs-audit.md` として作成する
     （不変記録なので索引不要、`ls` で時系列に並ぶ）。要対応のドリフトもここに列挙する
   - チャットに件数サマリ（lint error/warn、要対応の件数、提案数）と要対応の項目を報告する
