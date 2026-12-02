-- Settings as JSON values, one row per group. Admins edit them in Admin → Settings (App\Controllers\Admin\SettingsController).
-- The company and contact details start almost empty: staff fill them in.

CREATE TABLE settings (
    name       VARCHAR(100) NOT NULL,
    value      JSON         NOT NULL,
    updated_at DATETIME     NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    PRIMARY KEY (name)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT INTO settings (name, value) VALUES
('company', '{"name":"PK Apparel","legal_name":null,"address":null,"city":"Lahore","postal_code":null}'),
('contact', '{"phone":null,"whatsapp":null,"email":null}');
