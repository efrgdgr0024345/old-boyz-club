-- Proposed SQLite evidence store. Run in a new database, never on the active JSON release.
PRAGMA foreign_keys = ON;
CREATE TABLE document (
    sha256 TEXT PRIMARY KEY NOT NULL CHECK(length(sha256)=64 AND sha256 NOT GLOB '*[^a-f0-9]*'),
    media_type TEXT NOT NULL,
    byte_count INTEGER NOT NULL CHECK(byte_count>=0),
    archive_key TEXT UNIQUE
);
CREATE TABLE source (
    id INTEGER PRIMARY KEY,
    provider TEXT NOT NULL,
    url TEXT NOT NULL UNIQUE,
    etag TEXT,
    last_modified TEXT,
    next_check_at INTEGER
);
CREATE TABLE retrieval (
    id INTEGER PRIMARY KEY,
    source_id INTEGER NOT NULL REFERENCES source,
    checked_at INTEGER NOT NULL,
    http_status INTEGER,
    response_bytes INTEGER NOT NULL CHECK(response_bytes>=0),
    document_hash TEXT REFERENCES document(sha256),
    CHECK(http_status NOT IN (200,304) OR document_hash IS NOT NULL)
);
CREATE INDEX recent_requests ON retrieval(source_id,checked_at DESC);
CREATE TABLE extraction (
    id INTEGER PRIMARY KEY,
    document_hash TEXT NOT NULL REFERENCES document(sha256),
    parser_version TEXT NOT NULL,
    state TEXT NOT NULL CHECK(state IN ('pending','complete','failed')),
    UNIQUE(document_hash,parser_version)
);
CREATE TABLE company (id TEXT PRIMARY KEY NOT NULL, name TEXT NOT NULL);
CREATE TABLE person (id TEXT PRIMARY KEY NOT NULL, display_name TEXT NOT NULL);
CREATE TABLE observation (
    id INTEGER PRIMARY KEY,
    extraction_id INTEGER NOT NULL REFERENCES extraction,
    company_id TEXT NOT NULL REFERENCES company,
    person_id TEXT REFERENCES person,
    reported_name TEXT NOT NULL,
    role TEXT NOT NULL,
    observed_on TEXT NOT NULL,
    appointed TEXT,
    departed TEXT,
    reported_age INTEGER CHECK(reported_age BETWEEN 0 AND 125),
    age_as_of TEXT,
    locator TEXT NOT NULL,
    excerpt TEXT CHECK(length(excerpt)<=500),
    reviewed INTEGER NOT NULL DEFAULT 0 CHECK(reviewed IN (0,1)),
    UNIQUE(extraction_id,company_id,reported_name,role,observed_on,locator)
);
CREATE INDEX career ON observation(person_id,observed_on);
CREATE INDEX roster ON observation(company_id,observed_on);

-- Keep reported appointment evidence separate from board-wide disclosures.
CREATE TABLE appointment_gender (
    person_id TEXT NOT NULL REFERENCES person,
    company_id TEXT NOT NULL REFERENCES company,
    appointed TEXT NOT NULL, -- empty when only a roster observation is available
    reported_gender TEXT NOT NULL CHECK(reported_gender IN ('female','male','other')),
    source_url TEXT NOT NULL CHECK(source_url LIKE 'https://%'),
    reviewed_at INTEGER NOT NULL,
    PRIMARY KEY(person_id,company_id,appointed)
);
CREATE TABLE board_composition (
    company_id TEXT NOT NULL REFERENCES company,
    period TEXT NOT NULL,
    category TEXT NOT NULL,
    unit TEXT NOT NULL CHECK(unit IN ('count','percent')),
    amount REAL NOT NULL CHECK(amount>=0 AND (unit!='percent' OR amount<=100)),
    source_url TEXT NOT NULL,
    PRIMARY KEY(company_id,period,category,unit,source_url)
);
