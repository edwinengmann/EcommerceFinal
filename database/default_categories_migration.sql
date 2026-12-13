-- Adds the Men, Women and Unisex categories if they are missing.
-- Safe to run more than once. Run it in phpMyAdmin on the live database.
INSERT INTO inri_categories (category_name, description, status)
SELECT 'Men', 'Men product collection', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM inri_categories WHERE LOWER(category_name) IN ('men','mens','men''s','male','menswear','men''s wear'));

INSERT INTO inri_categories (category_name, description, status)
SELECT 'Women', 'Women product collection', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM inri_categories WHERE LOWER(category_name) IN ('women','womens','women''s','female','womenswear','women''s wear'));

INSERT INTO inri_categories (category_name, description, status)
SELECT 'Unisex', 'Unisex product collection', 'active' FROM DUAL
WHERE NOT EXISTS (SELECT 1 FROM inri_categories WHERE LOWER(category_name) IN ('unisex','gender neutral','gender-neutral','all gender','all-gender'));
