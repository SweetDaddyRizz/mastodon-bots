-- The logs page filters by event type and by failures, then takes the newest
-- 200 rows. Pairing each filter column with `id DESC` lets one index serve both
-- the lookup and the ordering, so the query stops walking the whole table (and
-- its large activity_json payloads) to find the tail.
CREATE INDEX IF NOT EXISTS idx_log_activity_type ON activities_log(activity_type, id DESC);
CREATE INDEX IF NOT EXISTS idx_log_status        ON activities_log(status, id DESC);
