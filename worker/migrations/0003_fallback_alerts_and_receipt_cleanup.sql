-- Apply once to an existing database before deploying the Worker with backup forwarding and alerts.
-- Fresh databases use schema.sql. Accepted spool rows and recipients are untouched.
CREATE TRIGGER IF NOT EXISTS capacity_after_delete AFTER DELETE ON spool BEGIN UPDATE counters SET used = used - OLD.bytes WHERE id = 1; END;
CREATE TABLE IF NOT EXISTS fallback_log (id INTEGER PRIMARY KEY, reason TEXT NOT NULL, recipient TEXT NOT NULL, created_at INTEGER NOT NULL, alerted INTEGER NOT NULL DEFAULT 0);
CREATE TABLE IF NOT EXISTS alert_state (id INTEGER PRIMARY KEY CHECK (id = 1), last_sent_at INTEGER NOT NULL DEFAULT 0, last_key TEXT NOT NULL DEFAULT '');
