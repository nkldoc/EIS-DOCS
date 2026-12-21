USE EIS_DOCS;
IF OBJECT_ID('dbo.DOCS_MERGED_PDF','U') IS NULL
BEGIN
    CREATE TABLE dbo.DOCS_MERGED_PDF (
        merge_id uniqueidentifier NOT NULL CONSTRAINT PK_DOCS_MERGED_PDF PRIMARY KEY,
        set_id int NOT NULL,
        created_by nvarchar(100) NOT NULL,
        file_name nvarchar(250) NOT NULL,
        relative_path varchar(64) NOT NULL,
        page_count int NOT NULL,
        composition_json nvarchar(max) NOT NULL,
        bookmarks_json nvarchar(max) NOT NULL,
        share_token_hash char(64) NULL,
        share_expires_at datetime2 NULL,
        share_revoked_at datetime2 NULL,
        created_at datetime2 NOT NULL CONSTRAINT DF_DOCS_MERGED_PDF_created_at DEFAULT SYSDATETIME()
    );

    CREATE INDEX IX_DOCS_MERGED_PDF_set_created
        ON dbo.DOCS_MERGED_PDF (set_id, created_at DESC);
    CREATE INDEX IX_DOCS_MERGED_PDF_owner_created
        ON dbo.DOCS_MERGED_PDF (created_by, created_at DESC);

    GRANT SELECT, INSERT, UPDATE, DELETE ON dbo.DOCS_MERGED_PDF TO eis_docs_app;
END;
