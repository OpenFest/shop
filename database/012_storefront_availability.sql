ALTER TABLE store_settings
    ADD COLUMN IF NOT EXISTS storefront_enabled BOOLEAN NOT NULL DEFAULT TRUE;

COMMENT ON COLUMN store_settings.storefront_enabled IS
    'Controls public storefront availability and creation of new public orders.';
