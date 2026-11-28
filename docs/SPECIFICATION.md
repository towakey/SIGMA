# SIGMA 基本仕様書

**プロジェクト名**: SIGMA（System for Integrated Governance & Management Architecture）  
**ステータス**: Draft v0.1（AI-Memory 連携詳細はリポジトリ共有後に確定）  
**対象ユーザー**: 個人専用（シングルオーナー、PC・スマートフォン対応）

---

## 1. 目的と設計方針

個人の身の回りの情報（メモ・ナレッジ・日記、タスク・予定・習慣、連絡先・URL・ファイル）を一元管理する **個人情報管理基盤** を構築する。また、将来的に各種外部ツールおよび **AI-Memory** と連携し、個人の記憶・行動・知識を統合活用できる土台とする。

### 設計原則
1. **統合エンティティ設計**: 情報種別ごとに独立したアプリを作らず、共通基盤（`items`）の上に各ドメインを載せることで、横断検索・タグ・相互リンク・ファイル添付・AI連携を1つの仕組みで実現する。
2. **さくらのレンタルサーバー最適化**: 常駐プロセス不要・SQLite単一DB・静的ビルドSPA + PHP REST API の軽量構成とし、運用・バックアップコストを最小化する。
3. **PHP 8.2 / 8.3 両互換**: 開発（XAMPP PHP 8.2.4 / Windows 11）と本番（さくら PHP 8.3.30 / FreeBSD）の差異を吸収するコード規約・ファイル管理を採用する。
4. **AI-Memory 疎結合連携**: 外部IDマッピング・変更追跡・AI公開可否フラグを最初からスキーマに組み込み、AI-Memory 側の仕様確定後にアダプター層のみで接続できるようにする。

---

## 2. システム構成・動作環境

### 2.1 動作環境
| 項目 | 開発環境 | 本番環境 |
|---|---|---|
| OS | Windows 11 | FreeBSD（さくらのレンタルサーバー） |
| Webサーバー | Apache（XAMPP） | Apache（さくら標準、`.htaccess` 利用可） |
| PHP | 8.2.4 | 8.3.30 |
| DB | SQLite 3（PDO_SQLITE / FTS5 / WAL） | SQLite 3（PDO_SQLITE / FTS5 / WAL） |
| 定期実行 | 手動 / タスクスケジューラ | さくら cron |

> **PHP 8.2/8.3 互換ルール**
> - PHP 8.3 専用構文（型付きクラス定数、`#[\Override]`、`json_validate()` 等）は使用しない。
> - 動的プロパティは使用しない（PHP 8.2 で非推奨）。
> - ファイルパス結合は `DIRECTORY_SEPARATOR` または `/` に統一し、アップロードファイル実体は UUID ファイル名で保存して Windows / FreeBSD 間の文字コード・大文字小文字差異を回避する。

### 2.2 アーキテクチャ概要

```text
[Browser / Smartphone PWA]
        │  HTTPS (SPA + JSON REST API)
        ▼
[Apache (.htaccess)]
   ├── /api/v1/*  ──▶ PHP API (api/index.php) ──▶ SQLite DB + Local File Storage (公開ディレクトリ外)
   │                        │
   │                        ├── REST API / Webhook / Cron ──▶ [AI-Memory]
   └── /*         ──▶ SPA 静的ファイル (Vue 3 + Vite ビルド済み dist/)
```

### 2.3 技術スタック（推奨）
- **バックエンド**: PHP 8.2+（フレームワークレスの軽量ルーター + PDO_SQLITE。依存は最小限または PSR-4 オートロードのみ）
- **フロントエンド**: Vue 3 + Vite + TypeScript（SPA。ローカルで `npm run build` し、成果物をデプロイ）
- **スタイル**: Tailwind CSS または軽量CSS（モバイルファースト、ダークモード対応）
- **Markdown**: `marked` + `DOMPurify`（XSS対策必須）
- **データベース**: SQLite 3
  - 接続時必須 PRAGMA:
    - `PRAGMA journal_mode = WAL;`
    - `PRAGMA busy_timeout = 5000;`
    - `PRAGMA foreign_keys = ON;`

### 2.4 ディレクトリ構成（実装済み）

