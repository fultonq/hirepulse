-- Indexes for time-series reporting (/api/reports/analytics).
-- MySQL has no "ADD INDEX IF NOT EXISTS"; the migrator treats "duplicate key name" (1061)
-- as already applied, so these statements stay safe to re-run after a partial failure.

ALTER TABLE candidates ADD INDEX idx_candidates_created (created_at);

ALTER TABLE candidates ADD INDEX idx_candidates_source (source);

ALTER TABLE stage_events ADD INDEX idx_stage_events_to_stage_entered (to_stage, entered_at);

ALTER TABLE stage_events ADD INDEX idx_stage_events_from_stage_entered (from_stage, entered_at);

ALTER TABLE positions ADD INDEX idx_positions_created (created_at);
