# Dependency Debt

上げられないメジャー依存の台帳。dependabot が再提案しても、ここに記録済みのものは「既知の負債」として扱う。
解除条件を満たしたら対応し、この表から削除する。「未マージPR数」ではなくこの表を棚卸し・監査の対象にする。

| Package | Current | Target | Blocker | Type | Revisit condition | Recorded |
|---------|---------|--------|---------|------|-------------------|----------|
| markdown-it (npm) | 14.3.0 | 15.x | 内部で linkify-it が v6 化され、fuzzy link(裸ドメイン等の自動リンク化)が既定offになる。`resources/js/features/articles/components/postType/Markdown.tsx` は `linkify: true` でユーザー投稿記事本文を描画しており、専用のレンダリングテストも無いため、既存記事の表示が無言で変わるリスクがある。加えて `@types/markdown-it` はv15で同梱型と衝突するため削除が必要 | behavior-change | Markdown描画の自動テストを追加し、fuzzy link無効化後の表示を確認できるようにしてから移行する | 2026-08-03 |
| typescript (npm) | 6.0.3 | 7.0.2 | PR #548（npmグループ、`patterns: ["*"]`）で提案。`typescript-eslint does not support TS 7.0` で Lint (Frontend) がエラー終了し、グループ全体がマージ不可 | temporary | typescript-eslint が TypeScript 7.0 系をサポートしたら | 2026-08-22 |
| @testing-library/jest-dom (npm) | 7.0.1 | 8.x | Dependabot PR #703 を寝かせている（jsdom は ^31 に更新済み、jest-dom 7.0.1 まで更新済み）。寝かせている理由の詳細は未記録 | temporary | PR #703 の内容を確認して問題なければマージする | 2026-12-19 |
| guzzlehttp/guzzle (composer) | 7.19.1 | 8.8.1 | guzzle 7 しか許さない依存が残る: berkayk/onesignal-laravel, graham-campbell/guzzle-factory, marvinlabs/laravel-discord-logger, spatie/crawler, spatie/dropbox-api, spatie/laravel-sitemap（laravel/framework, laravel/boost, google/auth は guzzle 8 対応済み）。アプリ側で GuzzleHttp を直接使うのは 5 ファイル（Dropbox 2、Twitter 3）で影響は小さい見込みだが、動かして確認はしていない | temporary | 上記の依存がすべて guzzle 8 に対応したら | 2026-12-19 |
| spatie/laravel-backup (composer) | 10.3.3 | 10.5.6 | 10.4 以降は PHP ^8.4 を要求するが、本番の PHP は 8.3（composer.json の platform が 8.3.30 固定）。`composer outdated` が 7.2.1 と出るのは platform 固定とローカル PHP 8.6 の ext-zip 版数のずれによる誤表示。`.github/workflows/main.yml` にも同じ理由のコメントあり | infra | 本番の PHP が 8.4 以上になったら | 2026-12-19 |
| rector/rector (composer) | 2.9.4 | 2.9.7 | rector 自体が driftingly/rector-laravel との conflict を宣言しており、rector-laravel の最新 2.7.3 と同居できない | temporary | 上流（rector または rector-laravel）が対応したら | 2026-12-19 |
