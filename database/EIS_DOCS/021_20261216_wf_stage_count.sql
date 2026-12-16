-- Run on EIS_DOCS before using groups with reserved, unassigned WF stages.
IF COL_LENGTH('dbo.WF_USER_HDR', 'stage_count') IS NULL
BEGIN
    ALTER TABLE dbo.WF_USER_HDR ADD stage_count int NULL;
    ALTER TABLE dbo.WF_USER_HDR ADD CONSTRAINT CK_WF_USER_HDR_stage_count
        CHECK (stage_count IS NULL OR stage_count BETWEEN 1 AND 999);
END;
