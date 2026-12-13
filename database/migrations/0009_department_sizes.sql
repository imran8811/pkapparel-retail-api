-- A department can have sizes of its own (owner decision 2026-12-13): boys' clothes are sized by their length in inches,
-- 14, 16 … 38, whatever the category. Its products then use these sizes by default (App\Models\ProductTypes::systemsFor).
-- NULL: each product uses the sizes of its category's kind, as before.
ALTER TABLE departments ADD COLUMN size_system VARCHAR(20) NULL AFTER possessive;

-- The Boys department with length sizes, after the other departments. If staff already added it, it gets length sizes.
INSERT INTO departments (slug, name, possessive, size_system, sort_order)
SELECT 'boys', 'Boys', 'Boys''', 'length', COALESCE(MAX(sort_order), 0) + 10 FROM departments
HAVING SUM(slug = 'boys') = 0;

UPDATE departments SET size_system = 'length' WHERE slug = 'boys';