```text
SIGMA/                   # ※そのままドキュメントルートにデプロイ可能な構成
├── docs/                # 仕様書・設計ドキュメント
├── index.php            # SPA シェル（エントリポイント）
├── .htaccess            # /api/v1/* → api/index.php リライト + SPA フォールバック + 機密Dir保護
├── api/
│   └── index.php        # REST API エントリポイント
├── assets/              # SPA 静的ファイル（Vue 3 / marked / DOMPurify をローカルバンドル）
│   ├── js/
│   └── css/
├── backend/
│   ├── .htaccess        # 直接アクセス拒否
│   ├── config.php       # 環境設定（SIGMA_STORAGE_PATH でストレージパス変更可）
│   ├── src/
│   │   ├── Core/        # Router, Database, Auth, Validator, Search, 各Repository
│   │   └── Controllers/ # REST API コントローラ
│   │   └── Integrations/
│   │       └── AiMemory/  # AI-Memory 連携アダプター（詳細確定後に実装）
│   ├── migrations/      # SQL マイグレーションファイル
│   ├── bin/             # CLIスクリプト（create-user.php / migrate.php、cron同期・バックアップ）
├── storage/             # ※.htaccess で直接アクセス拒否。本番では環境変数で公開Dir外へ移動推奨
│   ├── sigma.sqlite
│   ├── uploads/         # UUID 化された添付ファイル
│   ├── backups/         # 自動世代バックアップ
│   └── logs/
└── dev-server.php       # 開発用 PHPビルトインサーバールーター
```

---

## 3. 機能仕様

### 3.1 共通基盤機能（Core）
すべての情報種別（`item`）に対して共通で提供する機能。

| 機能 | 概要 |
|---|---|
| **統合アイテム管理** | 種別（`inbox` / `note` / `journal` / `task` / `event` / `habit` / `contact` / `bookmark`）ごとの作成・閲覧・更新・アーカイブ・ゴミ箱（論理削除）・完全削除・ピン留め |
| **クイックキャプチャ (Inbox)** | ダッシュボードやショートカットから1秒でメモ/URL/タスク断片を放り込み、後から種別変換・タグ付けして整理 |
| **横断全文検索** | SQLite FTS5 により全種別のタイトル・本文・メタデータを高速検索。種別・タグ・ステータス・期間での複合フィルタ |
| **タグ管理** | フラットタグ（名称・色）、複数付与、サジェスト、タグごとの一覧表示 |
| **アイテム間リンク** | アイテム同士を関連付け（例: 連絡先 ⇔ 議事録メモ ⇔ タスク ⇔ 添付PDF）。双方向バックリンク表示および本文内 `[[タイトル]]` 参照 |
| **添付ファイル管理** | ドラッグ＆ドロップアップロード、複数アイテムへの紐付け、画像プレビュー、PDF/文書ダウンロード、認証付き配信 |
| **ダッシュボード** | 今日の予定、期限間近・期限切れタスク、今日の習慣チェック、Inbox未整理件数、ピン留め、最近更新したアイテムを1画面に集約 |

### 3.2 ドメイン別機能

#### A. メモ・ナレッジ・日記（`note` / `journal`）
- **メモ・ナレッジ (`note`)**:
  - Markdown エディタ（編集 / プレビュー / 分割表示）、コードブロック、チェックリスト、画像ペースト・添付
  - テンプレート機能（例: 読書メモ、技術調査、振り返り）※Phase 2以降でも可
  - 簡易リビジョン（上書き事故防止のため、更新前スナップショットを直近N件保持）
- **日記 (`journal`)**:
  - `YYYY-MM-DD` 単位のデイリーノート（1日1件を基本とし、日付クリックで即作成/開く）
  - カレンダーUIから記録のある日を一覧・振り返り
  - その日の完了タスク・達成習慣を自動参照表示（ビュー側で集計）

#### B. タスク・予定・習慣（`task` / `event` / `habit`）
- **タスク (`task`)**:
  - ステータス: `todo` / `doing` / `done` / `canceled`
  - 優先度: `1 (Low)` / `2 (Medium)` / `3 (High)`
  - 期限日時（`due_at`）、完了日時（`completed_at`）、親タスク紐付け（サブタスク）または本文チェックリスト
  - ビュー: リスト表示（今日 / 期限切れ / 今後 / 完了済み）、カンバン表示（任意）
- **予定 (`event`)**:
  - 開始・終了日時（`start_at` / `end_at`）、終日フラグ、場所（`metadata.location`）
  - 月・週・アジェンダの簡易カレンダー表示
