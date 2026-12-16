-- Run on EIS_DOCS before using groups with reserved, unassigned WF stages.
-- Compile statements separately: the CHECK references the newly added column.
SET XACT_ABORT ON;
BEGIN TRANSACTION;

IF COL_LENGTH('dbo.WF_USER_HDR', 'stage_count') IS NULL
BEGIN
    EXEC(N'ALTER TABLE dbo.WF_USER_HDR ADD stage_count int NULL;');
END;

IF NOT EXISTS (
    SELECT 1 FROM sys.check_constraints
    WHERE parent_object_id = OBJECT_ID(N'dbo.WF_USER_HDR')
      AND name = N'CK_WF_USER_HDR_stage_count'
)
BEGIN
    EXEC(N'ALTER TABLE dbo.WF_USER_HDR WITH CHECK
        ADD CONSTRAINT CK_WF_USER_HDR_stage_count
        CHECK (stage_count IS NULL OR stage_count BETWEEN 1 AND 999);');
END;

COMMIT TRANSACTION;
