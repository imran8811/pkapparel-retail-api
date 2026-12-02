-- Marketing (owner decisions 2026-12-02, question 22: "all" at launch): sale prices, discount codes, free delivery
-- above an amount, reviews with photos (buyers only, shown at once, staff can hide them), wishlists (accounts only),
-- the newsletter (written and sent from the admin, in hourly batches), back-in-stock alerts, and the home page's
-- banners. Google Analytics (question 23) lives in the website only.

-- A product on sale: customers pay the sale price while it is set (below the regular price). Staff set and clear it.
ALTER TABLE products ADD COLUMN sale_price_paisa INT UNSIGNED NULL AFTER price_paisa;

-- Discount codes, typed by customers in the cart. Checked again when the order is placed.
CREATE TABLE discount_codes (
    id                 INT UNSIGNED NOT NULL AUTO_INCREMENT,
    -- Upper case, e.g. EID20.
    code               VARCHAR(30)  NOT NULL,
    -- percent (value 1–90) · amount (value in paisa) · free_delivery (no value)
    kind               VARCHAR(20)  NOT NULL,
    value              INT UNSIGNED NOT NULL DEFAULT 0,
    -- The order needs at least this much of pieces the code applies to (NULL: no minimum).
    min_subtotal_paisa INT UNSIGNED NULL,
    -- Pakistan dates, both included (NULL: no limit).
    starts_on          DATE         NULL,
    ends_on            DATE         NULL,
    -- How many orders (not cancelled) can use it in all (NULL: no limit), and whether only once per email address.
    max_uses           INT UNSIGNED NULL,
    once_per_customer  TINYINT(1)   NOT NULL DEFAULT 0,
    -- Whether it also takes money off pieces already on sale.
    applies_to_sale    TINYINT(1)   NOT NULL DEFAULT 0,
    is_active          TINYINT(1)   NOT NULL DEFAULT 1,
    -- For staff only, e.g. "Eid campaign on Instagram".
    note               VARCHAR(200) NULL,
    created_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at         DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY discount_codes_code (code)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The code typed in the cart (checked each time the cart is shown).
ALTER TABLE carts ADD COLUMN discount_code VARCHAR(30) NULL AFTER token_hash;

-- An order's discount: the code as typed, and what it took off (the order's total is after it).
ALTER TABLE orders
    ADD COLUMN discount_code_id INT UNSIGNED NULL AFTER subtotal_paisa,
    ADD COLUMN discount_code    VARCHAR(30)  NULL AFTER discount_code_id,
    ADD COLUMN discount_paisa   INT UNSIGNED NOT NULL DEFAULT 0 AFTER discount_code,
    ADD KEY orders_discount (discount_code_id, status),
    ADD CONSTRAINT orders_discount FOREIGN KEY (discount_code_id) REFERENCES discount_codes (id) ON DELETE SET NULL;

-- Each line's share of the order's discount, so a refund starts from what was paid for the returned pieces.
ALTER TABLE order_items ADD COLUMN discount_paisa INT UNSIGNED NOT NULL DEFAULT 0 AFTER line_paisa;

