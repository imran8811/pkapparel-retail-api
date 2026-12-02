-- Orders (owner decisions 2026-12-02): cash on delivery only, with no confirmation call; a delivery charge staff set
-- (Rs 150 to start); no tax; customers and guests can order, and a guest gives an email address for the order emails.
--
-- An order keeps copies of what was ordered (names, colours, sizes, prices) and of the delivery address, so later
-- changes to the catalog or the address book never change it. Placing it takes the pieces out of stock (stock
-- movements with reason "sold" and the order).

CREATE TABLE orders (
    id              INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_no        VARCHAR(20)  NOT NULL,
    -- The account, or NULL for a guest (until they confirm an account with the same email address).
    customer_id     INT UNSIGNED NULL,
    -- Opens the order's page without an account, in the links of the order emails (128 random bits). Kept as is: every
    -- later email repeats the link, and the order's details live in this same database anyway.
    access_key      CHAR(32)     NOT NULL,
    -- placed (the next steps come with order handling)
    status          VARCHAR(20)  NOT NULL DEFAULT 'placed',
    name            VARCHAR(120) NOT NULL,
    email           VARCHAR(190) NOT NULL,
    phone           VARCHAR(30)  NOT NULL,
    line1           VARCHAR(190) NOT NULL,
    line2           VARCHAR(190) NULL,
    city            VARCHAR(120) NOT NULL,
    postal_code     VARCHAR(12)  NULL,
    note            VARCHAR(500) NULL,
    -- cod: cash on delivery
    payment_method  VARCHAR(20)  NOT NULL DEFAULT 'cod',
    item_count      INT UNSIGNED NOT NULL,
    subtotal_paisa  INT UNSIGNED NOT NULL,
    delivery_paisa  INT UNSIGNED NOT NULL,
    total_paisa     INT UNSIGNED NOT NULL,
    created_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY orders_no (order_no),
    KEY orders_customer (customer_id, id),
    KEY orders_email (email),
    KEY orders_status (status, id),
    CONSTRAINT orders_customer FOREIGN KEY (customer_id) REFERENCES customers (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- What was ordered, copied when the order was placed. variant_id keeps the link to the stock while it exists.
CREATE TABLE order_items (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id     INT UNSIGNED NOT NULL,
    variant_id   INT UNSIGNED NULL,
    product_slug VARCHAR(190) NOT NULL,
    product_name VARCHAR(200) NOT NULL,
    color_name   VARCHAR(80)  NOT NULL,
    size         VARCHAR(20)  NOT NULL,
    image_path   VARCHAR(255) NULL,
    price_paisa  INT UNSIGNED NOT NULL,
    quantity     INT UNSIGNED NOT NULL,
    line_paisa   INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY order_items_order (order_id),
    KEY order_items_variant (variant_id),
    CONSTRAINT order_items_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
    CONSTRAINT order_items_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Stock taken out by an order (and later put back) points to it.
ALTER TABLE stock_movements
    ADD COLUMN order_id INT UNSIGNED NULL AFTER staff_id,
    ADD KEY stock_movements_order (order_id),
    ADD CONSTRAINT stock_movements_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE SET NULL;

-- The delivery charge for every order (owner decision 2026-12-02: Rs 150), changed under Admin → Company & delivery.
INSERT INTO settings (name, value) VALUES ('delivery', '{"fee_paisa":15000}');
