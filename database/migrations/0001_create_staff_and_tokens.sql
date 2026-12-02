-- Staff accounts for the admin panel, login tokens and login rate limits.
-- Every staff account is an administrator with access to everything (owner decision 2026-12-01), so there are no roles.

CREATE TABLE staff_users (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name          VARCHAR(120) NOT NULL,
    email         VARCHAR(190) NOT NULL,
    password_hash VARCHAR(255) NOT NULL,
    is_active     TINYINT(1)   NOT NULL DEFAULT 1,
    last_login_at DATETIME     NULL,
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY staff_users_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Login tokens: staff now, customers later (user_type). Only a SHA-256 hash of each token is stored; the token itself
-- is given to the website once.
CREATE TABLE auth_tokens (
    id           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    user_type    VARCHAR(20)     NOT NULL,
    user_id      INT UNSIGNED    NOT NULL,
    token_hash   CHAR(64)        NOT NULL,
    expires_at   DATETIME        NOT NULL,
    last_used_at DATETIME        NULL,
    ip_address   VARCHAR(45)     NULL,
    user_agent   VARCHAR(255)    NULL,
    created_at   DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY auth_tokens_hash (token_hash),
    KEY auth_tokens_user (user_type, user_id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Attempts per bucket (e.g. logins per IP address) in a fixed time window: App\Core\RateLimiter.
CREATE TABLE rate_limits (
    bucket       VARCHAR(190) NOT NULL,
    hits         INT UNSIGNED NOT NULL,
    window_start DATETIME     NOT NULL,
    PRIMARY KEY (bucket)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
