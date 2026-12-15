BEGIN;
ALTER TABLE iam_bindings ALTER COLUMN expires_at TYPE TIMESTAMPTZ USING to_timestamp(expires_at);
ALTER TABLE iam_audit ALTER COLUMN occurred_at TYPE TIMESTAMPTZ USING to_timestamp(occurred_at);
COMMIT;