- **習慣 (`habit`)**:
  - 目標頻度（毎日 / 週N回 / 曜日指定、`metadata` に保持）
  - ワンタップで日次達成記録（`habit_logs` に `logged_date` / `value` / `note` を保存）
  - 連続達成日数（ストリーク）と月間ヒートマップ表示

#### C. 連絡先・URL・ファイル（`contact` / `bookmark` / `attachments`）
- **連絡先 (`contact`)**:
  - 氏名（`title`）、読み仮名、所属/会社、役職、メール、電話番号、SNS/Web URL、誕生日、関係性メモ（`metadata` + `body`）
  - その人物に関連するメモ・タスク・予定をリンク経由で時系列表示
- **URL / ブックマーク (`bookmark`)**:
  - URL（`url`）、既読/未読フラグ、要約・感想（`body`）
  - URL 入力時に PHP 側からタイトル・OGP説明文を自動取得（**SSRF 対策必須**: プライベートIP・ループバック・HTTP/HTTPS以外を拒否、タイムアウト・最大サイズ制限）
- **ファイルハブ (`attachments`)**:
  - アップロード済み全ファイルの一覧・種別フィルタ（画像 / PDF / その他）・検索・紐付け元アイテム確認・未参照ファイル整理

### 3.3 認証・セキュリティ・運用機能
- **認証（完全個人用・標準認証）**:
  - Web UI: ID + パスワードログイン（`password_hash` / `password_verify`）。PHP Session Cookie（`HttpOnly`, `Secure`, `SameSite=Lax`）＋ 状態変更系APIでの CSRF トークン検証（またはカスタムヘッダ + Origin/Referer 検証）。
  - 外部連携（AI-Memory 等）: APIキー認証（`Authorization: Bearer <token>`）。平文は発行時に1回のみ表示し、DB には `SHA-256` ハッシュを保存。スコープ（`read` / `write` / `sync`）および失効機能を持つ。
  - ブルートフォース対策: ログイン失敗を `login_attempts` で記録し、一定回数超過時は一時ロックアウト。
- **ファイル保護**:
  - `storage/`（SQLite DB・アップロードファイル）は公開ディレクトリ外に配置。
  - 添付ファイルはすべて認証必須エンドポイント（`GET /api/v1/attachments/{id}/file`）経由で配信し、`X-Content-Type-Options: nosniff` を付与。
  - 許可する拡張子・MIMEタイプをホワイトリスト管理（HTML/PHP/SVG等の実行系はインライン配信しない）。
- **データ保護・エクスポート**:
  - 全データの JSON エクスポート、メモ/日記の Markdown ZIP エクスポート。
  - SQLite 安全バックアップ（`VACUUM INTO` を使用したオンラインバックアップ）を管理画面または cron で定期実行。

---

## 4. AI-Memory 連携基盤仕様（暫定）

AI-Memory の実体・仕様は GitHub リポジトリ共有後に詳細を確定する。現段階では、**Push（SIGMA → AI-Memory）/ Pull（AI-Memory → SIGMA）/ 双方向同期** のいずれにも対応できるよう、以下の基盤を SIGMA 側に組み込む。

### 4.1 連携設計方針
1. **プライバシー制御（オプトイン／オプトアウト）**:
   - 各アイテムに `ai_sync_policy`（`default` / `include` / `exclude`）を持たせ、機密性の高いメモや個人情報（連絡先の一部等）を AI-Memory 連携対象から確実に除外できるようにする。
2. **変更追跡と差分同期**:
   - 全アイテムに単調増加の `sync_version` と UTC タイムスタンプ `updated_at`、および変更ログ `sync_events` を記録し、カーソルベースの差分取得（`since_version`）を可能にする。
3. **外部IDマッピングとループ防止**:
   - `external_mappings` テーブルで `SIGMA item_id` ⇔ `AI-Memory external_id` と最終同期時の `content_hash`（SHA-256）を保持し、重複登録や双方向同期時の無限ループを防ぐ。
4. **アダプター層分離**:
   - AI-Memory 固有の通信・ペイロード変換ロジックは `backend/src/Integrations/AiMemory/` に閉じ込め、SIGMA コアドメインを汚染しない。

