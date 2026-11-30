CREATE TABLE IF NOT EXISTS ingest_dedup (
    server_id INT NOT NULL,
    sample_id CHAR(64) NOT NULL,
    received_at DATETIME NOT NULL,
    PRIMARY KEY (server_id, sample_id),
    INDEX idx_ingest_dedup_received (received_at)
) ENGINE=InnoDB;