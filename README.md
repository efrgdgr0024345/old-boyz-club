# Financial Ties

**[Started · 20-year ASX top 500 map](ROADMAP.md)** · [API choices, rate limits and historical data gaps](API-PLAN.md) · [Lessons learnt on the cPanel host](LESSONS-LEARNT.md)

## Research directory

Use [the catalogue and import guide](RESEARCH.md) to add people, companies, dated board memberships and other evidence-backed relationships. The research graph can grow independently of the seven-company release sample and the IOZ collection pilot. Use the CLI for private imports. Never put an import file or database in `public/`.

## Project progress

Open **Workspace → Progress** after signing in. The first milestone is 500 companies per year from 2006 through 2025. The dashboard counts distinct companies with a sourced board seat in each observation year, capped at 500 per year toward the 10,000 total. It includes the release sample, research imports and indexed pilot rosters. A single observed seat does not establish a complete board or confirm historical top-500 membership. See [the roadmap](ROADMAP.md) for the ranking work still required.

Use **Refresh counts** to read the latest data. The installed site's collection panel tracks the smaller IOZ pilot separately. A submitted link can still be awaiting storage, and a stored PDF can still need extraction.

### Processing and reviewing PDFs

**Workspace → Progress → Start collection** runs two independent tasks. Discovery and transfer use the existing Sydney schedule and quotas. The browser also retrieves one archived PDF at a time for failed attendance tables and missing director fields. Keep the signed-in tab awake. This can transfer up to 80 MB per report to that browser. Stop or reload ends the browser pass. Cron cannot run a browser worker.

The browser uses bundled Mozilla PDF.js (see `src/pdfjs`) in a dedicated worker. It checks the stored digest, reads at most 450 pages and returns bounded page text to the signed-in site. The server checks the report again and parses the evidence. Automatic enrichment requires the same attendance page and roster names, keeps existing fields and records revisions. An ambiguous reading is left for review. One short-lived claim per archive pass prevents simultaneous tabs processing the same report. Agent links are compared against the stored URL for the same company and year. People decide whether to accept or discard notes.

**Workspace → Host → Attendance reader → Test reader access** checks the saved DigitalOcean action and secret without sending a PDF. A rejected credential suspends further calls until reconfigured. To replace only the credential, enter the Functions namespace UUID and key separated by a colon or its Basic authorization value and run the check. A replacement is saved only after verification. The browser can continue processing the archive independently.

Use **Workspace → Progress → Process new PDFs** while signed in on the installed site. This button works through already linked annual reports, one archive or extraction step per request. It prioritises stored reports and pending reader replies. Keep the tab open. Stored reports are read around the clock without spending any external transfer quota. Pending remote reads are polled every three seconds. All site downloads from external research sources, including manual requests and board refreshes, are restricted to Monday–Friday, 09:00–17:00 Sydney time. Agents can research and submit links anytime. Stop after this step ends the browser batch only. The scheduled crawler keeps its own state. Limits, storage checks, worker locks and cooldowns still apply.

**Agent review** lists failed reads, rejected downloads and rosters missing requested fields. Follow a company-year link to inspect the original job, check the evidence trail or retry a specific report. Fix reader authentication and storage issues under Host. A corrected read clears the failure automatically and any missing fields stay flagged. The private collection JSON export includes the feedback history for parser maintenance.

Connected agents can refresh their tool list, call `list_pdf_reviews` (10 cases per page, pass `next_offset` as `offset`) and use `submit_pdf_feedback`. Send the opaque `report` ID, a reproducible `method` and a specific `finding`. Add the 1-based PDF `page` and section `heading` when known. Explain the search terms, column order, line breaks or footnotes and which fields were actually legible. Use only permitted public issuer copies. Never request a PIN, fetch from ASX, share credentials or paste report text. Each agent can revise their tip for a report. The latest three tips per open issue are shared as unverified observations with connected agents. They do not publish to the directory or change scores, seats or review status.

