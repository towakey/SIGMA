# SIGMA

**System for Integrated Governance & Management Architecture**

個人の身の回りの情報（メモ・ナレッジ・日記、タスク・予定・習慣、連絡先・URL・ファイル）を一元管理する個人情報管理基盤。AI-Memory との連携を見据えた API 基盤を備える。

## 技術構成

- **バックエンド**: PHP 8.2+（フレームワークレス REST API）+ SQLite 3（WAL / FTS5 全文検索）
- **フロントエンド**: Vue 3 SPA（ビルド不要・ローカルバンドル、Markdown 対応）
- **対応環境**: XAMPP（Windows 開発）/ さくらのレンタルサーバー（本番・PHP 8.2/8.3 両対応）

## ディレクトリ構成

```
SIGMA/
├── index.php            # SPA シェル（エントリポイント）
├── .htaccess            # APIリライト + SPAフォールバック + 機密保護
├── api/index.php        # REST API エントリポイント
├── assets/              # SPA 静的ファイル（js/css/ライブラリ）
├── backend/
│   ├── config.php       # 環境設定
│   ├── src/Core/        # Router, Database, Auth, Search, 各Repository
│   ├── src/Controllers/ # REST API コントローラ
│   ├── migrations/      # SQL スキーマ
│   └── bin/             # CLI（ユーザー作成・マイグレーション）
├── storage/             # SQLite DB・添付ファイル（.htaccess でアクセス拒否）
├── docs/                # 仕様書
└── dev-server.php       # 開発用ビルトインサーバールーター
```

## セットアップ（開発: XAMPP）

1. このディレクトリを `C:\xampp\htdocs\SIGMA` に配置（済）
2. オーナーアカウントを作成:
   ```
   php backend/bin/create-user.php <ユーザー名> <パスワード>
   ```
3. Apache を起動し `http://localhost/SIGMA/` にアクセス
   - または PHP ビルトインサーバー: `php -S localhost:8811 dev-server.php` → `http://localhost:8811/`

※ DB（SQLite）は初回アクセス時に `storage/sigma.sqlite` へ自動作成されます。

## デプロイ（本番: さくらのレンタルサーバー）

1. 全ファイルをドメインのドキュメントルート（例: `www/example.com/`）にアップロード
2. **推奨**: `storage/` を公開ディレクトリ外に移し、環境変数 `SIGMA_STORAGE_PATH` でパスを指定
   （デフォルトでも `.htaccess` でアクセス拒否済みですが、二重の防御になります）
3. SSHまたは初回アクセスでDB自動作成後、CLIでユーザーを作成:
   ```
   php backend/bin/create-user.php <ユーザー名> <パスワード>
   ```
   SSHが使えない場合は、ローカルで作成した `storage/sigma.sqlite` をアップロードすることも可能です。
4. `https://<ドメイン>/` にアクセスしログイン

## 主な機能

- **統合アイテム管理**: メモ/日記/タスク/予定/習慣/連絡先/ブックマークを1基盤で管理
- **クイックキャプチャ (Inbox)**: 思いつきを即保存し後で種別変換して整理
- **全文検索**: 日本語対応（2-gram FTS5）、`Ctrl+K` でいつでも検索
- **Wikiリンク**: 本文に `[[タイトル]]` と書くと自動で双方向リンク
- **タグ・添付ファイル・変更履歴（メモ/日記）・ゴミ箱**
- **習慣トラッカー**: ストリーク・達成率の自動集計
- **AI-Memory 連携基盤**:
  - `GET /api/v1/ai/context` — AI向け現在コンテキスト
  - `GET /api/v1/sync/changes` — 差分同期
  - `POST /api/v1/sync/import` — 外部記憶の冪等取り込み
  - 設定画面からスコープ付きAPIキーを発行

## セキュリティ

- パスワードハッシュ（password_hash）、セッションCookie（HttpOnly/Secure/SameSite=Lax）
- 状態変更APIのCSRFトークン検証、ログインのブルートフォース対策
- 添付ファイルは認証付き配信、拡張子ホワイトリスト、`storage/` は非公開
- ブックマークのURL情報取得は SSRF 対策済み（プライベートIP拒否）

詳細は `docs/SPECIFICATION.md` を参照。
