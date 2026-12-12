-- Tidkula 0.0.1 schema. MPL-2.0. Executed explicitly by tidkula:setup.
PRAGMA foreign_keys = ON;

CREATE TABLE tidkula_source (
    id INTEGER PRIMARY KEY,
    descriptor_uri TEXT NOT NULL UNIQUE,
    publisher_uri TEXT NOT NULL UNIQUE,
    descriptor_checked_at TEXT, -- Last successfully applied descriptor read; separate from sync completion.
    publisher_url TEXT, -- Optional original descriptor website.
    publisher_name TEXT, -- Original descriptor name as a JSON string or language object.
    configured_feed_id TEXT,
    feed_id TEXT NOT NULL,
    feed_url TEXT NOT NULL,
    feed_epoch TEXT NOT NULL,
    feed_min_cursor INTEGER NOT NULL DEFAULT 0 CHECK (feed_min_cursor = 0),
    poll_interval INTEGER NOT NULL CHECK (poll_interval > 0),
    license_uri TEXT,
    active_generation TEXT,
    active_next_uri TEXT,
    pending_generation TEXT,
    pending_next_uri TEXT,
    enabled INTEGER NOT NULL DEFAULT 1 CHECK (enabled IN (0, 1)),
    status TEXT NOT NULL DEFAULT 'new'
        CHECK (status IN ('new', 'ok', 'partial', 'error', 'disabled')),
    monitor_started_at TEXT NOT NULL,
    last_attempt_at TEXT,
    last_success_at TEXT,
    consecutive_failures INTEGER NOT NULL DEFAULT 0 CHECK (consecutive_failures >= 0),
    retry_after_at TEXT,
    last_error_code TEXT,
    last_error_detail TEXT,
    last_error_debug TEXT,
    hide_on_failure INTEGER NOT NULL DEFAULT 0 CHECK (hide_on_failure IN (0, 1)),
    failure_threshold INTEGER,
    stale_after_seconds INTEGER,
    hidden_since TEXT,
    policy_due_at INTEGER,
    visibility_after_generation TEXT,
    visibility_after_id INTEGER CHECK (visibility_after_id IS NULL OR visibility_after_id >= 0),
    CHECK ((visibility_after_generation IS NULL) = (visibility_after_id IS NULL)),
    CHECK (hide_on_failure = 0 OR
        (failure_threshold IS NOT NULL AND failure_threshold > 0
         AND stale_after_seconds IS NOT NULL AND stale_after_seconds > 0))
);

CREATE TABLE tidkula_feed_state (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    feed_id TEXT NOT NULL,
    feed_url TEXT NOT NULL,
    epoch TEXT NOT NULL,
    last_change INTEGER NOT NULL DEFAULT 0
        CHECK (last_change BETWEEN 0 AND 9007199254740991),
    min_cursor INTEGER NOT NULL DEFAULT 0
        CHECK (min_cursor = 0)
);
-- Setup creates the singleton with a fresh epoch. Opening a connection never resets it.