-- Reviews by buyers, written from the order's page once it is delivered: one per product per order. Shown at once;
-- staff can hide them (status hidden).
CREATE TABLE reviews (
    id          INT UNSIGNED     NOT NULL AUTO_INCREMENT,
    product_id  INT UNSIGNED     NOT NULL,
    order_id    INT UNSIGNED     NULL,
    customer_id INT UNSIGNED     NULL,
    -- Shown with the review: the buyer's first name and the initial of their last name, e.g. "Ali R.".
    author      VARCHAR(80)      NOT NULL,
    rating      TINYINT UNSIGNED NOT NULL,
    title       VARCHAR(120)     NULL,
    body        TEXT             NOT NULL,
    -- What was bought, e.g. "Black, size 32".
    bought      VARCHAR(160)     NULL,
    status      VARCHAR(20)      NOT NULL DEFAULT 'visible',
    created_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at  DATETIME         NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY reviews_order_product (order_id, product_id),
    KEY reviews_product (product_id, status, id),
    KEY reviews_status (status, id),
    CONSTRAINT reviews_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
    CONSTRAINT reviews_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL,
    CONSTRAINT reviews_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE review_images (
    id         INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    review_id  INT UNSIGNED      NOT NULL,
    path       VARCHAR(255)      NOT NULL,
    width      SMALLINT UNSIGNED NOT NULL,
    height     SMALLINT UNSIGNED NOT NULL,
    sort_order TINYINT UNSIGNED  NOT NULL DEFAULT 0,
    PRIMARY KEY (id),
    KEY review_images_review (review_id, sort_order),
    CONSTRAINT review_images_review FOREIGN KEY (review_id) REFERENCES reviews (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Wishlists, for customer accounts only (owner decision 2026-12-02).
CREATE TABLE wishlist_items (
    customer_id INT UNSIGNED NOT NULL,
    product_id  INT UNSIGNED NOT NULL,
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (customer_id, product_id),
    KEY wishlist_items_product (product_id),
    CONSTRAINT wishlist_items_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE CASCADE,
    CONSTRAINT wishlist_items_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Newsletter subscribers. status: pending (until they open the confirmation link), subscribed, unsubscribed.
-- The token is in the confirmation link and in every newsletter's unsubscribe link, so it is stored as it is.
CREATE TABLE newsletter_subscribers (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    email           VARCHAR(190) NOT NULL,
    status          VARCHAR(20)  NOT NULL DEFAULT 'pending',
    token           CHAR(32)     NOT NULL,
    confirm_sent_at DATETIME     NULL,
    confirmed_at    DATETIME     NULL,
    unsubscribed_at DATETIME     NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY newsletter_subscribers_email (email),
    UNIQUE KEY newsletter_subscribers_token (token),
    KEY newsletter_subscribers_status (status, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Newsletters written in the admin (owner decision 2026-12-02: sent from the admin). status: draft, sending, sent.
CREATE TABLE newsletters (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    subject      VARCHAR(150) NOT NULL,
    body         TEXT         NOT NULL,
    button_label VARCHAR(60)  NULL,
    button_url   VARCHAR(255) NULL,
    status       VARCHAR(20)  NOT NULL DEFAULT 'draft',
    staff_id     INT UNSIGNED NULL,
    queued_at    DATETIME     NULL,
    finished_at  DATETIME     NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY newsletters_status (status, id),
    CONSTRAINT newsletters_staff FOREIGN KEY (staff_id) REFERENCES staff_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per newsletter and subscriber, sent in batches by bin/cron.php. status: pending, sent, failed, skipped
-- (unsubscribed before it went out).
CREATE TABLE newsletter_deliveries (
    id            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    newsletter_id INT UNSIGNED    NOT NULL,
    subscriber_id INT UNSIGNED    NOT NULL,
    status        VARCHAR(20)     NOT NULL DEFAULT 'pending',
    sent_at       DATETIME        NULL,
    PRIMARY KEY (id),
    UNIQUE KEY newsletter_deliveries_once (newsletter_id, subscriber_id),
    KEY newsletter_deliveries_status (status, id),
    KEY newsletter_deliveries_sent (sent_at),
    CONSTRAINT newsletter_deliveries_newsletter FOREIGN KEY (newsletter_id) REFERENCES newsletters (id) ON DELETE CASCADE,
    CONSTRAINT newsletter_deliveries_subscriber FOREIGN KEY (subscriber_id) REFERENCES newsletter_subscribers (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- "Email me when it's back": one email when a sold-out size of a colour is in stock again. status: waiting, sent.
CREATE TABLE stock_alerts (
    id          INT UNSIGNED NOT NULL AUTO_INCREMENT,
    variant_id  INT UNSIGNED NOT NULL,
    email       VARCHAR(190) NOT NULL,
    customer_id INT UNSIGNED NULL,
    status      VARCHAR(20)  NOT NULL DEFAULT 'waiting',
    created_at  DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    sent_at     DATETIME     NULL,
    PRIMARY KEY (id),
    KEY stock_alerts_variant (variant_id, status),
    KEY stock_alerts_status (status, id),
    KEY stock_alerts_sent (sent_at),
    CONSTRAINT stock_alerts_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE CASCADE,
    CONSTRAINT stock_alerts_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- The home page's banners, in staff order. link: a page of the shop ("/men/jeans-pants") or an https:// address.
CREATE TABLE banners (
    id           INT UNSIGNED      NOT NULL AUTO_INCREMENT,
    image_path   VARCHAR(255)      NOT NULL,
    image_width  SMALLINT UNSIGNED NOT NULL,
    image_height SMALLINT UNSIGNED NOT NULL,
    title        VARCHAR(120)      NOT NULL,
    text         VARCHAR(250)      NULL,
    button_label VARCHAR(40)       NULL,
    link         VARCHAR(255)      NULL,
    sort_order   INT               NOT NULL DEFAULT 0,
    is_active    TINYINT(1)        NOT NULL DEFAULT 1,
    created_at   DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME          NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY banners_order (is_active, sort_order, id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
