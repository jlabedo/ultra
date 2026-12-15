-- The original Doctrine columns hold UTC wall times without a timezone.
BEGIN;
SET LOCAL TIME ZONE 'UTC';
ALTER TABLE cw_orm_bookings
    ALTER COLUMN start_at TYPE TIMESTAMPTZ(6),
    ALTER COLUMN end_at TYPE TIMESTAMPTZ(6);
COMMIT;