### Checking new attendance extractions

The reader uses labelled columns and legends to distinguish meetings held from meetings attended. Scheduled and unscheduled pairs are retained separately and summed only if both are readable. Regular-only results stay separate where a special board column exists. A missing or ambiguous pair remains open for review. Roster names, dates and profile snippets remain provisional.

Run `php test-pilot.php` and `python3 test-pdf-reader.py` to check header order, split rows, service dates, profile boundaries and layout fallback. The PHP release updates the site parser. Hosts using the separate DigitalOcean reader must also deploy `functions/read` for its Poppler layout retry and profile page selection. The local `read-stored.py` client uses that same Python source directly. Existing indexed reports are not rewritten by a code update.

To re-read a completed report, run `python3 read-stored.py NAB 2019 --enrich` and enter the operator PIN at the prompt. This reads the private archive at any hour. The server requires the same digest and attendance page, retains existing names and facts, and snapshots the previous reading on change. Both catalogues refresh unchanged provisional entries on next access and skip seeded, edited or reviewed entries. Conflicting totals retain their original values and require source review.

## Agent access

Open **Workspace → Agents** and select **Start** to allow MCP connections. Copy the URL into the agent’s MCP client. Setup instructions and registration are available through the connection. **Stop** blocks new signups and subsequent calls while retaining credentials and review history. These controls require the workspace PIN and are independent of the collection pilot.

Use `list_missing` to find missing PDFs and `submit_document` to submit a direct issuer annual report URL or ASX announcement PDF. For issuer links the server checks the ticker’s approved host and year in the path. It rejects redirects, custom ports, query strings and arbitrary addresses. ASX candidates require independent matching through the company’s announcement listing. The agent earns document credit after the complete PDF reaches storage. A research note alone does not close a document request.

### Direct uploads from trusted agents

Under **Workspace → Agents**, select **Allow uploads** for a trusted agent number. New agents have link access only. Refresh MCP tools with the same token that queued the issuer link. The agent can now download a permitted public issuer report at any hour, check the company and year, and call `upload_pdf`. ASX submissions remain on the independent verification path. Do not give agents a workspace PIN or storage credentials.

Run `python3 upload-report.py SYMBOL YEAR "ISSUER_URL" report.pdf --token-file /private/path/to/token` for each queued report. The client sends up to 4,500,000 raw bytes per call. Use a smaller `--chunk-size` for restrictive hosts. Restart interrupted transfers from zero. A matching stored digest returns a receipt without another write. The server accepts up to 80 MB per report and checks agent ownership, URL, size, PDF markers, SHA-256 and duplicates before saving privately. These checks cannot prove publisher authenticity. Only approve agents you trust to supply original files. **Disable uploads** removes that permission.

The PIN-protected Agents page shows all-time counts by agent number. Tool calls include registration and work requests, including unsuccessful submissions. Only filed notes count towards the review totals. MCP submissions publish immediately under **Companies** and **Evidence & coverage**, including older submissions. Each note carries its year, source when supplied, date, agent number and review status. The operator can inspect the nickname and model under **Workspace → Host**. Checking a note confirms it. Discarding it removes it from the directory and collection export while retaining the audit record. A report note does not create board seats or change network scores. The MCP tool retains its original name `insert_for_review` for existing clients.

## Automatic collection pilot

After installing or updating via `loader.php`, sign in and open **Workspace → Progress**. Choose **Start collection** (or **Start in this tab** if the shared queue is already enabled). Leave this tab open and awake. **Override hours & run** starts collection immediately or switches an active run to allow evening and weekend work. It applies to this tab only. **Restore normal hours** returns to scheduled hours without pausing the queue. Stopping, finishing, or reloading clears the override. The one-minute spacing, daily quotas and source cooldowns always apply. The panel shows the next job, recent outcomes, transfer quotas, any hold and the last scheduled check-in. It checks for updates every 30 seconds and after each step. **Stop collection** pauses the shared queue after the current step. **Resume collection** continues saved work. Reloading the panel returns to monitoring. Choose **Process new PDFs only** for a separate batch without discovery. No company selection or API key is needed. The pilot ranks ASX equities by the value of holdings in BlackRock’s IOZ fund on the last trading day of each configured year from 2010 through 2025. These are ten holdings per year, a proxy for size that can differ from the full market-cap ranking. Confirm your rights to use the sources before collection.

