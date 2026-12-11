-- FairShare: add persistent JSONB historical backfill cursor to public.github_sync_state.
-- Additive only, transactional, idempotent, preserves existing data, RLS, privileges, and WEI functions.

BEGIN;

DO $preflight$
DECLARE
    tbl_oid OID := pg_catalog.to_regclass('public.github_sync_state');
    rel_kind CHAR;
BEGIN
    IF tbl_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: public.github_sync_state is missing; apply migration 005 first';
    END IF;

    SELECT c.relkind
      INTO rel_kind
    FROM pg_catalog.pg_class AS c
    WHERE c.oid = tbl_oid;

    IF rel_kind IS DISTINCT FROM 'r' THEN
        RAISE EXCEPTION 'Preflight failed: public.github_sync_state must be a regular table';
    END IF;
END
$preflight$;

ALTER TABLE public.github_sync_state
    ADD COLUMN IF NOT EXISTS backfill_state JSONB NOT NULL DEFAULT '{}'::jsonb;

COMMIT;
