-- Tally — its table, beside the accounts in the shared database.
--
-- Applied automatically by lib.php on first request; see tally_migrate().
-- Every statement must be safe to re-run.

-- Every change gets the next number, so a phone can ask for "everything since
-- the last one I saw" without trusting any clock.
CREATE SEQUENCE IF NOT EXISTS tally_rev;

-- What each person's phones have saved to their account: sessions with their
-- markers, and the folders they're grouped in. Kept as the app's own JSON, so
-- the app can change shape without a migration here. A deleted one stays as a
-- row with deleted = true and no data, so the deletion reaches their other
-- devices too.
CREATE TABLE IF NOT EXISTS tally_items (
    user_id    bigint      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    -- 'session' or 'folder'. A key of TALLY_KINDS in lib.php.
    kind       text        NOT NULL,
    -- The app's own id for it, made on the phone.
    id         text        NOT NULL,
    data       jsonb,
    -- When it was last changed on whichever device changed it, in ms. The
    -- later change wins.
    updated    bigint      NOT NULL,
    deleted    boolean     NOT NULL DEFAULT false,
    rev        bigint      NOT NULL DEFAULT nextval('tally_rev'),
    saved_at   timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (user_id, kind, id)
);
CREATE INDEX IF NOT EXISTS tally_items_rev_idx ON tally_items (user_id, rev);

-- Desktop sync (desktop.php, sync.php): one row per computer someone has set
-- up to keep their sessions' files in a folder. Made with a setup code, which
-- the install command trades once for the computer's own key; only the hashes
-- of either are kept. Disconnecting sets revoked_at rather than deleting.
CREATE TABLE IF NOT EXISTS tally_desktop_keys (
    id            bigserial   PRIMARY KEY,
    user_id       bigint      NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    name          text        NOT NULL DEFAULT '',
    -- Until the install command has run: the setup code's hash and when it stops working.
    setup_hash    text        UNIQUE,
    setup_expires timestamptz,
    -- Once it has: the computer's key's hash.
    token_hash    text        UNIQUE,
    os            text        NOT NULL DEFAULT '',
    created_at    timestamptz NOT NULL DEFAULT now(),
    connected_at  timestamptz,
    last_used_at  timestamptz,
    revoked_at    timestamptz
);
CREATE INDEX IF NOT EXISTS tally_desktop_keys_user_idx ON tally_desktop_keys (user_id) WHERE revoked_at IS NULL;

-- The clock a leader phone has synced to the camera, for a person's follower
-- phones to take. One row per person. `at_ms` is server time (ms) at which the
-- clock read `frames`, so phones with slightly different clocks agree on it.
CREATE TABLE IF NOT EXISTS tally_clock (
    user_id   bigint           PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    frames    double precision NOT NULL,
    at_ms     bigint           NOT NULL,
    rate_id   text             NOT NULL,
    source    text             NOT NULL,
    device    text             NOT NULL,
    name      text             NOT NULL DEFAULT '',
    seq       bigint           NOT NULL DEFAULT 1,
    saved_at  timestamptz      NOT NULL DEFAULT now()
);