CREATE TABLE tidkula_publication (
    id INTEGER PRIMARY KEY,
    publisher_uri TEXT NOT NULL,
    publication_uri TEXT NOT NULL UNIQUE,
    origin_revision INTEGER CHECK (origin_revision BETWEEN 1 AND 9007199254740991),
    origin_hash TEXT,
    origin_status TEXT CHECK (origin_status IN ('active', 'withdrawn')),
    publication_json TEXT,
    origin_updated_at TEXT,
    expires_at TEXT,
    hidden_reason TEXT
        CHECK (hidden_reason IN ('expired', 'source-unreachable', 'source-removed', 'no-source')),
    structure TEXT CHECK (structure IN ('collection', 'entry')),
    search_text TEXT,
    sort_name TEXT, -- Case/diacritic-independent local directory key.
    location_text TEXT, -- Folded physical name/city/region/postal code/country.
    publication_bytes INTEGER NOT NULL DEFAULT 0 CHECK (publication_bytes >= 0),
    sort_undated INTEGER NOT NULL DEFAULT 1 CHECK (sort_undated IN (0, 1)),
    sort_start INTEGER NOT NULL DEFAULT 0,
    time_kind TEXT CHECK (time_kind IN ('interval', 'instant', 'start', 'date')),
    start_utc TEXT,
    end_utc TEXT,
    start_date TEXT,
    end_date TEXT,
    timezone TEXT,
    location_country_code TEXT,
    location_region TEXT,
    location_postal_code TEXT,
    location_locality TEXT,
    location_latitude REAL CHECK (location_latitude BETWEEN -90 AND 90),
    location_longitude REAL CHECK (location_longitude BETWEEN -180 AND 180),
    export_state TEXT NOT NULL DEFAULT 'absent'
        CHECK (export_state IN ('absent', 'updated', 'deleted')),
    export_change INTEGER UNIQUE CHECK (export_change BETWEEN 1 AND 9007199254740991),
    CHECK (sort_undated = 0 OR sort_start = 0),
    CHECK ((location_latitude IS NULL) = (location_longitude IS NULL)),
    CHECK (
        (origin_revision IS NULL AND origin_status IS NULL AND origin_hash IS NULL)
        OR
        (origin_revision IS NOT NULL AND origin_status IS NOT NULL AND origin_hash IS NOT NULL)
    ),
    CHECK (
        (export_state = 'absent' AND export_change IS NULL)
        OR (export_state IN ('updated', 'deleted') AND export_change IS NOT NULL)
    ),
    CHECK (export_state <> 'updated' OR
        (publication_json IS NOT NULL AND hidden_reason IS NULL)),
    CHECK (origin_status <> 'withdrawn' OR
        (publication_json IS NOT NULL AND structure IS NULL AND search_text IS NULL
         AND expires_at IS NULL AND time_kind IS NULL
         AND start_utc IS NULL AND end_utc IS NULL
         AND start_date IS NULL AND end_date IS NULL
         AND location_country_code IS NULL AND location_region IS NULL
         AND location_postal_code IS NULL AND location_locality IS NULL
         AND location_latitude IS NULL AND location_longitude IS NULL))
);

CREATE TABLE tidkula_source_item (
    source_id INTEGER NOT NULL REFERENCES tidkula_source(id),
    generation TEXT NOT NULL,
    publication_id INTEGER NOT NULL REFERENCES tidkula_publication(id),
    upstream_modified INTEGER NOT NULL
        CHECK (upstream_modified BETWEEN 1 AND 9007199254740991),
    present INTEGER NOT NULL CHECK (present IN (0, 1)),
    PRIMARY KEY (source_id, generation, publication_id)
);

CREATE TABLE tidkula_relation (
    publication_id INTEGER NOT NULL REFERENCES tidkula_publication(id) ON DELETE CASCADE,
    predicate TEXT NOT NULL,
    target TEXT NOT NULL,
    PRIMARY KEY (publication_id, predicate, target)
);

CREATE INDEX tidkula_publication_expiry ON tidkula_publication (origin_status, expires_at);
CREATE INDEX tidkula_publication_time ON tidkula_publication (time_kind, start_utc, end_utc);
CREATE INDEX tidkula_publication_dates ON tidkula_publication (time_kind, start_date, end_date);
CREATE INDEX tidkula_source_item_publication ON tidkula_source_item (publication_id, present);
CREATE INDEX tidkula_relation_target ON tidkula_relation (predicate, target);


-- Search order is fixed at ingestion: supplied-zone all-day first valid instant,
-- otherwise midnight UTC; undated last and publication URI as exact tie-breaker.
CREATE INDEX tidkula_publication_order
    ON tidkula_publication (sort_undated, sort_start, publication_uri)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL;

-- Portable exact memberships. Missing contentLanguages has no language rows.
-- No copied sort/eligibility state and no FK to arbitrary vocabulary URIs.
CREATE TABLE tidkula_search_membership (
    kind TEXT NOT NULL CHECK (kind IN ('type', 'language', 'language-base')),
    value TEXT NOT NULL,
    publication_id INTEGER NOT NULL REFERENCES tidkula_publication(id) ON DELETE CASCADE,
    PRIMARY KEY (kind, value, publication_id)
) WITHOUT ROWID;
CREATE INDEX tidkula_search_membership_publication ON tidkula_search_membership (publication_id);