### 4.2 想定する連携エンドポイント（SIGMA 側提供）
- `GET /api/v1/sync/changes?since_version={n}&limit={m}`: 差分アイテム一覧（作成・更新・削除）を取得
- `POST /api/v1/sync/import`: AI-Memory 側からの記憶・要約・抽出タスクの取り込み（冪等キー / `external_id` 対応）
- `GET /api/v1/ai/context`: AI 向けの現在コンテキスト（今日の予定・進行中タスク・最近の日記・ピン留めメモ・指定クエリ検索結果）を軽量JSON/Markdownで返却
- `POST /api/v1/integrations/ai-memory/sync`: 手動同期トリガー（定期実行は cron から同一ロジックを呼出）

### 4.3 GitHub リポジトリ共有後の確認チェックリスト
- [ ] AI-Memory の技術スタック・稼働場所（ローカル / クラウド / さくら / MCPサーバー）
- [ ] インターフェース形式（REST API / MCP / CLI / DB直接 / Git・Markdownファイル）
- [ ] 認証方式（APIキー / OAuth / ローカル無認証）
- [ ] 同期方向（SIGMA → AI-Memory 一方向 / 双方向）と競合解決ルール（Last-Write-Wins 等）
- [ ] データ粒度（アイテム単位 / セクションチャンク単位 / 要約・記憶抽出単位）

### 4.4 MCP サーバー（実装済み）

