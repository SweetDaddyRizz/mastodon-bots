-- Replay protection: remember the id of every inbound activity we have
-- processed, so a captured signed request cannot be replayed within the
-- accepted clock-skew window.
CREATE TABLE IF NOT EXISTS seen_activities (
    activity_id TEXT    NOT NULL PRIMARY KEY,
    created_at  TEXT    NOT NULL DEFAULT (datetime('now'))
);

CREATE INDEX IF NOT EXISTS idx_seen_activities_created
    ON seen_activities(created_at);
