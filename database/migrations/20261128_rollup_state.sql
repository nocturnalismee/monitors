-- Rollup watermark (P1-5).
--
-- Records, per rollup level, how far raw data has been aggregated into
-- metrics_history. retention_drop_metrics_partitions() may only reclaim data
-- below a cutoff once the rollup for that cutoff has actually run; the
-- watermark is the evidence. Without it, a pmin reclaim could delete raw
-- metrics that were never rolled up.
--
-- Only bucket_seconds = 300 gates the pmin reclaim (raw metrics -> 5m history).
-- Rows for 3600/86400 are recorded for observability only: their cutoffs are
-- older by design and must not block reclaim.

CREATE TABLE IF NOT EXISTS rollup_state (
    bucket_seconds INT NOT NULL PRIMARY KEY,
    last_recorded_at DATETIME NOT NULL,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;