AI エージェントが SIGMA を直接操作するための MCP (Model Context Protocol) Streamable HTTP サーバー。
[towakey/ai-memory](https://github.com/towakey/ai-memory) の実装方式に準拠。

- **エンドポイント**: `POST /api/v1/mcp`（JSON-RPC 2.0: `initialize` / `ping` / `tools/list` / `tools/call`）。
  GET は SSE キープアライブ（共有サーバーで長時間占有しないよう約20秒で切断し再接続に任せる）。
- **認証**: Bearer APIキー必須（セッション不可）。ツールごとに `read` / `write` スコープを検証。
  Apache の CGI/FastCGI 環境で `Authorization` が落ちる対策として `.htaccess` で環境変数に引き回し、
  PHP 側は `HTTP_AUTHORIZATION` / `REDIRECT_HTTP_AUTHORIZATION` / `getallheaders()` の順に参照する。
- **ツール（13種）**: ダッシュボード・全文検索・一覧・詳細・タグ・日記読書き・CRUD・
  Inboxキャプチャ・タスク完了・習慣記録（`sigma_` プレフィックス）。
- **instructions**: `initialize` レスポンスに種別体系・Wikiリンク・運用ルールを日本語で同梱し、
  AI が追加設定なしで構造を理解できるようにする。
- **監査**: `mcp_sessions` テーブルにクライアント名・バージョン・接続時刻を記録。
- **stdio ブリッジ**: `backend/bin/mcp-bridge.php` が stdio 専用クライアントからの
  改行区切り JSON-RPC を HTTP に中継する（環境変数 `SIGMA_MCP_URL` / `SIGMA_API_KEY`）。

---

## 5. データベース設計（SQLite 3）

### 5.1 テーブル一覧
| テーブル名 | 役割 |
|---|---|
| `users` | オーナーアカウント（基本1レコード） |
| `api_keys` | 外部連携・AI-Memory用 Bearer トークン管理 |
| `login_attempts` | ログイン失敗回数・ロックアウト管理 |
| `items` | 統合エンティティ（全種別の本体） |
| `items_fts` | FTS5 全文検索仮想テーブル（`items` と同期） |
| `item_revisions` | メモ・日記の簡易変更履歴 |
| `tags` / `item_tags` | タグおよびアイテムとの多対多関連 |
| `item_links` | アイテム間の有向/双方向リンク |
| `attachments` / `item_attachments` | 添付ファイル実体メタデータとアイテム紐付け |
| `habit_logs` | 習慣の日次達成記録 |
| `external_mappings` | AI-Memory 等の外部システム ID・ハッシュ対応表 |
| `sync_events` | 差分同期用変更イベントログ（Outbox 兼用） |
| `app_settings` | アプリ設定（KVストア） |
| `mcp_sessions` | MCP クライアント接続の監査ログ |

### 5.2 主要テーブル DDL 案

```sql
PRAGMA foreign_keys = ON;

CREATE TABLE users (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    username        TEXT NOT NULL UNIQUE,
    password_hash   TEXT NOT NULL,
    display_name    TEXT NOT NULL DEFAULT 'Owner',
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);

CREATE TABLE api_keys (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    name            TEXT NOT NULL,
    key_prefix      TEXT NOT NULL,              -- 表示用先頭数文字
    key_hash        TEXT NOT NULL UNIQUE,       -- SHA-256
    scopes          TEXT NOT NULL DEFAULT 'read', -- 例: 'read,write,sync'
    last_used_at    TEXT,
    revoked_at      TEXT,
    created_at      TEXT NOT NULL
);

CREATE TABLE login_attempts (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    ip_address      TEXT NOT NULL,
    username        TEXT NOT NULL,
    attempted_at    TEXT NOT NULL,
    succeeded       INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE items (
    id              TEXT PRIMARY KEY,           -- ULID / UUID v7
    type            TEXT NOT NULL CHECK (type IN (
                        'inbox', 'note', 'journal', 'task', 'event', 'habit', 'contact', 'bookmark'
                    )),
    title           TEXT NOT NULL DEFAULT '',
    body            TEXT NOT NULL DEFAULT '',   -- Markdown
    status          TEXT NOT NULL DEFAULT 'active', -- active / todo / doing / done / canceled / archived
    priority        INTEGER NOT NULL DEFAULT 0, -- 0:なし, 1:低, 2:中, 3:高
    pinned          INTEGER NOT NULL DEFAULT 0,
    url             TEXT,                       -- bookmark / 参照URL
    journal_date    TEXT,                       -- YYYY-MM-DD (journal用)
    start_at        TEXT,                       -- ISO8601 UTC (event用)
    end_at          TEXT,                       -- ISO8601 UTC (event用)
    due_at          TEXT,                       -- ISO8601 UTC (task用)
    completed_at    TEXT,                       -- ISO8601 UTC (task用)
    parent_id       TEXT REFERENCES items(id) ON DELETE SET NULL,
    metadata_json   TEXT NOT NULL DEFAULT '{}', -- 種別固有項目（連絡先属性・習慣頻度・OGP等）
    ai_sync_policy  TEXT NOT NULL DEFAULT 'default' CHECK (ai_sync_policy IN ('default', 'include', 'exclude')),
    sync_version    INTEGER NOT NULL DEFAULT 1,
    deleted_at      TEXT,                       -- 論理削除日時
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);

CREATE INDEX idx_items_type_status ON items(type, status) WHERE deleted_at IS NULL;
CREATE INDEX idx_items_due_at ON items(due_at) WHERE deleted_at IS NULL AND due_at IS NOT NULL;
CREATE INDEX idx_items_start_at ON items(start_at) WHERE deleted_at IS NULL AND start_at IS NOT NULL;
CREATE UNIQUE INDEX idx_items_journal_date ON items(journal_date) WHERE type = 'journal' AND deleted_at IS NULL;
CREATE INDEX idx_items_updated_at ON items(updated_at);
CREATE INDEX idx_items_sync_version ON items(sync_version);

-- 全文検索 (FTS5)
-- 日本語検索精度向上のため、PHP側で簡易バイグラム/分かち書きトークンを search_text に併記する方式を推奨
CREATE VIRTUAL TABLE items_fts USING fts5(
    item_id UNINDEXED,
    title,
    body,
    metadata_text,
    tokenize = 'unicode61'
);

CREATE TABLE item_revisions (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    item_id         TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    title           TEXT NOT NULL,
    body            TEXT NOT NULL,
    metadata_json   TEXT NOT NULL,
    created_at      TEXT NOT NULL
);
CREATE INDEX idx_item_revisions_item ON item_revisions(item_id, created_at DESC);

CREATE TABLE tags (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    name            TEXT NOT NULL UNIQUE,
    color           TEXT NOT NULL DEFAULT '#64748b',
    created_at      TEXT NOT NULL
);

CREATE TABLE item_tags (
    item_id         TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    tag_id          INTEGER NOT NULL REFERENCES tags(id) ON DELETE CASCADE,
    PRIMARY KEY (item_id, tag_id)
);

CREATE TABLE item_links (
    source_id       TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    target_id       TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    relation_type   TEXT NOT NULL DEFAULT 'related', -- related / reference / blocks / mentions
    created_at      TEXT NOT NULL,
    PRIMARY KEY (source_id, target_id, relation_type)
);
CREATE INDEX idx_item_links_target ON item_links(target_id);

CREATE TABLE attachments (
    id              TEXT PRIMARY KEY,           -- ULID / UUID v7
    original_name   TEXT NOT NULL,
    stored_name     TEXT NOT NULL UNIQUE,       -- UUID + 安全拡張子
    mime_type       TEXT NOT NULL,
    size_bytes      INTEGER NOT NULL,
    sha256          TEXT NOT NULL,
    created_at      TEXT NOT NULL
);

CREATE TABLE item_attachments (
    item_id         TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    attachment_id   TEXT NOT NULL REFERENCES attachments(id) ON DELETE CASCADE,
    sort_order      INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (item_id, attachment_id)
);

CREATE TABLE habit_logs (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    item_id         TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    logged_date     TEXT NOT NULL,              -- YYYY-MM-DD (ローカル日付)
    value           REAL NOT NULL DEFAULT 1,    -- 達成=1 または回数・分数
    note            TEXT NOT NULL DEFAULT '',
    created_at      TEXT NOT NULL,
    UNIQUE (item_id, logged_date)
);
CREATE INDEX idx_habit_logs_date ON habit_logs(logged_date);

CREATE TABLE external_mappings (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    provider        TEXT NOT NULL,              -- 例: 'ai-memory'
    item_id         TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    external_id     TEXT NOT NULL,
    content_hash    TEXT NOT NULL,
    sync_status     TEXT NOT NULL DEFAULT 'synced', -- synced / pending / conflict / error
    last_synced_at  TEXT NOT NULL,
    UNIQUE (provider, item_id),
    UNIQUE (provider, external_id)
);

CREATE TABLE sync_events (
    seq             INTEGER PRIMARY KEY AUTOINCREMENT,
    item_id         TEXT NOT NULL,
    event_type      TEXT NOT NULL CHECK (event_type IN ('created', 'updated', 'deleted')),
    occurred_at     TEXT NOT NULL
);

CREATE TABLE app_settings (
    key             TEXT PRIMARY KEY,
    value_json      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);
```

### 5.3 種別ごとの `metadata_json` 構造例
- **`contact`**: `{ "kana": "やまだたろう", "organization": "株式会社XX", "role": "開発部長", "emails": ["..."], "phones": ["..."], "links": [{"label": "X", "url": "..."}], "birthday": "1990-01-01" }`
- **`bookmark`**: `{ "site_name": "...", "og_description": "...", "is_read": false, "favicon_url": "..." }`
- **`habit`**: `{ "frequency": "daily", "target_days": [1,2,3,4,5], "target_value": 1, "unit": "回" }`
- **`event`**: `{ "all_day": false, "location": "渋谷", "calendar_color": "#3b82f6" }`

---

## 6. REST API 設計概要

ベースURL: `/api/v1`  
レスポンス形式: `application/json; charset=utf-8`

### 6.1 認証・アカウント
- `POST /auth/login` — ログイン（セッション発行 + CSRFトークン返却）
- `POST /auth/logout` — ログアウト
- `GET /auth/me` — ログイン状態・ユーザー情報取得
- `PUT /auth/password` — パスワード変更
- `GET /api-keys` / `POST /api-keys` / `DELETE /api-keys/{id}` — APIキー管理

### 6.2 統合アイテム・検索・ダッシュボード
- `GET /dashboard` — 今日の予定・期限タスク・習慣状況・Inbox件数・ピン留め・最近更新
- `GET /items` — 一覧取得（クエリ: `type`, `status`, `tag`, `q`, `pinned`, `from`, `to`, `include_deleted`, `sort`, `limit`, `cursor`）
- `POST /items` — アイテム新規作成
- `GET /items/{id}` — 詳細取得（タグ・双方向リンク・添付ファイル含む）
- `PATCH /items/{id}` — 部分更新（種別変換・ステータス変更・ピン留め等も含む）
- `DELETE /items/{id}` — 論理削除（`?force=1` で完全削除）
- `POST /items/{id}/restore` — ゴミ箱から復元
- `GET /items/{id}/revisions` — リビジョン一覧取得
- `GET /search?q=...` — 横断全文検索（ハイライト抜粋付き）

### 6.3 ドメイン補助
- `GET /journals/{date}` / `PUT /journals/{date}` — 日付指定で日記取得・作成更新
- `POST /habits/{id}/logs` / `DELETE /habits/{id}/logs/{date}` — 習慣達成記録のトグル/更新
- `GET /habits/{id}/stats` — ストリーク・達成率取得
- `POST /bookmarks/fetch-meta` — URLのタイトル・OGP取得（SSRF保護付き）
- `GET /tags` / `POST /tags` / `PATCH /tags/{id}` / `DELETE /tags/{id}` — タグ管理
- `POST /items/{id}/links` / `DELETE /items/{id}/links/{targetId}` — アイテム間リンク操作
- `POST /attachments` / `GET /attachments` / `GET /attachments/{id}/file` / `DELETE /attachments/{id}` — ファイル管理

### 6.4 AI-Memory 連携・データ管理
- `GET /sync/changes` — 差分変更取得
- `POST /sync/import` — 外部記憶の取り込み
- `GET /ai/context` — AI向け統合コンテキスト取得
- `GET /export/json` / `GET /export/markdown` — エクスポート
- `POST /admin/backup` — SQLite バックアップ実行

---

## 7. 画面構成（SPA）

PC では左サイドバー＋メインペイン、スマートフォンではボトムナビ＋ドロワー構成を基本とする。

1. **ログイン画面 (`/login`)**
2. **ダッシュボード (`/`)**: クイックキャプチャ入力、今日の予定、今日のタスク、今日の習慣ワンタップチェック、ピン留め、最近の更新
3. **Inbox (`/inbox`)**: 未整理メモの高速トリアージ（メモ化 / タスク化 / ブックマーク化 / 削除）
4. **メモ・ナレッジ (`/notes`, `/notes/:id`)**: リスト＋Markdownエディタ、バックリンク・添付表示
5. **日記 (`/journal`, `/journal/:date`)**: カレンダー＋デイリーエディタ＋当日の活動サマリー
6. **タスク・予定・習慣 (`/tasks`, `/calendar`, `/habits`)**: 期限フィルタ・カレンダー・ストリーク管理
7. **連絡先・ブックマーク・ファイル (`/contacts`, `/bookmarks`, `/files`)**: 一覧・検索・詳細パネル
8. **グローバル検索モーダル (`Ctrl/Cmd + K`)**: 全種別をキーボード操作で即座に検索・ジャンプ
9. **設定 (`/settings`)**: パスワード変更、APIキー管理、AI-Memory連携設定、エクスポート・バックアップ

---

## 8. 開発フェーズ計画

### Phase 1: 基盤・Core MVP
- SQLite マイグレーション基盤、PHP REST API コア（ルーター、認証、エラーハンドリング、CSRF、APIキー）
- `items` CRUD + `tags` + `items_fts`（日本語検索対応）
- SPA 骨格（ログイン、レイアウト、ダッシュボード、クイックキャプチャ、メモ・日記、ブックマーク、グローバル検索）
- さくらのレンタルサーバーへの初回デプロイ・動作確認

### Phase 2: ドメイン拡張（タスク・習慣・連絡先・ファイル・リンク）
- タスク・予定（簡易カレンダー）・習慣（`habit_logs`・ストリーク）
- 連絡先管理、添付ファイルアップロード＆認証付き配信
- アイテム間リンク（双方向バックリンク）、簡易リビジョン、JSON/Markdown エクスポート

### Phase 3: AI-Memory 連携
- AI-Memory リポジトリ確認・連携仕様確定
- `Integrations/AiMemory/` アダプター実装、差分同期・AIコンテキストAPI・cron連携

### Phase 4: 運用強化・UX改善
- PWA 対応（スマホホーム画面追加・オフライン閲覧キャッシュ）
- cron による SQLite 自動世代バックアップ
- パフォーマンス・UI細部改善

---

## 9. さくらレンタルサーバー固有の注意点・制約

1. **日本語全文検索**: SQLite 標準の FTS5 `unicode61` トークナイザは英語のようなスペース区切り前提のため、日本語部分一致に弱い。保存時に PHP 側でテキストから 2-gram（バイグラム）列を生成して `items_fts` へ格納し、検索クエリも同様に 2-gram 化して検索する方式（外部拡張不要・PHP単体で完結）を採用する。
2. **アップロードサイズ**: さくらの PHP 設定（`upload_max_filesize` / `post_max_size`）を確認し、アプリ側でも上限（例: 1ファイル 10MB〜20MB）を明示制御する。
3. **非同期処理**: バックグラウンドワーカーは常駐できないため、AI-Memory への同期やバックアップ等の重い処理は cron（例: 5分〜1時間おき）または画面からの明示実行で行う。
4. **SQLite 権限と配置**: `storage/` は公開ディレクトリ（`www/`）より上位に配置し、Web から直接ダウンロードされないことを本番デプロイ時に必ず確認する。
