# API and document acquisition plan

[Tracking issue #1](https://github.com/efrgdgr0024345/old-boyz-club/issues/1) · [Scope and milestones](ROADMAP.md)

## What runs today

| Source | Use | Published limit | Application policy |
| --- | --- | --- | --- |
| [ASX research company header via Markit Digital](https://asx.api.markitdigital.com/asx-research/1.0/companies/BSL/header) | Resolve BSL and CPU to company names and verify symbols. This website endpoint can change. | No public quota or bulk-use entitlement confirmed | One GET per symbol, sequential. Pilot only. |
| [BlueScope](https://www.bluescope.com/our-company/who-we-are/our-leadership) and [Computershare](https://www.computershare.com/corporate/about-us/board-of-directors) | Download HTML and extract names and roles from board sections | No confirmed public quota | One GET per issuer. No background polling. Retain source URL, retrieval time and SHA-256. |
| [GitHub REST](https://docs.github.com/en/rest/using-the-rest-api/rate-limits-for-the-rest-api) | Release lookup, checks, manifest and archive | Usually 60 requests/hour per IP unauthenticated or 5,000/hour per authenticated user. Secondary limits apply. | Manual check, then recheck before install. A release check uses three API calls, installation usually two more. |
| [SEC EDGAR](https://www.sec.gov/about/developer-resources) | Optional BHP filing mentions in the legacy CLI importer | 10 requests/second across all machines for one user | Identify contact, serialize, pause one second between transfers, stop on refusal. Limited to US filers. |

A cold pilot refresh takes four GETs. Fresh cached lookups (24 hours) and board documents (one hour) need no requests. On expiry, ETag or Last-Modified can avoid transferring the body. A matching SHA-256 avoids parsing even if the server returns the full document. It waits one second between requests, caps each decoded document at 5 MB and stops on any HTTP error, including 429. The signed-in web action shares a five-minute cooldown per installation, or at most 12 starts and 48 GETs per hour. CLI and CI runs have separate budgets. Coordinate runs manually. Normal card views read saved data. A failed refresh leaves both cards intact.

## Proposed historical sources

1. **Universe and rankings.** Use the [ASX company list](https://www.asx.com.au/asx/research/ASXListedCompanies.csv) for present-day cross-checks only. Request a sample of point-in-time securities, corporate actions, shares outstanding and closing prices from [ASX historical data](https://www.asx.com.au/connectivity-and-data/information-services) or a licensed Australian data vendor. Prefer annual bulk files to per-symbol requests. Confirm delistings, stapled securities, corporate identifiers and redistribution rights before buying or scaling.
2. **Board changes.** Evaluate an ASX company announcements feed through [ASX information services](https://www.asx.com.au/connectivity-and-data/information-services) for annual reports, director appointments, retirements and Appendix 3X/3Z notices. Compare a sample against issuer archives. Extract section, date and document hash. Review OCR and ambiguous people manually. Neither an API quote nor an announcement publication date alone establishes an effective appointment date.
3. **Identifiers.** Consider [OpenFIGI mapping](https://www.openfigi.com/api/documentation) for securities only. Published mapping limits are 25 requests/minute and 10 jobs/request without a key, or 25 requests/6 seconds and 100 jobs/request with a key. Start at 10 requests/minute with 10 jobs each, cache matches and review multiple results. A FIGI identifies a financial instrument, not a person or a permanent company identity.

The historical feeds are proposed, with pricing, quotas, archive completeness and reuse rights unconfirmed. Request written terms and test one prior year for both companies first. Do not run the pilot endpoint across 500 companies. A naive pass would take 1,000 GETs per snapshot and would still miss changes between snapshots.

## Before scaling

Use one queue per provider shared across workers. Configure contracted limits and daily cost ceilings, honor Retry-After and quota reset headers, pause on 401/403/429, and retry transient 5xx responses at most three times with exponential backoff and jitter. Deduplicate by document ID and hash. Track retrieval failures, unmatched directors, coverage and source dates separately. Keep keys server-side. These queue controls are planned work.
