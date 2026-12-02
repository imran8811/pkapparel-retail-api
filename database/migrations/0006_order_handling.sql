-- Order handling (owner decisions 2026-12-02): orders are packed, shipped with any courier (staff type the courier
-- and the tracking number), delivered (the cash is collected) or come back undelivered; they can be cancelled until
-- they are shipped (by the customer until they are packed). Customers can return pieces within 7 days of delivery
-- and are refunded by JazzCash or Easypaisa.
--
-- orders.status: placed, packed, shipped, delivered, undelivered (came back: the pieces are back in stock) or
-- cancelled (the pieces are back in stock).

ALTER TABLE orders
    ADD COLUMN courier       VARCHAR(60)  NULL AFTER payment_method,
    ADD COLUMN tracking_no   VARCHAR(60)  NULL AFTER courier,
    ADD COLUMN packed_at     DATETIME     NULL AFTER total_paisa,
    ADD COLUMN shipped_at    DATETIME     NULL AFTER packed_at,
    ADD COLUMN delivered_at  DATETIME     NULL AFTER shipped_at,
    ADD COLUMN cancelled_at  DATETIME     NULL AFTER delivered_at,
    ADD COLUMN cancel_reason VARCHAR(255) NULL AFTER cancelled_at;

-- Every step of an order, with who took it: staff (staff_id), the customer (by_customer) or the shop (neither).
-- event: placed, packed, shipped, delivered, undelivered, cancelled, note (staff only), and the return steps
-- return_requested, return_approved, return_rejected, return_received, refunded.
CREATE TABLE order_events (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id    INT UNSIGNED    NOT NULL,
    event       VARCHAR(30)     NOT NULL,
    note        VARCHAR(500)    NULL,
    staff_id    INT UNSIGNED    NULL,
    by_customer TINYINT(1)      NOT NULL DEFAULT 0,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY order_events_order (order_id, id),
    CONSTRAINT order_events_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE,
    CONSTRAINT order_events_staff FOREIGN KEY (staff_id) REFERENCES staff_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- A return of some pieces of a delivered order.
-- status: requested → approved (or rejected) → received (the pieces are back in stock) → refunded.
CREATE TABLE returns (
    id               INT UNSIGNED NOT NULL AUTO_INCREMENT,
    order_id         INT UNSIGNED NOT NULL,
    status           VARCHAR(20)  NOT NULL DEFAULT 'requested',
    reason           VARCHAR(500) NOT NULL,
    -- jazzcash or easypaisa
    refund_method    VARCHAR(20)  NOT NULL,
    refund_account   VARCHAR(30)  NOT NULL,
    refund_name      VARCHAR(120) NOT NULL,
    -- What staff refunded, and the transaction ID of the transfer.
    refund_paisa     INT UNSIGNED NULL,
    refund_reference VARCHAR(80)  NULL,
    -- Shown to the customer: why it was rejected, or how to send the pieces back.
    staff_note       VARCHAR(500) NULL,
    refunded_at      DATETIME     NULL,
    created_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at       DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY returns_order (order_id),
    KEY returns_status (status, id),
    CONSTRAINT returns_order FOREIGN KEY (order_id) REFERENCES orders (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE return_items (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    return_id     INT UNSIGNED NOT NULL,
    order_item_id INT UNSIGNED NOT NULL,
    quantity      INT UNSIGNED NOT NULL,
    PRIMARY KEY (id),
    KEY return_items_return (return_id),
    KEY return_items_order_item (order_item_id),
    CONSTRAINT return_items_return FOREIGN KEY (return_id) REFERENCES returns (id) ON DELETE CASCADE,
    CONSTRAINT return_items_order_item FOREIGN KEY (order_item_id) REFERENCES order_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Orders placed before order handling get their first step.
INSERT INTO order_events (order_id, event, created_at)
SELECT o.id, 'placed', o.created_at FROM orders o
WHERE NOT EXISTS (SELECT 1 FROM order_events e WHERE e.order_id = o.id);
