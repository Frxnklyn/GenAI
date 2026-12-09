/*
 * Remove unused columns from exf_ai_agent_version_skill.
 *
 * Column data is permanently deleted. Rollback restores sort_index as 0
 * and description as NULL, not their previous values.
 *
 * @author Andrej Kabachnik
 */
-- UP

DROP PROCEDURE IF EXISTS genai_remove_unused_skill_columns;
CREATE PROCEDURE genai_remove_unused_skill_columns()
BEGIN
    IF EXISTS (
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND index_name = 'idx_exf_ai_agent_version_skill_order'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill`
            DROP INDEX `idx_exf_ai_agent_version_skill_order`;
    END IF;

    -- MySQL and MariaDB use different syntax to drop a CHECK constraint.
    IF EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE constraint_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND constraint_name = 'ck_exf_ai_agent_version_skill_sort'
            AND constraint_type = 'CHECK'
    ) THEN
        SET @genai_drop_sort_check = CONCAT(
            'ALTER TABLE `exf_ai_agent_version_skill` DROP ',
            IF(VERSION() LIKE '%MariaDB%', 'CONSTRAINT ', 'CHECK '),
            '`ck_exf_ai_agent_version_skill_sort`'
        );
        PREPARE genai_sort_stmt FROM @genai_drop_sort_check;
        EXECUTE genai_sort_stmt;
        DEALLOCATE PREPARE genai_sort_stmt;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND column_name = 'sort_index'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill` DROP COLUMN `sort_index`;
    END IF;

    IF EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND column_name = 'description'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill` DROP COLUMN `description`;
    END IF;
END;
CALL genai_remove_unused_skill_columns();
DROP PROCEDURE genai_remove_unused_skill_columns;

-- DOWN

DROP PROCEDURE IF EXISTS genai_restore_unused_skill_columns;
CREATE PROCEDURE genai_restore_unused_skill_columns()
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND column_name = 'sort_index'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill`
            ADD COLUMN `sort_index` int NOT NULL DEFAULT 0;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.columns
        WHERE table_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND column_name = 'description'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill`
            ADD COLUMN `description` longtext;
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.table_constraints
        WHERE constraint_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND constraint_name = 'ck_exf_ai_agent_version_skill_sort'
            AND constraint_type = 'CHECK'
    ) THEN
        ALTER TABLE `exf_ai_agent_version_skill`
            ADD CONSTRAINT `ck_exf_ai_agent_version_skill_sort`
            CHECK (`sort_index` >= 0);
    END IF;

    IF NOT EXISTS (
        SELECT 1 FROM information_schema.statistics
        WHERE table_schema = DATABASE()
            AND table_name = 'exf_ai_agent_version_skill'
            AND index_name = 'idx_exf_ai_agent_version_skill_order'
    ) THEN
        CREATE INDEX `idx_exf_ai_agent_version_skill_order`
            ON `exf_ai_agent_version_skill`
                (`ai_agent_version_oid`, `sort_index`);
    END IF;
END;
CALL genai_restore_unused_skill_columns();
DROP PROCEDURE genai_restore_unused_skill_columns;
