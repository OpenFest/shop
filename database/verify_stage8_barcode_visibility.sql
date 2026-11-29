-- The setting must exist, be BOOLEAN, NOT NULL and default to TRUE.
SELECT column_name, data_type, is_nullable, column_default
FROM information_schema.columns
WHERE table_schema = current_schema()
  AND table_name = 'store_settings'
  AND column_name = 'show_variant_barcodes';

-- The singleton settings row should return exactly one value.
SELECT id, show_variant_barcodes
FROM store_settings
WHERE id = 1;

-- Must return zero rows: store_settings must remain a singleton.
SELECT id
FROM store_settings
WHERE id <> 1;
