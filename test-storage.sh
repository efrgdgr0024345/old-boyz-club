#!/bin/sh
# Run against the three verified fixtures in data/ without requesting any URLs.
set -eu
cd "$(dirname "$0")"
export FIXTURES="$PWD/data"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/data" "$tmp/public"
cp loader.php reports.php import.php "$tmp/"
cd "$tmp"
cat >curl <<'MOCK'
#!/bin/sh
set -eu
while [ "$1" != "--output" ]; do shift; done
code=$(basename "$5" _2024.pdf)
cp "$FIXTURES/$code.pdf" "$2"
echo "$code" >> transfers
printf 200
MOCK
chmod +x curl
export PATH="$tmp:$PATH"
php loader.php
test -z "$(find data -name '*.pdf' -o -name 'report-*')"
cp public/profiles.json expected
php loader.php
cmp expected public/profiles.json
test "$(wc -l < transfers)" -eq 3
php loader.php --keep-pdfs
test "$(find data -name '*.pdf' | wc -l)" -eq 3
php loader.php
test "$(wc -l < transfers)" -eq 6
for code in bhp cba wow; do cmp "$FIXTURES/$code.pdf" "data/$code.pdf"; done
echo "PASS temporary reports, repeat extraction cache, optional retention and preservation"
