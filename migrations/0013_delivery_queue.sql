-- Fan-out delivery used to run inside the request that triggered it: an account
-- with 47 distinct follower inboxes blocked the admin page for up to 47 × the
-- 15s delivery timeout, and a failed inbox was only retried by hand. Queue the
-- fan-out instead and let bin/queue.php drain it every minute.
--
-- `log_id` points at the activities_log row created up front, so the Logs page
-- and replay_failed_deliveries() keep working unchanged: the drainer writes the
-- outcome back onto that same row rather than adding new ones.
CREATE TABLE IF NOT EXISTS delivery_queue (
    id              INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id      INTEGER NOT NULL,
    log_id          INTEGER NOT NULL,
    inbox           TEXT    NOT NULL,
    activity_type   TEXT    NOT NULL DEFAULT 'Activity',
    body            TEXT    NOT NULL,
    attempts        INTEGER NOT NULL DEFAULT 0,
    next_attempt_at TEXT    NOT NULL DEFAULT (datetime('now')),
    claimed_at      TEXT,
    claim_token     TEXT,
    created_at      TEXT    NOT NULL DEFAULT (datetime('now'))
);

-- The drainer's only hot query: due rows, oldest first.
CREATE INDEX IF NOT EXISTS idx_delivery_queue_due ON delivery_queue(next_attempt_at, id);

-- Concurrent bin/queue.php runs; see queue_max_workers().
INSERT OR IGNORE INTO settings(key, value) VALUES ('queue_max_workers', '3');
