ALTER TABLE alert_delivery_queue
    ADD COLUMN failed_at DATETIME NULL AFTER delivered_at,
    ADD INDEX idx_alert_queue_terminal (failed_at, delivered_at, available_at);
