-- Track remote replies to local posts (parallel to likes/boosts/quotes).
-- object_id is the reply Note's id, which is what a later Delete names.
-- Local replies are counted straight from posts.in_reply_to_id instead.
CREATE TABLE IF NOT EXISTS replies (
    id         INTEGER PRIMARY KEY AUTOINCREMENT,
    post_id    INTEGER NOT NULL REFERENCES posts(id) ON DELETE CASCADE,
    actor_uri  TEXT    NOT NULL,
    object_id  TEXT    NOT NULL UNIQUE,
    created_at TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_replies_post_id ON replies(post_id);
CREATE INDEX IF NOT EXISTS idx_posts_in_reply_to_id ON posts(in_reply_to_id);
