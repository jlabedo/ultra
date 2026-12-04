CREATE TABLE cache_refresh_work (
    id text PRIMARY KEY,
    family text NOT NULL,
    work_key text NOT NULL,
    cursor bytea,
    UNIQUE (family, work_key)
);

CREATE TABLE cache_refresh_request (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    work text NOT NULL REFERENCES cache_refresh_work,
    tag text,
    continuation boolean NOT NULL DEFAULT false,
    failures integer NOT NULL DEFAULT 0,
    retry_at timestamptz NOT NULL DEFAULT '-infinity',
    last_error text,
    CHECK (NOT continuation OR tag IS NULL)
);
CREATE INDEX ON cache_refresh_request (work, id);
CREATE UNIQUE INDEX ON cache_refresh_request (work) WHERE continuation;
CREATE INDEX ON cache_refresh_request (work, tag) WHERE failures > 0;

CREATE TABLE cache_refresh_wake (
    id bigint GENERATED ALWAYS AS IDENTITY PRIMARY KEY,
    work text NOT NULL REFERENCES cache_refresh_work,
    available_at timestamptz NOT NULL
);
CREATE INDEX ON cache_refresh_wake (work, available_at);
