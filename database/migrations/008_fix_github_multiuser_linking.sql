-- FairShare: fix GitHub OAuth multi-user account linking with partial unique indexes.
-- Preserves disconnected mapping history while enforcing one active FairShare owner
-- per numeric github_user_id and one active GitHub mapping per FairShare user.
-- Does not alter migration 005, 006, or 007.

BEGIN;

DO $preflight$
DECLARE
    tbl_oid OID := pg_catalog.to_regclass('public.github_user_accounts');
    rel_kind CHAR;
    fk_count INTEGER;
    dup_active_users INTEGER;
    dup_active_github_ids INTEGER;
BEGIN
    IF tbl_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: public.github_user_accounts is missing; apply migration 005 first';
    END IF;

    SELECT c.relkind
      INTO rel_kind
    FROM pg_catalog.pg_class AS c
    WHERE c.oid = tbl_oid;

    IF rel_kind IS DISTINCT FROM 'r' THEN
        RAISE EXCEPTION 'Preflight failed: public.github_user_accounts must be a regular table';
    END IF;

    SELECT COUNT(*)
      INTO fk_count
    FROM pg_catalog.pg_constraint AS con
    WHERE con.contype = 'f'
      AND con.confrelid = tbl_oid;

    IF fk_count > 0 THEN
        RAISE EXCEPTION 'Preflight failed: % foreign key constraint(s) reference public.github_user_accounts', fk_count;
    END IF;

    SELECT COUNT(*)
      INTO dup_active_users
    FROM (
        SELECT user_id
        FROM public.github_user_accounts
        WHERE disconnected_at IS NULL
        GROUP BY user_id
        HAVING COUNT(*) > 1
    ) AS d;

    IF dup_active_users > 0 THEN
        RAISE EXCEPTION 'Preflight failed: duplicate active user_id rows exist in public.github_user_accounts';
    END IF;

    SELECT COUNT(*)
      INTO dup_active_github_ids
    FROM (
        SELECT github_user_id
        FROM public.github_user_accounts
        WHERE disconnected_at IS NULL
        GROUP BY github_user_id
        HAVING COUNT(*) > 1
    ) AS d;

    IF dup_active_github_ids > 0 THEN
        RAISE EXCEPTION 'Preflight failed: duplicate active github_user_id rows exist in public.github_user_accounts';
    END IF;
END
$preflight$;

-- Drop unconditional unique constraints without CASCADE so disconnected history can be preserved.
ALTER TABLE public.github_user_accounts
    DROP CONSTRAINT IF EXISTS uq_github_user_accounts_user;

ALTER TABLE public.github_user_accounts
    DROP CONSTRAINT IF EXISTS uq_github_user_accounts_github_id;

-- Enforce uniqueness only across active (disconnected_at IS NULL) mappings.
CREATE UNIQUE INDEX IF NOT EXISTS uq_github_user_accounts_active_user
    ON public.github_user_accounts (user_id)
    WHERE disconnected_at IS NULL;

CREATE UNIQUE INDEX IF NOT EXISTS uq_github_user_accounts_active_github_id
    ON public.github_user_accounts (github_user_id)
    WHERE disconnected_at IS NULL;

DO $verify$
DECLARE
    tbl_oid OID := pg_catalog.to_regclass('public.github_user_accounts');
    expected_specs TEXT[][] := ARRAY[
        ['uq_github_user_accounts_active_user', 'user_id'],
        ['uq_github_user_accounts_active_github_id', 'github_user_id']
    ];
    i_idx INTEGER;
    target_idx_name TEXT;
    target_col_name TEXT;
BEGIN
    IF EXISTS (
        SELECT 1
        FROM pg_catalog.pg_constraint AS con
        WHERE con.conrelid = tbl_oid
          AND con.conname IN ('uq_github_user_accounts_user', 'uq_github_user_accounts_github_id')
    ) THEN
        RAISE EXCEPTION 'Verification failed: unconditional unique constraint still exists on public.github_user_accounts';
    END IF;

    -- Ensure no unconditional unique index restricts user_id or github_user_id,
    -- so disconnected mapping history can be preserved across re-links.
    IF EXISTS (
        SELECT 1
        FROM pg_catalog.pg_index AS i
        JOIN pg_catalog.pg_attribute AS a
          ON a.attrelid = i.indrelid
         AND a.attnum = i.indkey[0]
        WHERE i.indrelid = tbl_oid
          AND i.indisunique IS TRUE
          AND i.indpred IS NULL
          AND i.indnkeyatts = 1
          AND a.attname IN ('user_id', 'github_user_id')
    ) THEN
        RAISE EXCEPTION 'Verification failed: unconditional unique index still restricts user_id or github_user_id on public.github_user_accounts';
    END IF;

    FOR i_idx IN 1..array_length(expected_specs, 1) LOOP
        target_idx_name := expected_specs[i_idx][1];
        target_col_name := expected_specs[i_idx][2];

        IF NOT EXISTS (
            SELECT 1
            FROM pg_catalog.pg_index AS i
            JOIN pg_catalog.pg_class AS ic ON ic.oid = i.indexrelid
            JOIN pg_catalog.pg_namespace AS n ON n.oid = ic.relnamespace
            JOIN pg_catalog.pg_attribute AS a
              ON a.attrelid = i.indrelid
             AND a.attnum = i.indkey[0]
            WHERE i.indrelid = tbl_oid
              AND n.nspname = 'public'
              AND ic.relname = target_idx_name
              AND i.indisunique IS TRUE
              AND i.indisvalid IS TRUE
              AND i.indisready IS TRUE
              AND i.indnkeyatts = 1
              AND i.indnatts = 1
              AND a.attname = target_col_name
              AND a.attisdropped IS FALSE
              AND i.indpred IS NOT NULL
              AND pg_catalog.pg_get_expr(i.indpred, i.indrelid) IN ('(disconnected_at IS NULL)', 'disconnected_at IS NULL')
        ) THEN
            RAISE EXCEPTION 'Verification failed: partial unique index public.% on (%) WHERE disconnected_at IS NULL is missing or invalid',
                target_idx_name, target_col_name;
        END IF;
    END LOOP;
END
$verify$;

COMMIT;
