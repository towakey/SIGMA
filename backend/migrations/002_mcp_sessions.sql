-- MCP セッション記録（どのAIクライアントが接続したかの監査用）

CREATE TABLE IF NOT EXISTS mcp_sessions (
    session_id      TEXT PRIMARY KEY,
    client_name     TEXT,
    client_version  TEXT,
    created_at      TEXT NOT NULL
);
