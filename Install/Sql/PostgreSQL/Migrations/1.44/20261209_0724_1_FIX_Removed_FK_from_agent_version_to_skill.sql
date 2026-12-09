/*
 * Allow agent versions to reference skills from apps not installed yet.
 *
 * Rollback requires all referenced skills to exist; no data is deleted.
 *
 * @author Andrej Kabachnik
 */
-- UP

ALTER TABLE exf_ai_agent_version_skill
    DROP CONSTRAINT IF EXISTS fk_exf_ai_agent_version_skill_skill;

-- DOWN

DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_constraint
        WHERE conrelid = 'exf_ai_agent_version_skill'::regclass
          AND conname = 'fk_exf_ai_agent_version_skill_skill'
          AND contype = 'f'
    ) THEN
        ALTER TABLE exf_ai_agent_version_skill
            ADD CONSTRAINT fk_exf_ai_agent_version_skill_skill
            FOREIGN KEY (ai_skill_oid) REFERENCES exf_ai_skill (oid);
    END IF;
END;
$$;
