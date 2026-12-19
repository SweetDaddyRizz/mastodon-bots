-- Boosts our bots have made (boosts is the ones they received). object_id is
-- the boosted post's canonical id, activity_id our Announce's id, which a later
-- Undo names. post_id is set when the post is on this server; its text is then
-- read from posts. A remote post's text and author are kept here, as plain
-- text like replies, so the bot's profile can show it.
CREATE TABLE IF NOT EXISTS sent_boosts (
    id               INTEGER PRIMARY KEY AUTOINCREMENT,
    account_id       INTEGER NOT NULL REFERENCES accounts(id) ON DELETE CASCADE,
    object_id        TEXT    NOT NULL,
    activity_id      TEXT    NOT NULL UNIQUE,
    post_id          INTEGER REFERENCES posts(id) ON DELETE CASCADE,
    author_uri       TEXT    NOT NULL,
    content_text     TEXT,
    summary          TEXT    NOT NULL DEFAULT '',
    language         TEXT    NOT NULL DEFAULT '',
    url              TEXT    NOT NULL DEFAULT '',
    attachment_count INTEGER NOT NULL DEFAULT 0,
    published_at     TEXT,
    updated_at       TEXT,
    actor_name       TEXT    NOT NULL DEFAULT '',
    actor_handle     TEXT    NOT NULL DEFAULT '',
    actor_url        TEXT    NOT NULL DEFAULT '',
    created_at       TEXT    NOT NULL DEFAULT (datetime('now')),
    UNIQUE(account_id, object_id)
);

CREATE INDEX IF NOT EXISTS idx_sent_boosts_account ON sent_boosts(account_id, created_at);
CREATE INDEX IF NOT EXISTS idx_sent_boosts_object  ON sent_boosts(object_id);
