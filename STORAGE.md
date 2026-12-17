# Document storage

## Research directory

See [the live research catalogue](RESEARCH.md) for the SQLite schema implementation in `src/store.php`, private backups, ingestion, and performance tests. This database holds imported data and reviews in addition to derived indexes. The proposed document-fetch schema below has a different purpose.

## Crawler

The signed-in Crawler tab creates `coverage.sqlite` under the installation’s private home, outside the release directory. Keep this file in private backups. The CLI and web worker share one file lock and one queue. The run table holds the state and earliest permitted restart. Jobs with place zero represent annual holdings. The other jobs are keyed by year and rank, unique by ticker in that year. An unavailable holdings file leaves ten unknown slots. A dash in a verified year means outside the selected holdings.

Jobs store stage, outcome, reason, checked time, issuer, fund weight, announcement and PDF links, hash, page and provisional names. Events retain each completed attempt including failed stages, time, URL, reason, available size and hash. The UI shows the last 300 events. The JSON export includes all events. An interrupted running step is eligible again. Completed rows survive updates and retries. The worker archives the full PDF under a private, SHA-256-based Spaces key before extraction. Local staging files are temporary. The application retains provenance and per-director facts in coverage.sqlite and tracks imported digests in indexed_reports. A repeated PDF hash across different jobs raises a gap for review. A hard kill can leave a temporary file.

Attendance extraction uses Poppler text and heuristics. It may miss rows, misread footnotes or select a partial table. Compare the linked PDF before relying on a name. Exact printed names match only within one ticker. A new spelling can split identities. Dates, concurrent service, full membership, gender and executive transitions require independent evidence.

## Board cards and Documents

The hosted PHP release uses a reviewed JSON snapshot and private JSON cache. The ASX endpoint returns company names and symbols. The issuer websites supply the board lists. PHP reads the HTML in memory and validates the names, roles, director count, chair and CEO before publishing both boards. The most recent successful refresh replaces earlier cards. Preserve historical observations separately before expanding the pilot.

The CLI importer and the hosted Documents tab share extraction rules. The hosted importer streams a selected PDF to private temporary storage, checks its pinned hash, validates the extracted records against the snapshot and caches the profiles for the archive. The hosted importer also archives the verified PDF in the configured Space. It removes local temporary files in a finally block. The CLI importer downloads three reports from a pinned mirror, verifies SHA-256, calls Poppler on selected pages and applies report-specific rules. It keeps selected text and compact profiles locally. New PDFs are temporary unless you select `--keep-pdfs`. Existing PDFs stay in place. A valid extraction cache avoids another download and parse. Changes to the pinned hash or parser trigger new work. A process killed before cleanup can leave a temporary file. The Macquarie sample was reviewed separately. Optional SEC imports still cache filing HTML and text locally. No external AI service processes these sources.

The four cited 2024 PDF copies measured 46,176,231 bytes in total. The current 27,903-byte snapshot also includes the two web boards and omits full text. These sizes describe different content. At this small sample’s mean size, 500 companies × 20 years × one report would be about 115 GB before backups. Actual report sizes and the number of filings will vary.

## Recommended design for historical ingestion

Prefer licensed structured appointment and departure feeds. Next use official HTML disclosures and filings. Use PDFs for missing detail or evidence. Check reuse terms first. Scanned reports may need OCR and manual verification.

[SQLite design](storage.sql) is a proposed schema. The loader does not migrate the live installation. Use UTC seconds for fetch timestamps and dates at their published precision for observations (YYYY, YYYY-MM or YYYY-MM-DD).

1. Look up the source URL and freshness window. Record HTTP outcomes and sizes. On 304 reference the previous content hash. Retain failures without replacing valid evidence.
2. Store one document per SHA-256. Map multiple source URLs and retrievals to the same content. Reuse completed extractions by hash and parser version. Record fresh checks separately from extraction dates.
3. Store short evidence, page or section, company ID, reported identity, role, age provenance and appointment or departure dates if stated. Keep unresolved names separate. Allow a single report to support multiple companies.
4. Review identity matches, dates and conflicting evidence before converting observations into service intervals. Repeated reports of a standing appointment count once. Missing names alone do not establish departure. Rebuild ranking inputs from reviewed intervals.
5. By default retain links, hashes and minimal evidence. A link may change and a hash cannot reproduce lost content. Where licensing permits and long-term verification matters, save one immutable copy per hash in private object storage with a retention policy. Keep only the object key in SQL. Apply deletion rules only after a validated extraction and any required archive write.

See [API policy](API-PLAN.md) for provider limits and planned coordination across workers.

If the remote reader refuses its credential, discovery continues and each affected stored report remains a gap. Update the function credential under Host, then retry gaps. For recovery on a trusted computer with Poppler, run python3 read-stored.py WBC 2025 with the relevant ticker and year. This prompts for the live Workspace PIN, verifies the downloaded bytes and returns selected text pages for the server to parse. Only trusted operators should perform this step. The server can match the digest to a stored job but cannot independently verify the submitted text without a working reader.
