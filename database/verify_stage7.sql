-- Product fields
SELECT column_name, data_type, is_nullable
FROM information_schema.columns
WHERE table_name = 'products'
  AND column_name IN ('category','short_description','is_featured','display_order','updated_at')
ORDER BY column_name;

-- Variant fields
SELECT column_name, data_type, is_nullable
FROM information_schema.columns
WHERE table_name = 'product_variants'
  AND column_name IN ('is_active','display_order')
ORDER BY column_name;

-- Gallery row counts and primary image counts
SELECT p.id, p.name,
       COUNT(pi.id)::INT AS image_count,
       COUNT(*) FILTER (WHERE pi.is_primary)::INT AS primary_image_count
FROM products p
LEFT JOIN product_images pi ON pi.product_id = p.id
GROUP BY p.id, p.name
ORDER BY p.id;

-- Must return zero rows: duplicate primary images.
SELECT product_id, COUNT(*) AS primary_count
FROM product_images
WHERE is_primary = TRUE
GROUP BY product_id
HAVING COUNT(*) > 1;

-- All existing image_url values should have a gallery counterpart (unless blank).
SELECT p.id, p.name, p.image_url
FROM products p
WHERE p.image_url IS NOT NULL AND BTRIM(p.image_url) <> ''
  AND NOT EXISTS (
      SELECT 1 FROM product_images pi
      WHERE pi.product_id = p.id AND pi.image_url = p.image_url
  );

-- Historical order-line snapshots: all existing and new lines must be complete.
SELECT column_name, data_type, is_nullable
FROM information_schema.columns
WHERE table_name = 'order_items'
  AND column_name IN ('product_name_snapshot','variant_label_snapshot','sku_snapshot')
ORDER BY column_name;

-- Must return zero: any order line without a historical product identity snapshot.
SELECT COUNT(*) AS incomplete_order_line_snapshots
FROM order_items
WHERE product_name_snapshot IS NULL
   OR variant_label_snapshot IS NULL
   OR sku_snapshot IS NULL;

-- A gallery may be empty; if it has images, exactly one must be primary.
SELECT product_id,
       COUNT(*) AS image_count,
       COUNT(*) FILTER (WHERE is_primary)::INT AS primary_count
FROM product_images
GROUP BY product_id
HAVING COUNT(*) > 0 AND COUNT(*) FILTER (WHERE is_primary) <> 1;
