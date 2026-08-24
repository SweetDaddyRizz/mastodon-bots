-- Per-inbox delivery health, used to retire followers on servers that have
-- stopped accepting deliveries (dead domain, 404 inbox, permanently broken 5xx).
-- A row exists only while an inbox is in a failing streak: the first successful
-- delivery deletes it, so `first_failure_at` is always the start of the current
-- unbroken streak.
CREATE TABLE IF NOT EXISTS inbox_health (
    inbox_url        TEXT    PRIMARY KEY NOT NULL,
    first_failure_at TEXT    NOT NULL DEFAULT (datetime('now')),
    last_failure_at  TEXT    NOT NULL DEFAULT (datetime('now')),
    failure_count    INTEGER NOT NULL DEFAULT 0,
    last_error       TEXT    NOT NULL DEFAULT ''
);

CREATE INDEX IF NOT EXISTS idx_inbox_health_first_failure ON inbox_health(first_failure_at);

INSERT OR IGNORE INTO settings(key, value) VALUES ('dead_inbox_days', '7');
