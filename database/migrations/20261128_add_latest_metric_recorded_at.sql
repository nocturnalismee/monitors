ALTER TABLE servers
    ADD COLUMN latest_metric_recorded_at DATETIME NULL AFTER latest_metric_id;

UPDATE servers s
JOIN metrics m ON m.id = s.latest_metric_id
SET s.latest_metric_recorded_at = m.recorded_at
WHERE s.latest_metric_id IS NOT NULL
  AND s.latest_metric_recorded_at IS NULL;
