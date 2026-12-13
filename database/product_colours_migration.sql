-- Lets a product store a list of colour options (e.g. "Black, Off White, Olive").
-- The site also tries to do this automatically when an admin opens the Products page.
ALTER TABLE inri_products MODIFY color VARCHAR(255) DEFAULT NULL;
