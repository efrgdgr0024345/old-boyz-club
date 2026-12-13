# Old Boyz Club

Search 29 historical leadership profiles from the 2024 annual reports of BHP Group (10 directors and the group company secretary), Commonwealth Bank of Australia (9 directors) and Woolworths Group (9 directors). Appointment dates reflect the report wording and precision. Check the cited PDF page before relying on a result.

## Browse

With PHP 8.2 or later, run this from the project root and open the displayed address locally.

```sh
php -S 127.0.0.1:8041 -t public
```

The directory starts with the facts in `snapshot.json`. Only serve the public directory. Downloads and extraction run from the command line.

## Load the reports

Install PHP CLI, curl and Poppler's pdftotext (Debian packages php-cli, curl and poppler-utils). Run from the repository root.

```sh
php loader.php
php test.php
sh test-sec.sh
```

The first run downloads about 40 MB from a [pinned third-party mirror](https://github.com/NatDy96/RAG/tree/86da1772dc0a01ebc092b4e70a29f2dc541f85ca/data/reports). SHA-256 checks detect changes to the sampled files. The copies have not been authenticated against issuer originals. Subsequent runs reuse verified PDFs. The loader extracts selected board pages into data/ and writes profiles with short experience excerpts to public/profiles.json. Keep report text local pending a rights review.

Extraction depends on each PDF's layout and Poppler reading order. To extend coverage, add a verified source, page range, hash and parser in reports.php, then review names and dates against the pages before updating the snapshot. The regression test compares all profiles with the snapshot. The shell test simulates SEC responses offline.

## Optional free SEC EDGAR enrichment

Set SEC_USER_AGENT in your shell to your organisation name followed by a space and a real contact email. Run `php loader.php --sec`. No API key is required. Allow HTTPS to data.sec.gov and www.sec.gov.

The [SEC submissions API](https://www.sec.gov/search-filings/edgar-application-programming-interfaces) supplies BHP filing metadata. The loader checks up to three recent 6-K or 20-F primary HTML documents, saves text in data/ and flags exact name matches for review. Filings can omit announcements held in exhibits. A mention alone never changes an appointment. Running without --sec rebuilds the report-only view.

The [SEC fair access policy](https://www.sec.gov/about/developer-resources) publishes a ceiling of 10 requests per second across machines. This loader waits one second before each transfer, locks concurrent runs in this checkout, caches filings and stops on errors including 429. Coordinate any other clients sharing your network and check the policy before large runs. EDGAR only covers companies that file in the US.
