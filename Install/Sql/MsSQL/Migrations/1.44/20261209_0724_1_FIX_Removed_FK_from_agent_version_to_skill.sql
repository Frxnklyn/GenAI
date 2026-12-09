/*
 * Allow agent versions to reference skills from apps not installed yet.
 *
 * Rollback requires all referenced skills to exist; no data is deleted.
 *
 * @author Andrej Kabachnik
 */
-- UP

IF EXISTS (
    SELECT 1 FROM sys.foreign_keys
    WHERE parent_object_id = OBJECT_ID(N'dbo.exf_ai_agent_version_skill')
      AND name = N'fk_exf_ai_agent_version_skill_skill'
)
    ALTER TABLE dbo.exf_ai_agent_version_skill
        DROP CONSTRAINT fk_exf_ai_agent_version_skill_skill;
    
-- DOWN

IF NOT EXISTS (
    SELECT 1 FROM sys.foreign_keys
    WHERE parent_object_id = OBJECT_ID(N'dbo.exf_ai_agent_version_skill')
      AND name = N'fk_exf_ai_agent_version_skill_skill'
)
    ALTER TABLE dbo.exf_ai_agent_version_skill WITH CHECK
        ADD CONSTRAINT fk_exf_ai_agent_version_skill_skill
        FOREIGN KEY (ai_skill_oid) REFERENCES dbo.exf_ai_skill (oid);