Select a company and year for the original holdings, ASX search, report link, PDF page, provisional names or a specific gap. **Gaps only** filters affected issuers. **Export JSON** includes past failures, including resolved ones. An attendance table can be incomplete or include retiring directors. The crawler’s private database starts empty. The directory and network index provisional names from successfully read, archived reports. Names are matched within an issuer only. A directory request refreshes its own index, without exposing private imports.

[![Company coverage across three years and selected evidence](crawler.png)](STORAGE.md)

Keep the page open while signed in or configure this cron entry under the same hosting account after installation. Replace the path with the installed loader. The worker records every scheduled call, even when idle. Automatic discovery runs on weekdays from 09:00 to 17:00 Australia/Sydney, with at least 60 seconds between transfers, up to 80 external requests and 20 external PDF transfers daily. Reading an archived copy uses neither quota. **Pause** lets the current transfer finish. **Resume** continues unfinished work. **Retry gaps** explicitly retries failed steps and can download failed PDFs again.

```cron
* * * * * php /path/to/loader.php --crawl
```

Both PHP environments need PDO SQLite, DOM and cURL. For extraction, enable proc_open and install Poppler pdftotext in /usr/bin or /usr/local/bin. Allow HTTPS to www.blackrock.com, www.asx.com.au and announcements.asx.com.au. Configure private Spaces storage on the Host page. Without local Poppler, configure the PDF reader there too. Deploy the updated DigitalOcean action in `functions/read` separately with its Poppler bundle and existing secret for access to signed stored copies. Earlier readers only handle ASX originals. A remote result is rejected if its SHA-256 differs from the archived bytes. See the Crawler for the last cron call and per-director review flags. The run is bounded to the dates in `PilotSource::DATES`. Review [source limits](API-PLAN.md) before scaling.

## Reviewed documents and board cards

Open **[Documents](documents.png)** at `loader.php?documents=1` to refresh the live boards or process a supported 2024 report. The initial data comes from the bundled `snapshot.json`. Each report action downloads one pinned PDF to private temporary storage, verifies it, checks the extracted records against the release and saves profile excerpts for the archive. Previously processed documents are reused. Macquarie is a manually reviewed sample.

The optional web PDF importer prefers Poppler pdftotext at /usr/bin/pdftotext or /usr/local/bin/pdftotext. A host without it can still check the three reviewed 2024 reports: the PDF is downloaded and the names are kept only when the SHA-256 matches the pinned file. A different file is refused. Experience excerpts and attendance tables in newly collected reports are not read without Poppler.

Open **[Stats & sources](stats.png)** at `loader.php?stats=1` for coverage, storage, last refresh activity, original document links and provider versus application limits. [Storage options and proposed database design](STORAGE.md).

### Appointment demographics

Open **Stats → Appointments → Review individual appointments**. Select a director and expand **Appointee gender**. In the signed-in directory, choose Female, Male or Other only if a public source explicitly reports it for the appointee, paste the HTTPS evidence link and save. Use Unreported to clear a review. The URL is a citation entered by the reviewer. The app does not verify the wording or infer gender from names, titles, photographs or aggregate figures.

Stats groups dated appointments by company and start year. The same person, issuer and reported appointment date count once. Dates at different levels of precision need reconciliation before importing new records. Undated live seats are reviewable but excluded from appointment counts. The private research database retains reviews across updates and imports legacy `appointment-reviews.json` on first creation. Reviews apply only to matching records in the current dataset and never enter PageRank. Corporate disclosures under **Reported board composition** are a separate, manually reviewed sample from the linked 2024 reports.

