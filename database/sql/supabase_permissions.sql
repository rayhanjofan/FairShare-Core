-- Deprecated: do not run this legacy permission script.
-- Apply the reviewed database/migrations/006_harden_fairshare_database_security.sql
-- through the approved migration process instead. This file intentionally fails
-- closed so it cannot restore broad privileges after migration 006.
DO $deprecated_permissions_script$
BEGIN
    RAISE EXCEPTION 'Deprecated permission script: use the reviewed migration 006 process; no privileges were changed.';
END
$deprecated_permissions_script$;
