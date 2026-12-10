CREATE TABLE IF NOT EXISTS defter_rewards (
    defter_id INT NOT NULL PRIMARY KEY,
    title VARCHAR(200) NOT NULL,
    description TEXT NOT NULL,
    enabled TINYINT NOT NULL DEFAULT 0,
    updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    FOREIGN KEY (defter_id) REFERENCES defters(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defter_reward_codes (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    defter_id INT NOT NULL,
    code VARCHAR(200) NOT NULL,
    code_hash CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uq_defter_reward_code (code_hash),
    KEY idx_defter_reward_stock (defter_id, id),
    FOREIGN KEY (defter_id) REFERENCES defters(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS defter_completions (
    defter_id INT NOT NULL,
    user_id INT NOT NULL,
    reward_title VARCHAR(200) NOT NULL,
    reward_description TEXT NOT NULL,
    code_id BIGINT UNSIGNED DEFAULT NULL,
    completed_at TIMESTAMP(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    assigned_at DATETIME(6) DEFAULT NULL,
    PRIMARY KEY (defter_id, user_id),
    UNIQUE KEY uq_defter_completion_code (code_id),
    KEY idx_defter_reward_waiting (defter_id, code_id, completed_at),
    FOREIGN KEY (defter_id) REFERENCES defters(id) ON DELETE CASCADE,
    FOREIGN KEY (code_id) REFERENCES defter_reward_codes(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