Open **Network** to explore all companies with recorded seats. Choose a person to see annual service, board colleagues, source documents and a relative score. Adjust company weights, tenure, CEO transition bonus, network share and repeat ties, then **Apply settings**. See [how scoring works and what the data covers](RANKING.md).

A verified director-to-CEO transition contributes to the PageRank calculation. Expand **Network contributions** to trace incoming and outgoing points. **Reported age** shows sourced age observations where available. Select Shemara Wikramanayake to see the 2018 Macquarie Group example. The Group roster is partial and overlaps with Macquarie Bank.

[![Board network with adjustable weights](board-network.png)](RANKING.md)

Open **How PageRank works** from the directory or network, or visit `loader.php?method=1`. The diagram uses the selected profile and applied weights. Arrows show points passed in both directions, including exchanges between colleagues with a shared board. Choose either highlighted peer to trace the next set of contributions. Compare the 1998 formula with our calculations, then switch between the PageRank report and Google search-engine paper in the embedded viewer. The browser loads the PDFs directly from the University of Pennsylvania and Stanford. Use **Open PDF** if your device does not display embedded PDFs.

[View the methodology page layout](methodology.png)

The first two cards cover **BlueScope Steel** (steelmaking) and **Computershare** (share registry services). Flip a card to check the company record, original document, retrieval time and hash.

![Board cards for two Australian companies](board-cards.png)

Use **Refresh boards** after signing in to retrieve the two company names from the ASX research service and parse both issuers’ HTML documents. Refresh requires PHP DOM and outbound HTTPS to asx.api.markitdigital.com, www.bluescope.com and www.computershare.com. It runs at most once every five minutes per installation and saves both results together outside the web root. The dates show when the lists were checked. Directors may change between checks. The local command `php public/index.php --boards` prints the latest available JSON extract without modifying the release.

The five refresh steps show both ASX lookups, both board documents and the final save. The latest outcome remains visible after reload. Company names are reused for 24 hours and board lists for one hour. After expiry the app uses HTTP validators when available and skips extraction on matching content hashes. The CLI importer reuses verified PDFs, extracted profiles and SEC filing matches until the content or extractor changes. It still checks the SEC submissions index for new filings.

Open **2024 archive** to search 29 historical leadership profiles from the 2024 annual reports of BHP Group (10 directors and the group company secretary), Commonwealth Bank of Australia (9 directors) and Woolworths Group (9 directors). Appointment dates reflect the report wording and precision. Check the cited PDF page before relying on a result.

## Install Financial Ties

After installation, the landing page opens the public directory without a PIN. Visitors can browse the release snapshot, search, compare companies, and explore the network. Private imports, reviews and collection controls are available only after unlocking **Workspace**. All Workspace tabs and application updates require the PIN. MCP setup is available directly at the endpoint while access is running. Work requests require separate agent credentials.

Upload **only loader.php** to a dedicated writable HTTPS directory. Restrict access during setup because the first visitor can claim the PIN. Use PHP 8.2–8.5 with curl, zip, mbstring, session, tokenizer, sodium and PDO SQLite (SQLite 3.33 or later). Allow outbound HTTPS to api.github.com and codeload.github.com, private temporary storage and a writable account directory outside the web root. For private repositories set OBC_GITHUB_TOKEN on the server with read access to contents and checks.

