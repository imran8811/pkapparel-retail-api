-- The catalog (owner decisions 2026-12-01): departments and categories (starting with the wholesale shop's), size
-- charts, and products with their colours, photos and stock.
--
-- - A product has one price for every colour and size, in paisa (rupees × 100): what the customer pays.
-- - Stock is counted per colour and size (a variant). Every change is kept in stock_movements, with who made it and why.
-- - One stock for online sales only; no shops or warehouses. No barcodes yet.
-- - A product's details (specs) and sizes are those of its category's kind (App\Models\ProductTypes): a new category
--   borrows a kind, e.g. cargo shorts could have the details of jeans shorts.

CREATE TABLE departments (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(30)  NOT NULL,
    name       VARCHAR(60)  NOT NULL,
    -- The name in titles: "Men's" in "Men's jeans pants".
    possessive VARCHAR(60)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY departments_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE categories (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug       VARCHAR(40)  NOT NULL,
    name       VARCHAR(60)  NOT NULL,
    kind       VARCHAR(40)  NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY categories_slug (slug)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO departments (slug, name, possessive, sort_order) VALUES
('men', 'Men', 'Men''s', 10),
('women', 'Women', 'Women''s', 20);

INSERT INTO categories (slug, name, kind, sort_order) VALUES
('jeans-pants', 'Jeans pants', 'jeans-pant', 10),
('denim-jackets', 'Denim jackets', 'denim-jacket', 20),
('jeans-shorts', 'Jeans shorts', 'jeans-short', 30),
('cargo-trousers', 'Cargo trousers', 'cargo-trouser', 40),
('chino-pants', 'Chino pants', 'chino-pant', 50),
('denim-skirts', 'Denim skirts', 'denim-skirt', 60),
('t-shirts', 'T-shirts', 't-shirt', 70),
('hoodies', 'Hoodies', 'hoodie', 80),
('polo-shirts', 'Polo shirts', 'polo-shirt', 90);

-- Garment measurements per size. `measurements` are the column names; `size_rows` one value per measurement per size.
CREATE TABLE size_charts (
    id           INT UNSIGNED NOT NULL AUTO_INCREMENT,
    name         VARCHAR(120) NOT NULL,
    size_system  VARCHAR(20)  NOT NULL,
    unit         VARCHAR(10)  NOT NULL DEFAULT 'in',
    measurements JSON         NOT NULL,
    size_rows    JSON         NOT NULL,
    note         VARCHAR(500) NULL,
    created_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at   DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- status: draft (being prepared), active (in the shop) or archived (no longer sold).
-- Specs shared by every kind have their own columns; the others (rise, neckline…) are kept in `attributes`.
CREATE TABLE products (
    id            INT UNSIGNED NOT NULL AUTO_INCREMENT,
    slug          VARCHAR(190) NOT NULL,
    name          VARCHAR(200) NOT NULL,
    style_no      VARCHAR(40)  NULL,
    department_id INT UNSIGNED NOT NULL,
    category_id   INT UNSIGNED NOT NULL,
    fit           VARCHAR(60)  NULL,
    fabric        VARCHAR(120) NULL,
    composition   VARCHAR(120) NULL,
    fabric_weight VARCHAR(40)  NULL,
    stretch       VARCHAR(20)  NULL,
    wash          VARCHAR(120) NULL,
    closure       VARCHAR(60)  NULL,
    attributes    JSON         NULL,
    description   TEXT         NOT NULL,
    size_system   VARCHAR(20)  NOT NULL,
    sizes         JSON         NOT NULL,
    size_chart_id INT UNSIGNED NULL,
    price_paisa   INT UNSIGNED NOT NULL,
    status        VARCHAR(20)  NOT NULL DEFAULT 'draft',
    created_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at    DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY products_slug (slug),
    KEY products_listing (status, department_id, category_id),
    CONSTRAINT products_department FOREIGN KEY (department_id) REFERENCES departments (id),
    CONSTRAINT products_category FOREIGN KEY (category_id) REFERENCES categories (id),
    CONSTRAINT products_size_chart FOREIGN KEY (size_chart_id) REFERENCES size_charts (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_colors (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    name       VARCHAR(80)  NOT NULL,
    slug       VARCHAR(80)  NOT NULL,
    hex        CHAR(7)      NULL,
    is_active  TINYINT(1)   NOT NULL DEFAULT 1,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY product_colors_slug (product_id, slug),
    CONSTRAINT product_colors_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE product_images (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    color_id   INT UNSIGNED NOT NULL,
    path       VARCHAR(255) NOT NULL,
    alt        VARCHAR(200) NOT NULL,
    width      INT UNSIGNED NOT NULL,
    height     INT UNSIGNED NOT NULL,
    sort_order INT          NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY product_images_color (color_id, sort_order),
    CONSTRAINT product_images_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
    CONSTRAINT product_images_color FOREIGN KEY (color_id) REFERENCES product_colors (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per colour and size of a product: its stock. Only stock_movements change `stock`.
CREATE TABLE variants (
    id         INT UNSIGNED NOT NULL AUTO_INCREMENT,
    product_id INT UNSIGNED NOT NULL,
    color_id   INT UNSIGNED NOT NULL,
    size       VARCHAR(20)  NOT NULL,
    stock      INT UNSIGNED NOT NULL DEFAULT 0,
    created_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    UNIQUE KEY variants_color_size (color_id, size),
    KEY variants_product (product_id),
    CONSTRAINT variants_product FOREIGN KEY (product_id) REFERENCES products (id) ON DELETE CASCADE,
    CONSTRAINT variants_color FOREIGN KEY (color_id) REFERENCES product_colors (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Every change to a variant's stock: `change_qty` is positive for pieces added, negative for pieces taken out, and
-- `stock_after` the stock after the change. reason: received, counted (a correction after counting) or damaged; orders
-- will add sold and returned.
CREATE TABLE stock_movements (
    id          BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    variant_id  INT UNSIGNED    NOT NULL,
    change_qty  INT             NOT NULL,
    stock_after INT UNSIGNED    NOT NULL,
    reason      VARCHAR(20)     NOT NULL,
    note        VARCHAR(255)    NULL,
    staff_id    INT UNSIGNED    NULL,
    created_at  DATETIME        NOT NULL DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (id),
    KEY stock_movements_variant (variant_id, id),
    CONSTRAINT stock_movements_variant FOREIGN KEY (variant_id) REFERENCES variants (id) ON DELETE CASCADE,
    CONSTRAINT stock_movements_staff FOREIGN KEY (staff_id) REFERENCES staff_users (id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
