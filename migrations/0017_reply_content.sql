-- Keep what a remote reply says and who wrote it, so the post page can show
-- it. content_text is plain text (never the remote HTML); NULL means the
-- reply arrived before this was stored, and bin/fetch_replies.php fills it in.
ALTER TABLE replies ADD COLUMN content_text TEXT;
ALTER TABLE replies ADD COLUMN summary TEXT NOT NULL DEFAULT '';
ALTER TABLE replies ADD COLUMN language TEXT NOT NULL DEFAULT '';
ALTER TABLE replies ADD COLUMN url TEXT NOT NULL DEFAULT '';
ALTER TABLE replies ADD COLUMN attachment_count INTEGER NOT NULL DEFAULT 0;
ALTER TABLE replies ADD COLUMN published_at TEXT;
ALTER TABLE replies ADD COLUMN updated_at TEXT;
ALTER TABLE replies ADD COLUMN actor_name TEXT NOT NULL DEFAULT '';
ALTER TABLE replies ADD COLUMN actor_handle TEXT NOT NULL DEFAULT '';
ALTER TABLE replies ADD COLUMN actor_url TEXT NOT NULL DEFAULT '';
