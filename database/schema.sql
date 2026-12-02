CREATE TABLE IF NOT EXISTS scans (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    site_url VARCHAR(2048) NOT NULL,
    domain VARCHAR(255) NOT NULL,
    timeline_hours INT UNSIGNED NOT NULL,
    keyword VARCHAR(255) NOT NULL DEFAULT '',
    result_count INT UNSIGNED NOT NULL DEFAULT 0,
    sitemaps_checked INT UNSIGNED NOT NULL DEFAULT 0,
    urls_found INT UNSIGNED NOT NULL DEFAULT 0,
    status ENUM('running', 'completed', 'failed', 'stopped') NOT NULL DEFAULT 'completed',
    phase VARCHAR(20) DEFAULT NULL,
    titles_done INT UNSIGNED NOT NULL DEFAULT 0,
    error_message VARCHAR(500) DEFAULT NULL,
    stop_requested TINYINT(1) NOT NULL DEFAULT 0,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    date_from DATE DEFAULT NULL,
    date_to DATE DEFAULT NULL,
    PRIMARY KEY (id),
    KEY idx_scans_domain_created (domain, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS pages (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    scan_id BIGINT UNSIGNED NOT NULL,
    domain VARCHAR(255) NOT NULL,
    url TEXT NOT NULL,
    title TEXT DEFAULT NULL,
    lastmod VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY idx_pages_scan (scan_id),
    KEY idx_pages_domain (domain),
    CONSTRAINT fk_pages_scan FOREIGN KEY (scan_id) REFERENCES scans (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
