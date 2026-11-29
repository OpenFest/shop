BEGIN;

ALTER TABLE staff_users
    ADD COLUMN IF NOT EXISTS session_version INTEGER NOT NULL DEFAULT 1;

CREATE TABLE IF NOT EXISTS audit_log (
    id BIGSERIAL PRIMARY KEY,
    actor_staff_id BIGINT REFERENCES staff_users(id) ON DELETE SET NULL,
    actor_username VARCHAR(80),
    actor_role VARCHAR(16),
    actor_type VARCHAR(16) NOT NULL DEFAULT 'staff'
        CHECK (actor_type IN ('staff', 'public', 'anonymous', 'system')),
    event_key VARCHAR(80) NOT NULL,
    entity_type VARCHAR(40),
    entity_id VARCHAR(80),
    summary VARCHAR(240) NOT NULL,
    details JSONB NOT NULL DEFAULT '{}'::jsonb
        CHECK (jsonb_typeof(details) = 'object'),
    request_id VARCHAR(32),
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_audit_log_created
    ON audit_log (created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_audit_log_event_created
    ON audit_log (event_key, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_audit_log_actor_created
    ON audit_log (actor_staff_id, created_at DESC, id DESC);
CREATE INDEX IF NOT EXISTS idx_audit_log_entity
    ON audit_log (entity_type, entity_id, created_at DESC);

-- Login rate limiting stores only a keyed digest of username + REMOTE_ADDR.
-- Raw IP addresses and passwords are never stored in this table.
CREATE TABLE IF NOT EXISTS staff_login_throttles (
    key_hash CHAR(64) PRIMARY KEY,
    failure_count INTEGER NOT NULL DEFAULT 0 CHECK (failure_count >= 0),
    window_started_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    blocked_until TIMESTAMPTZ,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

CREATE INDEX IF NOT EXISTS idx_staff_login_throttles_updated
    ON staff_login_throttles (updated_at);

COMMIT;
