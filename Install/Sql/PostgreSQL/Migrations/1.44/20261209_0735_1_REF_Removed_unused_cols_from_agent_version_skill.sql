/*
 * Remove unused columns from exf_ai_agent_version_skill.
 *
 * Column data is permanently deleted. Rollback restores sort_index as 0
 * and description as NULL, not their previous values.
 *
 * @author Andrej Kabachnik
 */
-- UP

DROP INDEX IF EXISTS idx_exf_ai_agent_version_skill_order;

ALTER TABLE exf_ai_agent_version_skill
    DROP CONSTRAINT IF EXISTS ck_exf_ai_agent_version_skill_sort,
    DROP COLUMN IF EXISTS sort_index,
    DROP COLUMN IF EXISTS description;

-- DOWN

ALTER TABLE exf_ai_agent_version_skill
    ADD COLUMN IF NOT EXISTS sort_index integer NOT NULL DEFAULT 0,
    ADD COLUMN IF NOT EXISTS description text;

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'exf_ai_agent_version_skill'::regclass
            AND conname = 'ck_exf_ai_agent_version_skill_sort'
    ) THEN
        ALTER TABLE exf_ai_agent_version_skill
            ADD CONSTRAINT ck_exf_ai_agent_version_skill_sort
            CHECK (sort_index >= 0);
    END IF;
END;
$$;

CREATE INDEX IF NOT EXISTS idx_exf_ai_agent_version_skill_order
    ON exf_ai_agent_version_skill (ai_agent_version_oid, sort_index);
