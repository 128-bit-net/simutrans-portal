# ADR: コードのそばの README も docs-lint の対象にし、7 本を生きた文書に登録する

> ステータス: Accepted (2026-12-22)

## 背景と問題

docs-lint が見ていたのは `docs/` とルート直下だけで、コードのディレクトリに置いた README は
[docs/README.md](../README.md) の規約の外にあった。その結果、実物に無いクラスやルートを例に挙げる
README が増え、9 本を削除した。残した README にも、消えた文書へのリンクが 2 か所残っていた。

## 決定

`tools/docs-policy.json` の `scanRoots` にコードのディレクトリを加え、残した README 7 本を
`livingDocs` に登録する。登録していない md を置くと docs-lint がエラーにする。

- `.github/workflows/README.md` — デプロイに要るシークレットの名前と意味。値は GitHub の設定側にあり、
  意味はワークフローから読み取りにくい
- `app/Console/README.md` — コマンドの使い方と、バックアップ・スナップショット・人気順など運用の仕組み
- `app/Repositories/README.md` — 記事リポジトリの分割方針と命名の決まり
- `database/README.md` — シーダーの使い分け（本番用・検証用）とマイグレーションの注意
- `resources/develop/README.md` — リポジトリに含めない参考リソースの置き場所
- `resources/js/README.md` — 認証境界・インポートの方向など、フロントエンドの設計原則
- `tests/Unit/Services/FileInfo/Extractors/file/makeobjs/README.md` — テスト用 pak の作り直し方。
  makeobj のバイナリはリポジトリに無く、手順はコードだけでは分からない

次は対象にしない。

- `.agents/`・`.github/skills/`・`.github/copilot-instructions.md`: エージェント向けの指示で、
  多くは Laravel Boost の生成物
- `resources/develop/simutrans/`: 別リポジトリのサブモジュール。`resources/develop` は直下だけを見る

## 検討した代替案と却下理由

- **README を全部 `docs/` へ移す**: コードを触る人の目に入りにくくなり、更新されにくくなる。
- **7 本だけを対象にし、ほかのディレクトリは見ない**: 新しく置かれた README を見逃し、同じことが起きる。

## 影響・トレードオフ

- コードのディレクトリに README を足すときも、`livingDocs` への登録と ADR が要る。
- docs-lint が見つけるのは、未登録の md とリンク切れまで。本文と実装のずれは `/docs-audit` で確かめる。
