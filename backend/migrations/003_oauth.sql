-- OAuth 2.0 サーバー（MCP クライアント向け Authorization Code + PKCE + RFC7591 DCR）

CREATE TABLE IF NOT EXISTS oauth_clients (
    client_id       TEXT PRIMARY KEY,
    client_name     TEXT,
    redirect_uris   TEXT NOT NULL,  -- JSON array
    created_at      TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS oauth_codes (
    code            TEXT PRIMARY KEY,
    client_id       TEXT NOT NULL,
    redirect_uri    TEXT NOT NULL,
    code_challenge  TEXT,
    expires_at      TEXT NOT NULL
);

CREATE TABLE IF NOT EXISTS oauth_tokens (
    token           TEXT PRIMARY KEY,
    client_id       TEXT,
    created_at      TEXT NOT NULL
);
