-- Run as DBA before deploying the email-lock endpoints. No email values are changed.
USE EIS_DOCS;
GO
IF OBJECT_ID('dbo.DOCS_PROFILE_EMAIL_STATE','U') IS NULL
BEGIN
 CREATE TABLE dbo.DOCS_PROFILE_EMAIL_STATE (
  employee_id int NOT NULL PRIMARY KEY,
  email_version int NOT NULL DEFAULT 0,
  updated_at datetime2 NOT NULL DEFAULT SYSDATETIME()
 );
END;
GO
IF OBJECT_ID('dbo.DOCS_EMAIL_RESET_REQUEST','U') IS NULL
BEGIN
 CREATE TABLE dbo.DOCS_EMAIL_RESET_REQUEST (
  request_id bigint IDENTITY PRIMARY KEY,
  user_id bigint NOT NULL,
  employee_id int NOT NULL,
  original_email nvarchar(254) NOT NULL,
  email_version int NOT NULL,
  status varchar(20) NOT NULL DEFAULT 'PENDING'
   CHECK(status IN ('PENDING','APPROVED','CONSUMED','STALE')),
  requested_at datetime2 NOT NULL DEFAULT SYSDATETIME(),
  approved_by bigint NULL,
  approved_at datetime2 NULL,
  consumed_at datetime2 NULL
 );
END;
GO
IF NOT EXISTS(SELECT 1 FROM sys.indexes WHERE object_id=OBJECT_ID('dbo.DOCS_EMAIL_RESET_REQUEST') AND name='IX_DOCS_EMAIL_RESET_user')
 CREATE INDEX IX_DOCS_EMAIL_RESET_user ON dbo.DOCS_EMAIL_RESET_REQUEST(user_id,employee_id,status);
GO
IF COL_LENGTH('dbo.DOCS_NOTIFICATION','email_request_id') IS NULL
 ALTER TABLE dbo.DOCS_NOTIFICATION ADD email_request_id bigint NULL;
GO
GRANT SELECT,INSERT,UPDATE ON dbo.DOCS_PROFILE_EMAIL_STATE TO eis_docs_app;
GRANT SELECT,INSERT,UPDATE ON dbo.DOCS_EMAIL_RESET_REQUEST TO eis_docs_app;
GO
