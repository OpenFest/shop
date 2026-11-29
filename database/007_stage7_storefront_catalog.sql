BEGIN;

ALTER TABLE products
    ADD COLUMN IF NOT EXISTS category VARCHAR(80),
    ADD COLUMN IF NOT EXISTS short_description VARCHAR(300),
    ADD COLUMN IF NOT EXISTS is_featured BOOLEAN NOT NULL DEFAULT FALSE,
    ADD COLUMN IF NOT EXISTS display_order INTEGER NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW();

ALTER TABLE product_variants
    ADD COLUMN IF NOT EXISTS is_active BOOLEAN NOT NULL DEFAULT TRUE,
    ADD COLUMN IF NOT EXISTS display_order INTEGER NOT NULL DEFAULT 0;

-- Preserve the product identity shown on each historical order line when
-- product names, variant labels or SKUs are edited later.
ALTER TABLE order_items
    ADD COLUMN IF NOT EXISTS product_name_snapshot VARCHAR(160),
    ADD COLUMN IF NOT EXISTS variant_label_snapshot VARCHAR(120),
    ADD COLUMN IF NOT EXISTS sku_snapshot VARCHAR(64);

UPDATE order_items oi
SET product_name_snapshot = p.name,
    variant_label_snapshot = v.label,
    sku_snapshot = v.sku
FROM product_variants v
JOIN products p ON p.id = v.product_id
WHERE oi.variant_id = v.id
  AND (oi.product_name_snapshot IS NULL
       OR oi.variant_label_snapshot IS NULL
       OR oi.sku_snapshot IS NULL);

ALTER TABLE order_items
    ALTER COLUMN product_name_snapshot SET NOT NULL,
    ALTER COLUMN variant_label_snapshot SET NOT NULL,
    ALTER COLUMN sku_snapshot SET NOT NULL;

CREATE TABLE IF NOT EXISTS product_images (
    id BIGSERIAL PRIMARY KEY,
    product_id INT NOT NULL REFERENCES products(id) ON DELETE CASCADE,
    image_url TEXT NOT NULL,
    alt_text VARCHAR(200),
    sort_order INTEGER NOT NULL DEFAULT 0,
    is_primary BOOLEAN NOT NULL DEFAULT FALSE,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT chk_product_images_sort_order CHECK (sort_order >= 0)
);

-- Preserve all existing product cover images as the initial gallery image.
INSERT INTO product_images (product_id, image_url, alt_text, sort_order, is_primary)
SELECT p.id, p.image_url, p.name, 0, TRUE
FROM products p
WHERE p.image_url IS NOT NULL
  AND BTRIM(p.image_url) <> ''
  AND NOT EXISTS (
      SELECT 1 FROM product_images pi WHERE pi.product_id = p.id
  );

-- At most one primary image per product. A product may temporarily have none.
CREATE UNIQUE INDEX IF NOT EXISTS uq_product_images_one_primary
    ON product_images(product_id)
    WHERE is_primary = TRUE;

CREATE INDEX IF NOT EXISTS idx_product_images_gallery
    ON product_images(product_id, sort_order, id);

CREATE INDEX IF NOT EXISTS idx_products_storefront_order
    ON products(is_active, is_featured DESC, display_order, id DESC);

CREATE INDEX IF NOT EXISTS idx_variants_product_active_order
    ON product_variants(product_id, is_active, display_order, id);

COMMIT;
