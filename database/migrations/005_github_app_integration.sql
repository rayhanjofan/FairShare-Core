-- FairShare GitHub App identity, installation, repository mapping, and sync state.
-- Review and apply manually. No tokens or private keys are stored in PostgreSQL.
-- SECURITY GATE: this migration intentionally does not guess the PHP runtime DB role
-- and does not enable RLS or GRANT access for the four GitHub tables. Confirm the
-- effective role used by config/db.php first, then apply an explicit access-control
-- migration. Do not deploy the account-linking UI until that access policy is reviewed.
BEGIN;

-- Composite FK discriminator guarantees repository mappings only point at GitHub tasks.
-- Reuse an equivalent unique constraint/index if one already exists, regardless of its name.
DO $$
DECLARE
    task_relid OID := 'public.tasks'::regclass;
    id_attnum SMALLINT;
    type_attnum SMALLINT;
    has_equivalent_unique BOOLEAN;
BEGIN
    SELECT attnum INTO id_attnum
    FROM pg_attribute
    WHERE attrelid = task_relid AND attname = 'id' AND NOT attisdropped;

    SELECT attnum INTO type_attnum
    FROM pg_attribute
    WHERE attrelid = task_relid AND attname = 'task_type' AND NOT attisdropped;

    IF id_attnum IS NULL OR type_attnum IS NULL THEN
        RAISE EXCEPTION 'Expected public.tasks(id, task_type) columns were not found';
    END IF;

    SELECT EXISTS (
        SELECT 1
        FROM pg_index i
        WHERE i.indrelid = task_relid
          AND i.indisunique
          AND i.indisvalid
          AND i.indpred IS NULL
          AND i.indexprs IS NULL
          AND i.indnkeyatts = 2
          AND i.indkey[0] = id_attnum
          AND i.indkey[1] = type_attnum
    ) INTO has_equivalent_unique;

    IF NOT has_equivalent_unique THEN
        ALTER TABLE public.tasks
            ADD CONSTRAINT uq_tasks_id_task_type UNIQUE (id, task_type);
    END IF;
END $$;

CREATE TABLE public.github_user_accounts (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    user_id UUID NOT NULL REFERENCES public.users(id) ON DELETE CASCADE,
    github_user_id BIGINT NOT NULL,
    github_login VARCHAR(100) NOT NULL,
    linked_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    disconnected_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_github_user_accounts_user UNIQUE (user_id),
    CONSTRAINT uq_github_user_accounts_github_id UNIQUE (github_user_id),
    CONSTRAINT chk_github_user_accounts_id_positive CHECK (github_user_id > 0)
);
CREATE INDEX idx_github_user_accounts_active
    ON public.github_user_accounts(user_id) WHERE disconnected_at IS NULL;

CREATE TABLE public.github_app_installations (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    github_installation_id BIGINT NOT NULL,
    account_type VARCHAR(20) NOT NULL,
    account_github_id BIGINT NOT NULL,
    account_login VARCHAR(100) NOT NULL,
    installed_by_user_id UUID REFERENCES public.users(id) ON DELETE SET NULL,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    permissions JSONB NOT NULL DEFAULT '{}'::jsonb,
    suspended_at TIMESTAMPTZ,
    uninstalled_at TIMESTAMPTZ,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT uq_github_app_installations_id UNIQUE (github_installation_id),
    CONSTRAINT uq_github_app_installations_account UNIQUE (account_type, account_github_id),
    CONSTRAINT chk_github_installation_id_positive CHECK (github_installation_id > 0),
    CONSTRAINT chk_github_installation_account_id_positive CHECK (account_github_id > 0),
    CONSTRAINT chk_github_installation_account_type CHECK (account_type IN ('User', 'Organization')),
    CONSTRAINT chk_github_installation_status CHECK (status IN ('active', 'suspended', 'uninstalled', 'access_lost'))
);
CREATE INDEX idx_github_app_installations_status
    ON public.github_app_installations(status);

CREATE TABLE public.github_repositories (
    id UUID PRIMARY KEY DEFAULT gen_random_uuid(),
    task_id UUID NOT NULL,
    task_type VARCHAR(20) NOT NULL DEFAULT 'github',
    installation_id UUID NOT NULL REFERENCES public.github_app_installations(id) ON DELETE RESTRICT,
    github_repository_id BIGINT NOT NULL,
    owner_github_id BIGINT NOT NULL,
    owner_login VARCHAR(100) NOT NULL,
    repository_name VARCHAR(100) NOT NULL,
    full_name VARCHAR(201) NOT NULL,
    private BOOLEAN NOT NULL,
    sync_from TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    status VARCHAR(20) NOT NULL DEFAULT 'active',
    verified_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    created_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_github_repositories_github_task
        FOREIGN KEY (task_id, task_type) REFERENCES public.tasks(id, task_type) ON DELETE RESTRICT,
    CONSTRAINT uq_github_repositories_task UNIQUE (task_id),
    CONSTRAINT uq_github_repositories_github_id UNIQUE (github_repository_id),
    CONSTRAINT chk_github_repositories_task_type CHECK (task_type = 'github'),
    CONSTRAINT chk_github_repository_ids_positive CHECK (github_repository_id > 0 AND owner_github_id > 0),
    CONSTRAINT chk_github_repository_status CHECK (status IN ('active', 'access_lost', 'disabled'))
);
CREATE INDEX idx_github_repositories_installation_status
    ON public.github_repositories(installation_id, status);

CREATE TABLE public.github_sync_state (
    repository_id UUID PRIMARY KEY REFERENCES public.github_repositories(id) ON DELETE CASCADE,
    last_seen_head_sha VARCHAR(64),
    last_successful_sync_at TIMESTAMPTZ,
    sync_started_at TIMESTAMPTZ,
    overlap_window_seconds INTEGER NOT NULL DEFAULT 86400,
    sync_lock_token UUID,
    sync_locked_until TIMESTAMPTZ,
    sync_status VARCHAR(20) NOT NULL DEFAULT 'pending',
    retry_after TIMESTAMPTZ,
    error_code VARCHAR(80),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT chk_github_sync_overlap_nonnegative CHECK (overlap_window_seconds >= 0),
    CONSTRAINT chk_github_sync_status CHECK (sync_status IN ('pending', 'running', 'synced', 'partial', 'error', 'access_lost')),
    CONSTRAINT chk_github_sync_lock_pair CHECK ((sync_lock_token IS NULL) = (sync_locked_until IS NULL))
);
CREATE INDEX idx_github_sync_retry ON public.github_sync_state(sync_status, retry_after);
CREATE INDEX idx_github_sync_lock_expiry ON public.github_sync_state(sync_locked_until)
    WHERE sync_lock_token IS NOT NULL;

COMMIT;
