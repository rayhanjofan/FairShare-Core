-- FairShare: add OAuth token health tracking columns to public.user_integrations.
-- Additive migration only; preserves existing rows, encrypted refresh tokens,
-- telemetry_logs, WEI formulas, RLS policies, and role privileges.

BEGIN;

DO $preflight$
DECLARE
    tbl_oid OID := pg_catalog.to_regclass('public.user_integrations');
    rel_kind CHAR;
BEGIN
    IF tbl_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: public.user_integrations is missing; apply migration 002 first';
    END IF;

    SELECT c.relkind
      INTO rel_kind
    FROM pg_catalog.pg_class AS c
    WHERE c.oid = tbl_oid;

    IF rel_kind IS DISTINCT FROM 'r' THEN
        RAISE EXCEPTION 'Preflight failed: public.user_integrations must be a regular table';
    END IF;
END
$preflight$;

ALTER TABLE public.user_integrations
    ADD COLUMN IF NOT EXISTS token_status VARCHAR(32) NOT NULL DEFAULT 'active';

ALTER TABLE public.user_integrations
    ADD COLUMN IF NOT EXISTS last_token_error_code VARCHAR(64);

ALTER TABLE public.user_integrations
    ADD COLUMN IF NOT EXISTS token_error_at TIMESTAMP;

DO $add_check$
BEGIN
    IF NOT EXISTS (
        SELECT 1
        FROM pg_catalog.pg_constraint
        WHERE conname = 'chk_user_integrations_token_status'
          AND conrelid = pg_catalog.to_regclass('public.user_integrations')
    ) THEN
        ALTER TABLE public.user_integrations
            ADD CONSTRAINT chk_user_integrations_token_status
            CHECK (token_status IN ('active', 'reauth_required'));
    END IF;
END
$add_check$;

CREATE INDEX IF NOT EXISTS idx_user_integrations_provider_token_status
    ON public.user_integrations (provider, token_status);

COMMIT;
