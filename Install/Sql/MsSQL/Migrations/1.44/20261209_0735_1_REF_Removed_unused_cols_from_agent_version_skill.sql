/*
 * Remove unused columns from exf_ai_agent_version_skill.
 *
 * Column data is permanently deleted. Rollback restores sort_index as 0
 * and description as NULL, not their previous values.
 *
 * @author Andrej Kabachnik
 */
-- UP

DROP INDEX IF EXISTS idx_exf_ai_agent_version_skill_order
    ON dbo.exf_ai_agent_version_skill;

IF OBJECT_ID(N'dbo.ck_exf_ai_agent_version_skill_sort', N'C') IS NOT NULL
    ALTER TABLE dbo.exf_ai_agent_version_skill
        DROP CONSTRAINT ck_exf_ai_agent_version_skill_sort;

-- SQL Server requires dropping the sort column's default constraint first.
DECLARE @drop_default nvarchar(max);
SELECT @drop_default = N'ALTER TABLE dbo.exf_ai_agent_version_skill '
    + N'DROP CONSTRAINT ' + QUOTENAME(dc.name)
FROM sys.default_constraints dc
INNER JOIN sys.columns c
    ON c.object_id = dc.parent_object_id
    AND c.column_id = dc.parent_column_id
WHERE dc.parent_object_id = OBJECT_ID(N'dbo.exf_ai_agent_version_skill')
    AND c.name = N'sort_index';

IF @drop_default IS NOT NULL
    EXEC sp_executesql @drop_default;

IF COL_LENGTH(N'dbo.exf_ai_agent_version_skill', N'sort_index') IS NOT NULL
    ALTER TABLE dbo.exf_ai_agent_version_skill DROP COLUMN sort_index;

IF COL_LENGTH(N'dbo.exf_ai_agent_version_skill', N'description') IS NOT NULL
    ALTER TABLE dbo.exf_ai_agent_version_skill DROP COLUMN description;

-- DOWN

IF COL_LENGTH(N'dbo.exf_ai_agent_version_skill', N'sort_index') IS NULL
    ALTER TABLE dbo.exf_ai_agent_version_skill
        ADD sort_index int NOT NULL
            CONSTRAINT df_exf_ai_agent_version_skill_sort DEFAULT 0;

IF COL_LENGTH(N'dbo.exf_ai_agent_version_skill', N'description') IS NULL
    ALTER TABLE dbo.exf_ai_agent_version_skill ADD description nvarchar(max);

GO

IF OBJECT_ID(N'dbo.ck_exf_ai_agent_version_skill_sort', N'C') IS NULL
    ALTER TABLE dbo.exf_ai_agent_version_skill
        ADD CONSTRAINT ck_exf_ai_agent_version_skill_sort
        CHECK (sort_index >= 0);

IF NOT EXISTS (
    SELECT 1 FROM sys.indexes
    WHERE object_id = OBJECT_ID(N'dbo.exf_ai_agent_version_skill')
        AND name = N'idx_exf_ai_agent_version_skill_order'
)
    CREATE INDEX idx_exf_ai_agent_version_skill_order
        ON dbo.exf_ai_agent_version_skill (ai_agent_version_oid, sort_index);