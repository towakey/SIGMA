-- SIGMA 初期スキーマ (SQLite 3)

CREATE TABLE IF NOT EXISTS schema_migrations (
    version     INTEGER PRIMARY KEY,
    applied_at  TEXT NOT NULL
);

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
    key_prefix      TEXT NOT NULL,
    key_hash        TEXT NOT NULL UNIQUE,
    scopes          TEXT NOT NULL DEFAULT 'read',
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
CREATE INDEX idx_login_attempts_ip ON login_attempts(ip_address, attempted_at);

CREATE TABLE items (
    id              TEXT PRIMARY KEY,
    type            TEXT NOT NULL CHECK (type IN (
                        'inbox', 'note', 'journal', 'task', 'event', 'habit', 'contact', 'bookmark'
                    )),
    title           TEXT NOT NULL DEFAULT '',
    body            TEXT NOT NULL DEFAULT '',
    status          TEXT NOT NULL DEFAULT 'active',
    priority        INTEGER NOT NULL DEFAULT 0,
    pinned          INTEGER NOT NULL DEFAULT 0,
    url             TEXT,
    journal_date    TEXT,
    start_at        TEXT,
    end_at          TEXT,
    due_at          TEXT,
    completed_at    TEXT,
    parent_id       TEXT REFERENCES items(id) ON DELETE SET NULL,
    metadata_json   TEXT NOT NULL DEFAULT '{}',
    ai_sync_policy  TEXT NOT NULL DEFAULT 'default' CHECK (ai_sync_policy IN ('default', 'include', 'exclude')),
    sync_version    INTEGER NOT NULL DEFAULT 1,
    deleted_at      TEXT,
    created_at      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);

CREATE INDEX idx_items_type_status ON items(type, status) WHERE deleted_at IS NULL;
CREATE INDEX idx_items_due_at ON items(due_at) WHERE deleted_at IS NULL AND due_at IS NOT NULL;
CREATE INDEX idx_items_start_at ON items(start_at) WHERE deleted_at IS NULL AND start_at IS NOT NULL;
CREATE UNIQUE INDEX idx_items_journal_date ON items(journal_date) WHERE type = 'journal' AND deleted_at IS NULL;
CREATE INDEX idx_items_updated_at ON items(updated_at);
CREATE INDEX idx_items_sync_version ON items(sync_version);
CREATE INDEX idx_items_type_updated ON items(type, updated_at) WHERE deleted_at IS NULL;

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
CREATE INDEX idx_item_tags_tag ON item_tags(tag_id);

CREATE TABLE item_links (
    source_id       TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    target_id       TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    relation_type   TEXT NOT NULL DEFAULT 'related',
    created_at      TEXT NOT NULL,
    PRIMARY KEY (source_id, target_id, relation_type)
);
CREATE INDEX idx_item_links_target ON item_links(target_id);

CREATE TABLE attachments (
    id              TEXT PRIMARY KEY,
    original_name   TEXT NOT NULL,
    stored_name     TEXT NOT NULL UNIQUE,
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
    logged_date     TEXT NOT NULL,
    value           REAL NOT NULL DEFAULT 1,
    note            TEXT NOT NULL DEFAULT '',
    created_at      TEXT NOT NULL,
    UNIQUE (item_id, logged_date)
);
CREATE INDEX idx_habit_logs_date ON habit_logs(logged_date);

CREATE TABLE external_mappings (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    provider        TEXT NOT NULL,
    item_id         TEXT NOT NULL REFERENCES items(id) ON DELETE CASCADE,
    external_id     TEXT NOT NULL,
    content_hash    TEXT NOT NULL,
    sync_status     TEXT NOT NULL DEFAULT 'synced',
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
CREATE INDEX idx_sync_events_item ON sync_events(item_id, seq);

CREATE TABLE app_settings (
    key             TEXT PRIMARY KEY,
    value_json      TEXT NOT NULL,
    updated_at      TEXT NOT NULL
);
