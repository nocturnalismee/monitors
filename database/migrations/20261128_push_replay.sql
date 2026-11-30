CREATE TABLE IF NOT EXISTS push_replay (
    server_id INT NOT NULL,
    signature_hash CHAR(64) NOT NULL,
    expires_at DATETIME NOT NULL,
    PRIMARY KEY (server_id, signature_hash),
    INDEX idx_push_replay_expires (expires_at)
) ENGINE=InnoDB;
