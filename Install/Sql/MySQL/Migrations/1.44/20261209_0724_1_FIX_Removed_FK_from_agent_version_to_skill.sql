/*
 * Allow agent versions to reference skills from apps not installed yet.
 *
 * Rollback requires all referenced skills to exist; no data is deleted.
 *
 * @author Andrej Kabachnik
 */
-- UP

DROP PROCEDURE IF EXISTS genai_drop_agent_version_skill_fk;
CREATE PROCEDURE genai_drop_agent_version_skill_fk()
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE constraint_schema = DATABASE()
          AND table_name = 'exf_ai_agent_version_skill'
          AND constraint_name = 'fk_exf_ai_agent_version_skill_skill'
          AND constraint_type = 'FOREIGN KEY'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill`
            DROP FOREIGN KEY `fk_exf_ai_agent_version_skill_skill`;
    END IF;
END;
CALL genai_drop_agent_version_skill_fk();
DROP PROCEDURE genai_drop_agent_version_skill_fk;

-- DOWN

DROP PROCEDURE IF EXISTS genai_restore_agent_version_skill_fk;
CREATE PROCEDURE genai_restore_agent_version_skill_fk()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE constraint_schema = DATABASE()
          AND table_name = 'exf_ai_agent_version_skill'
          AND constraint_name = 'fk_exf_ai_agent_version_skill_skill'
          AND constraint_type = 'FOREIGN KEY'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill`
            ADD CONSTRAINT `fk_exf_ai_agent_version_skill_skill`
            FOREIGN KEY (`ai_skill_oid`) REFERENCES `exf_ai_skill` (`oid`);
    END IF;
END;
CALL genai_restore_agent_version_skill_fk();
DROP PROCEDURE genai_restore_agent_version_skill_fk;
