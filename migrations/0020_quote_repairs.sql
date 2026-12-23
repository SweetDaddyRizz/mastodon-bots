-- Quotes the queue runner still has to put right (repair_quotes()): those sent
-- before quotes carried approval, listed once here, and new ones whose quoted
-- post could not be looked up. A row goes when its quote is dealt with.
CREATE TABLE IF NOT EXISTS quote_repairs (
    post_id         INTEGER PRIMARY KEY REFERENCES posts(id) ON DELETE CASCADE,
    attempts        INTEGER NOT NULL DEFAULT 0,
    next_attempt_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

INSERT OR IGNORE INTO quote_repairs (post_id)
SELECT id FROM posts WHERE quote_url != '' AND deleted_at IS NULL AND visibility != 'direct';