-- Folded text and physical location share the existing external-content trigram table.
-- Column membership narrows each probe without positions; reads verify the exact substring.
CREATE VIRTUAL TABLE tidkula_publication_fts USING fts5(search_text, location_text,
    content='tidkula_publication', content_rowid='id',
    tokenize='trigram case_sensitive 1', detail=column, columnsize=0);
CREATE TRIGGER tidkula_publication_fts_insert AFTER INSERT ON tidkula_publication
WHEN new.search_text IS NOT NULL OR new.location_text IS NOT NULL BEGIN
    INSERT INTO tidkula_publication_fts(rowid, search_text, location_text) VALUES (new.id, new.search_text, new.location_text);
END;
CREATE TRIGGER tidkula_publication_fts_delete AFTER DELETE ON tidkula_publication
WHEN old.search_text IS NOT NULL OR old.location_text IS NOT NULL BEGIN
    INSERT INTO tidkula_publication_fts(tidkula_publication_fts, rowid, search_text, location_text)
        VALUES ('delete', old.id, old.search_text, old.location_text);
END;
CREATE TRIGGER tidkula_publication_fts_update AFTER UPDATE ON tidkula_publication
WHEN old.search_text IS NOT new.search_text OR old.location_text IS NOT new.location_text OR old.id IS NOT new.id BEGIN
    INSERT INTO tidkula_publication_fts(tidkula_publication_fts, rowid, search_text, location_text)
        SELECT 'delete', old.id, old.search_text, old.location_text WHERE old.search_text IS NOT NULL OR old.location_text IS NOT NULL;
    INSERT INTO tidkula_publication_fts(rowid, search_text, location_text)
        SELECT new.id, new.search_text, new.location_text WHERE new.search_text IS NOT NULL OR new.location_text IS NOT NULL;
END;

-- Replaces redundant UNIQUE(publisher_uri, publication_uri): publication_uri is already unique.
-- Publisher queries seek directly in this active-retained order, without a candidate-size cliff.
CREATE INDEX tidkula_publication_publisher_order
    ON tidkula_publication (publisher_uri, sort_undated, sort_start, publication_uri)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL;

-- Bounded local policy work; these are source deadlines/frontiers, not copied publication eligibility.
CREATE INDEX tidkula_source_policy_due ON tidkula_source (policy_due_at, id)
    WHERE enabled = 1 AND hide_on_failure = 1 AND hidden_since IS NULL AND policy_due_at IS NOT NULL;
CREATE INDEX tidkula_source_visibility_pending ON tidkula_source (id) WHERE visibility_after_id IS NOT NULL;
CREATE INDEX tidkula_publication_export_expiry ON tidkula_publication (expires_at, id)
    WHERE origin_status = 'active' AND export_state = 'updated' AND expires_at IS NOT NULL;
CREATE INDEX tidkula_publication_expiry_restore ON tidkula_publication (expires_at, id)
    WHERE origin_status = 'active' AND hidden_reason = 'expired' AND publication_json IS NOT NULL;
CREATE INDEX tidkula_publication_payload_expiry ON tidkula_publication (expires_at, id)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL AND expires_at IS NOT NULL;

-- Local bounded directory order; DATE search retains its independent order.
CREATE INDEX tidkula_publication_name ON tidkula_publication (sort_name, publication_uri)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL;
CREATE INDEX tidkula_publication_structure_name ON tidkula_publication (structure, sort_name, publication_uri, expires_at)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL;

CREATE INDEX tidkula_publication_browse_date ON tidkula_publication (sort_undated, sort_start, sort_name, publication_uri)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL;
CREATE INDEX tidkula_publication_browse_past ON tidkula_publication (sort_undated, sort_start DESC, sort_name, publication_uri)
    WHERE origin_status = 'active' AND publication_json IS NOT NULL;
