-- Allow relays to be parked as 'dead' when their inbox has stopped responding
-- for the whole grace period. The row is kept rather than deleted so the relay
-- stays visible in settings and can be revived by re-saving it.
CREATE TABLE IF NOT EXISTS relays_new (
    id                 INTEGER PRIMARY KEY AUTOINCREMENT,
    inbox_url          TEXT    NOT NULL,
    account_id         INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    state              TEXT    NOT NULL DEFAULT 'pending' CHECK(state IN ('pending','accepted','rejected','dead')),
    follow_activity_id TEXT    NOT NULL DEFAULT '',
    created_at         TEXT    NOT NULL DEFAULT (datetime('now')),
    UNIQUE(inbox_url, account_id)
);

INSERT INTO relays_new (id, inbox_url, account_id, state, follow_activity_id, created_at)
    SELECT id, inbox_url, account_id, state, follow_activity_id, created_at FROM relays;

DROP TABLE relays;
ALTER TABLE relays_new RENAME TO relays;

CREATE INDEX IF NOT EXISTS idx_relays_account_id ON relays(account_id);
