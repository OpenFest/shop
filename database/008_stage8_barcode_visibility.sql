BEGIN;

ALTER TABLE store_settings
    ADD COLUMN IF NOT EXISTS show_variant_barcodes BOOLEAN NOT NULL DEFAULT TRUE;

COMMENT ON COLUMN store_settings.show_variant_barcodes IS
    'Controls visual rendering of Code 128 SKU barcodes in the internal Desk module. Scanner input remains enabled when hidden.';

COMMIT;
