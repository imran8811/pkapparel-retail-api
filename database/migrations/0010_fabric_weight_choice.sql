-- Fabric weight is a choice from 2026-12-13 (owner decision): light, medium or heavy. Customers see it with the season
-- it suits: Light (Summer), Medium (Summer + Winter), Heavy (Winter). Weights typed before, such as "12 oz", are cleared,
-- and staff choose one again on the product's page.
UPDATE products SET fabric_weight = LOWER(TRIM(fabric_weight)) WHERE LOWER(TRIM(fabric_weight)) IN ('light', 'medium', 'heavy');

UPDATE products SET fabric_weight = NULL WHERE fabric_weight NOT IN ('light', 'medium', 'heavy');
