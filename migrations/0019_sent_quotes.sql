-- Quotes our bots made of posts on other servers (quotes is the ones they
-- received), and whether the quoted author approved them (FEP-044f). quoted_id
-- is the quoted post's canonical id, activity_id our QuoteRequest's id, which
-- the answer names, and stamp_url the author's QuoteAuthorization once given.
-- state is pending, accepted or rejected (refused, or approved and withdrawn).
CREATE TABLE IF NOT EXISTS sent_quotes (
    post_id      INTEGER PRIMARY KEY REFERENCES posts(id) ON DELETE CASCADE,
    quoted_id    TEXT    NOT NULL,
    author_uri   TEXT    NOT NULL,
    author_inbox TEXT    NOT NULL DEFAULT '',
    activity_id  TEXT    NOT NULL UNIQUE,
    state        TEXT    NOT NULL DEFAULT 'pending',
    stamp_url    TEXT    NOT NULL DEFAULT '',
    created_at   TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_sent_quotes_stamp ON sent_quotes(stamp_url);
