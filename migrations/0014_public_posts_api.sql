-- GET /api/public/posts lets other services read a bot's public posts without
-- its password. Readers poll it with changed_since, which matches a post on
-- whichever of published_at, updated_at or deleted_at moved past the cursor.
CREATE INDEX IF NOT EXISTS idx_posts_account_updated ON posts(account_id, updated_at);
CREATE INDEX IF NOT EXISTS idx_posts_account_deleted ON posts(account_id, deleted_at);

-- Fixed-window request counters for unauthenticated endpoints, one row per
-- client per window. `bucket` is a hash of the client address, never the
-- address itself.
CREATE TABLE IF NOT EXISTS public_rate_limits (
    bucket       TEXT    PRIMARY KEY,
    window_start INTEGER NOT NULL,
    hits         INTEGER NOT NULL DEFAULT 0
);
