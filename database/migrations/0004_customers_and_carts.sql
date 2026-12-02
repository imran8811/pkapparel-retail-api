-- Customer accounts and carts (owner decisions 2026-12-02): customers sign up with their email and a password, and can
-- also order without an account (checkout comes next). Login sessions reuse auth_tokens with user_type 'customer'.

CREATE TABLE customers (
    id                INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email             VARCHAR(190) NOT NULL,
    password_hash     VARCHAR(255) NOT NULL,
    name              VARCHAR(120) NOT NULL,
    email_verified_at DATETIME     NULL,
    -- active, or blocked by staff
    status            VARCHAR(20)  NOT NULL DEFAULT 'active',
    last_login_at     DATETIME     NULL,
    created_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at        DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY customers_email (email)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Delivery addresses in Pakistan; the one chosen at checkout will be copied into the order.
CREATE TABLE customer_addresses (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id INT UNSIGNED NOT NULL,
    name        VARCHAR(120) NOT NULL,
    phone       VARCHAR(30)  NOT NULL,
    -- House, street
    line1       VARCHAR(190) NOT NULL,
    -- Area, landmark
    line2       VARCHAR(190) NULL,
    city        VARCHAR(120) NOT NULL,
    postal_code VARCHAR(12)  NULL,
    is_default  TINYINT(1)   NOT NULL DEFAULT 0,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY customer_addresses_customer (customer_id),
    CONSTRAINT customer_addresses_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Single-use links sent by email: confirm the email address, reset the password. Only a SHA-256 hash is stored, and
-- a link only confirms the address it was sent to.
CREATE TABLE customer_tokens (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id INT UNSIGNED    NOT NULL,
    purpose     VARCHAR(20)     NOT NULL,
    token_hash  CHAR(64)        NOT NULL,
    email       VARCHAR(190)    NOT NULL,
    expires_at  DATETIME        NOT NULL,
    used_at     DATETIME        NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY customer_tokens_hash (token_hash),
    KEY customer_tokens_customer (customer_id, purpose),
    CONSTRAINT customer_tokens_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A customer's cart, or a guest's: a guest's is found by the hash of the token in their cart cookie, and is merged into
-- the account when they log in or sign up.
CREATE TABLE carts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    customer_id INT UNSIGNED NULL,
    token_hash  CHAR(64)     NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY carts_customer (customer_id),
    UNIQUE KEY carts_token (token_hash),
    KEY carts_updated (updated_at),
    CONSTRAINT carts_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One line per colour and size. Prices are not stored: the cart always shows the product's current price.
CREATE TABLE cart_items (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    cart_id    INT UNSIGNED NOT NULL,
    variant_id INT UNSIGNED NOT NULL,
    quantity   INT UNSIGNED NOT NULL,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY cart_items_line (cart_id, variant_id),
    KEY cart_items_variant (variant_id),
    CONSTRAINT cart_items_cart FOREIGN KEY (cart_id) REFERENCES carts (id) ON DELETE CASCADE,
    CONSTRAINT cart_items_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- How customers reach the shop (owner decision 2026-12-02): the wholesale website's phone and WhatsApp number, and
-- order@pkapparel.com, which also sends the shop's emails. Only filled in where staff left a value empty; staff change
-- them under Admin → Company & delivery.
UPDATE settings SET value = JSON_SET(value, '$.phone', '+92 3 000-911-000')
WHERE name = 'contact' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(value, '$.phone')), 'null') IN ('null', '');

UPDATE settings SET value = JSON_SET(value, '$.whatsapp', '923000911000')
WHERE name = 'contact' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(value, '$.whatsapp')), 'null') IN ('null', '');

UPDATE settings SET value = JSON_SET(value, '$.email', 'order@pkapparel.com')
WHERE name = 'contact' AND COALESCE(JSON_UNQUOTE(JSON_EXTRACT(value, '$.email')), 'null') IN ('null', '');
