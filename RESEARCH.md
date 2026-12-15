# Research catalogue

The company and people directories, relationship lists, coverage, comparisons and network use a private SQLite database. The release snapshot is the starting sample. The number of companies, people, board memberships and other links has no application quota. The set of supported live fetchers, the IOZ pilot and the planned top-500 study have independent scopes.

## Add reviewed data

Use PHP 8.2–8.5 with mbstring and PDO SQLite linked against SQLite 3.33 or newer. Keep the database and import files outside the served directory. For a local checkout run the following in the project root.

```sh
php build.php
php public/index.php --import-research < /private/path/reviewed.ndjson
php -S 127.0.0.1:8041 -t public
```

For an installed site, use the hosting account after installation. The loader verifies the active release and opens that installation’s private store.

```sh
php /path/to/loader.php --import-research < /private/path/reviewed.ndjson
```

Imports are append-only and available through the CLI. Use one UTF-8 JSON object per line. Define both endpoints before referencing them. Existing IDs can be referenced directly. The following fictional records illustrate the format.

```jsonl
{"type":"company","id":"demo-harbour","name":"Harbour Research","sector":"Research"}
{"type":"company","id":"demo-vale","name":"Vale Analytics"}
{"type":"person","id":"demo-lee","name":"Alex Lee"}
{"type":"membership","person_id":"demo-lee","company_id":"demo-harbour","year":2024,"role":"Independent director","appointed":"March 2022","source":"https://example.org/harbour/2024#page=7"}
{"type":"relationship","from_kind":"company","from_id":"demo-harbour","label":"funded a project at","to_kind":"company","to_id":"demo-vale","observed":"2024-03","source":"https://example.org/project"}
```

- **Identity.** Use a stable string ID with letters A–Z or a–z, digits, dots, underscores, hyphens or tildes. Company and person IDs have separate namespaces. Display names can repeat. Reuse the same ID across sources only after checking identity. Company `ticker` and `sector` are optional display metadata. Supply a confirmed ASX code for `ticker`. Display names and tickers are never used to infer cross-company identity.
- **Membership.** Submit a `membership` only for a confirmed board seat. Supply `person_id`, `company_id`, integer observation `year`, verbatim `role` and HTTPS `source`. The year range is 1800–2200, matching the scoring model. Optional fields include `appointed`, `detail`, `document`, `ceo_appointed`, `evidence` and `roster_label`. The default is a report with the roster “YYYY annual report”. For a snapshot use `"evidence":"snapshot"` and a dated `roster_label` such as `"2025-03-14"`. Give separate rosters in one year distinct labels beginning with the four-digit year. Only people observed on the same company's same roster become colleagues. Repeated citations and different roles do not duplicate service points.
- **Other relationships.** Use any descriptive `label` and a directed pair of `person` or `company` endpoints. A statement can connect two people, two companies, or one of each. Supply `observed`, HTTPS `source` and optional `detail`. Each endpoint shows the same direction and citation. Multiple labels and observations are allowed. These records and entities without a board seat stay outside the scoring population.
- **Dates and evidence.** Keep published precision. Dates support YYYY, YYYY-MM, YYYY-MM-DD, March 2022 or 5 March 2022. Omit an unknown appointment date. For a verified CEO transition use English month or day precision for both dates as described in [RANKING.md](RANKING.md). The importer stores source links without fetching them. Operators must check the factual claim and permission to use the evidence.
- **Replay and failure.** A batch runs in one transaction. Exact replays add zero records. Invalid input, unresolved endpoints, conflicting definitions of an existing identity or invalid URLs roll back the batch. Correct the reported line and rerun. New observations can supplement older evidence. An import does not silently overwrite an existing identity, delete an old claim or infer a resignation.

## Storage and operation

Local data lives in ignored `data/research.sqlite`. An installed site uses `research.sqlite` in the private installation home, alongside the separate `coverage.sqlite` pilot. The catalogue contains private records, appointments, and the derived ranking. Back up the file using the SQLite backup API or while writes are stopped. Retain the existing installation backups. On first creation, old hosted `appointment-reviews.json` values are copied into SQLite. The old file remains unchanged. Later reviews are stored only in SQLite.

Release or issuer snapshot changes replace the rows from the bundled data while retaining private observations, relationships and referenced identities. The main membership index is rebuilt transactionally when memberships change. Entity-only and relationship-only batches skip that step. A reader sees one committed version. Group related records into batches to amortize indexing work.

The site pages long lists and uses server-side search. The overview's six featured companies, six suggestions per category and six memberships per diagram are presentation windows. Submit search to browse all matches. Large selectors accept stable IDs with lookup suggestions. Scoring uses all eligible memberships regardless of the displayed page. Only edited weights are carried across requests. PHP input limits and URL length still apply to custom scenarios.

SQLite storage, disk space for temporary work, host timeouts and concurrent writes set practical limits. Cohorts compress identical roster histories. A densely connected population where everyone has a unique history can still require quadratic work. Substring search, deep offset pages, statistics and full custom rankings cost more as data grows. The PHP memory setting does not measure SQLite's native memory. Benchmark the real distribution before sizing production hosting. The synthetic test is a functional check, not a production capacity guarantee.

## Verification

```sh
php test-research.php
python3 test-scale.py 5000
python3 test-loader.py
```

The first test checks scoring against the original algorithm, replay, rollback, stable identities and refreshed data. The scale test generates a disposable catalogue, including one director on 5,000 boards and a separate 10,000-person roster. It checks counts, mass conservation, page size, navigation, search, reports and custom weighting with PHP's memory limit set to 48 MiB. The installed test checks the CLI import, sign-in boundary, review forms and update behavior. All three run independently of external data providers.
