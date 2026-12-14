# Lessons learnt

Written from the host report of 14 December 2026 and from trying to read the pinned 2024 reports without Poppler. The account is the cPanel site at `easyai.com.au`, PHP 8.5.13 on LiteSpeed.

## The host was already able to run the site

The report listed no blockers. The extensions the installer requires were loaded, including `curl`, `zip`, `mbstring`, `session`, `tokenizer` and `sodium`. PDO SQLite, DOM and cURL were loaded too. `proc_open` was available. The private directory was writable and outside the document root. GitHub, BlackRock, the ASX announcement host, BlueScope and Computershare answered over HTTPS.

Do not change the PHP Selector for this. Do not ask the hoster to turn `exec`, `shell_exec`, `system` or `passthru` back on. The app starts Poppler with `proc_open` and an argument list, not a shell.

The repository is public, so a GitHub token is not required. A push to GitHub does not change the live site. The installed copy changes only when **Updates** installs a checked commit. The installer verifies the release checksums.

## A missing `pdftotext` is not a reason to move

The only warning was that `/usr/bin/pdftotext` and `/usr/local/bin/pdftotext` were absent. That stops one step: reading words out of a PDF. It does not stop the snapshot, the board cards, the network, the archive, updates, the lock, or a refresh of the live company pages.

On this cPanel account a visitor cannot install `poppler-utils`. Putting a copy of the program in the home directory is not a reliable fix, because `/home` is often mounted so programs there cannot run. `/usr/bin/pdftotext` is the path that works, and only the hoster can place it there.

A VPS is not required. Ask the hoster to install `poppler-utils` only if new annual reports must be read. Leave the disabled shell functions disabled.

## A PHP PDF reader was not good enough to name directors

Poppler’s `pdftotext -raw` is what the name rules were written for. A pure-PHP reader (`prinsfrank/pdfparser` 4.10.0) was tried on the pinned BHP, Commonwealth Bank and Woolworths 2024 files. The downloaded files matched the pinned SHA-256 values.

On the Woolworths board pages the reader put two columns on the same line, so a role and a date attached to the wrong person until the columns were split by hand. On the BHP file, a later page failed while inflating a compressed stream. Rebuilding lines still did not satisfy the BHP or Commonwealth Bank rules, and the attendance-table finder returned no reliable names.

That result was refused. A different reading order would have saved directors the review did not check. A gap is not a list of names.

## What the site does instead

From commit `5af1dfe`, a host without Poppler can still check the three reviewed 2024 reports:

1. Download the pinned PDF.
2. Compare its SHA-256 with the reviewed file.
3. If it matches, keep the names, roles, dates and pages already checked.
4. If it differs, refuse the file.

Experience excerpts are not re-read, and a newly collected annual report is not turned into names. The crawler may keep the PDF link and record the missing attendance table as a gap.

The cron line in the host report is optional. Add it only when a collection run should take one step a minute.

## What not to treat as a failure

A probe of `https://asx.api.markitdigital.com/` returned HTTP 404. That request was the bare host, not the announcement path the board refresh uses. The host’s OpenSSL is 1.1.1w. The HTTPS checks still succeeded, so that version was not a change to make in the PHP Selector.
