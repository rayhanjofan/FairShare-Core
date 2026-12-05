-- FairShare G3.2.4: least-privilege runtime permissions for GitHub App MVP tables.
-- Grants fairshare_app minimum required privileges (SELECT, INSERT, UPDATE) on
-- github_app_installations, github_repositories, and github_sync_state.
-- Does not alter migration 005/006, RLS policies, anon/authenticated, or service_role.

BEGIN;

DO $preflight$
DECLARE
    app_oid OID := to_regrole('fairshare_app');
    postgres_oid OID := to_regrole('postgres');
    anon_oid OID := to_regrole('anon');
    authenticated_oid OID := to_regrole('authenticated');
    service_oid OID := to_regrole('service_role');
    rel_name TEXT;
    rel_oid OID;
    rel_owner OID;
    rel_rls BOOLEAN;
    github_tables TEXT[] := ARRAY[
        'github_app_installations',
        'github_repositories',
        'github_sync_state'
    ];
BEGIN
    IF app_oid IS NULL OR postgres_oid IS NULL OR anon_oid IS NULL OR authenticated_oid IS NULL OR service_oid IS NULL THEN
        RAISE EXCEPTION 'Preflight failed: required database roles are missing';
    END IF;

    FOREACH rel_name IN ARRAY github_tables LOOP
        rel_oid := to_regclass(format('public.%I', rel_name));
        IF rel_oid IS NULL THEN
            RAISE EXCEPTION 'Preflight failed: public.% is missing; apply migration 005 first', rel_name;
        END IF;

        SELECT c.relowner, c.relrowsecurity
          INTO rel_owner, rel_rls
        FROM pg_catalog.pg_class c
        WHERE c.oid = rel_oid AND c.relkind = 'r';

        IF rel_owner IS DISTINCT FROM postgres_oid THEN
            RAISE EXCEPTION 'Preflight failed: public.% must be owned by postgres', rel_name;
        END IF;
        IF rel_rls IS DISTINCT FROM TRUE THEN
            RAISE EXCEPTION 'Preflight failed: RLS must remain enabled on public.% (apply migration 006 first)', rel_name;
        END IF;

        IF NOT EXISTS (
            SELECT 1
            FROM pg_catalog.pg_policies p
            WHERE p.schemaname = 'public'
              AND p.tablename = rel_name
              AND p.policyname = 'fairshare_app_backend_full_access'
              AND p.permissive = 'PERMISSIVE'
              AND p.roles = ARRAY['fairshare_app']::NAME[]
              AND p.cmd = 'ALL'
              AND p.qual = 'true'
              AND p.with_check = 'true'
        ) THEN
            RAISE EXCEPTION 'Preflight failed: expected fairshare_app_backend_full_access policy missing on public.%', rel_name;
        END IF;
    END LOOP;
END
$preflight$;

-- Grant minimum runtime privileges to fairshare_app (no DELETE, no TRUNCATE, no browser roles).
REVOKE ALL PRIVILEGES ON TABLE
    public.github_app_installations,
    public.github_repositories,
    public.github_sync_state
FROM PUBLIC, anon, authenticated, fairshare_app;

GRANT SELECT, INSERT, UPDATE ON TABLE public.github_app_installations TO fairshare_app;
GRANT SELECT, INSERT, UPDATE ON TABLE public.github_repositories TO fairshare_app;
GRANT SELECT, INSERT, UPDATE ON TABLE public.github_sync_state TO fairshare_app;

DO $verify$
DECLARE
    rel_name TEXT;
    rel_oid OID;
    priv TEXT;
    github_tables TEXT[] := ARRAY[
        'github_app_installations',
        'github_repositories',
        'github_sync_state'
    ];
    required_privs TEXT[] := ARRAY['SELECT', 'INSERT', 'UPDATE'];
    forbidden_privs TEXT[] := ARRAY['DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'];
BEGIN
    FOREACH rel_name IN ARRAY github_tables LOOP
        rel_oid := to_regclass(format('public.%I', rel_name));

        FOREACH priv IN ARRAY required_privs LOOP
            IF NOT pg_catalog.has_table_privilege('fairshare_app', rel_oid, priv) THEN
                RAISE EXCEPTION 'Verification failed: fairshare_app missing % on public.%', priv, rel_name;
            END IF;
        END LOOP;

        FOREACH priv IN ARRAY forbidden_privs LOOP
            IF pg_catalog.has_table_privilege('fairshare_app', rel_oid, priv) THEN
                RAISE EXCEPTION 'Verification failed: fairshare_app has unexpected % on public.%', priv, rel_name;
            END IF;
        END LOOP;

        IF pg_catalog.has_table_privilege('anon', rel_oid, 'SELECT')
           OR pg_catalog.has_table_privilege('authenticated', rel_oid, 'SELECT') THEN
            RAISE EXCEPTION 'Verification failed: browser role has SELECT on public.%', rel_name;
        END IF;
    END LOOP;
END
$verify$;

COMMIT;