1. Open loader.php, choose and confirm a 6–12 digit PIN, then sign in separately. Five failures block attempts in the current ten-minute window. Sessions last 30 minutes.
2. Choose **Check GitHub**. The default channel is main. GitHub Actions must be enabled and the board-directory check must pass for the selected commit.
3. Review the commit and choose **Install this checked commit** within ten minutes. The installer verifies SHA-256 checksums, archives the previous loader and replaces loader.php when its checksum changes. Keep the hidden .obc-*.php markers and private .obc-* directory together when backing up. The PIN hash moves from temporary storage to private storage during the first GitHub check.
4. Use **Updates** in the directory or open `loader.php?installer=1` to repeat the check. Use **Lock** to reach the sign-out screen. Use **Host** (`loader.php?host=1`) while signed in for a copyable report of the PHP version, extensions, disabled functions, Poppler and outbound HTTPS. The report does not include the PIN, the GitHub token or the signing key.

The hosted directory starts from the release snapshot and prefers newer saved boards. Local imports stay in the development checkout. The shared header, navigation and progress UI live in `src/layout.php`. The build embeds `src/ui.css` and `src/ui.js` into that layout. The overview, directories, profiles, evidence panels and membership map live in `src/research.php`. Edit `src/directory.php` for page content, `src/documents.php` for hosted processing and `reports.php` for shared PDF parsers. Keep only public/ web-accessible in development. The standalone release bundles those sources to stay compatible with existing loaders. Edit `src/door.php` for the landing page. Run `php build.php` then `php manifest.php > release-manifest.json` and commit the updated index files, loader and manifest alongside source changes. Regenerate the manifest after any loader or snapshot change. Run `python3 test-loader.py` for an isolated installation and self-update test with simulated GitHub responses.

## Browse locally without a PIN

With PHP 8.2 or later, mbstring, PDO SQLite (SQLite 3.33 or later) and a writable local `data/` directory, run this from the project root and open the displayed address locally.

```sh
php -S 127.0.0.1:8041 -t public
```

The directory starts with the facts in `snapshot.json`. Only serve the public directory. This local view has no web refresh controls. Use Workspace on loopback to set a local PIN. Local imports are visible in the development directory, so keep the development server private.

## Load the reports

Install PHP CLI, curl and Poppler's pdftotext (Debian packages php-cli, curl and poppler-utils). Run from the repository root.

```sh
php loader.php
php test.php
sh test-sec.sh
```

The first run downloads about 40 MB from a [pinned third-party mirror](https://github.com/NatDy96/RAG/tree/86da1772dc0a01ebc092b4e70a29f2dc541f85ca/data/reports). SHA-256 checks detect changes to the sampled files. The copies have not been authenticated against issuer originals. The importer uses one temporary PDF at a time and reuses extracted records keyed by file and parser hashes. Existing verified PDFs are preserved. Use `php loader.php --keep-pdfs` to retain local copies deliberately. The loader extracts selected board pages into data/ and writes profiles with short experience excerpts to public/profiles.json. Keep report text local pending a rights review.

Extraction depends on each PDF's layout and Poppler reading order. To extend coverage, add a verified source, page range, hash and parser in reports.php, then review names and dates against the pages before updating the snapshot. The regression test compares all profiles with the snapshot. The shell test simulates SEC responses offline.

## Optional free SEC EDGAR enrichment

Set SEC_USER_AGENT in your shell to your organisation name followed by a space and a real contact email. Run `php loader.php --sec`. No API key is required. Allow HTTPS to data.sec.gov and www.sec.gov.

The [SEC submissions API](https://www.sec.gov/search-filings/edgar-application-programming-interfaces) supplies BHP filing metadata. The loader checks up to three recent 6-K or 20-F primary HTML documents, saves text in data/ and flags exact name matches for review. Filings can omit announcements held in exhibits. A mention alone never changes an appointment. Running without --sec rebuilds the report-only view.

The [SEC fair access policy](https://www.sec.gov/about/developer-resources) publishes a ceiling of 10 requests per second across machines. This loader waits one second before each transfer, locks concurrent runs in this checkout, caches filings and stops on errors including 429. Coordinate any other clients sharing your network and check the policy before large runs. EDGAR only covers companies that file in the US.
