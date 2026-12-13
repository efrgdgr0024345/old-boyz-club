#!/bin/sh
# Run after php loader.php. Use a temporary copy so no real SEC data is changed.
set -eu
cd "$(dirname "$0")"
tmp=$(mktemp -d)
trap 'rm -rf "$tmp"' EXIT
mkdir "$tmp/data" "$tmp/public"
cp loader.php import.php reports.php "$tmp/"
for code in bhp cba wow; do ln -s "$PWD/data/$code.pdf" "$tmp/data/$code.pdf"; done
cd "$tmp"
cat >curl <<'MOCK'
#!/bin/sh
set -eu
while [ "$1" != "--output" ]; do shift; done
echo "$5" >> calls
if [ -f limited ]; then printf 429; exit 22; fi
case "$5" in
https://data.sec.gov/submissions/CIK0000811809.json)
echo '{"cik":"811809","filings":{"recent":{"form":["6-K"],"primaryDocument":["test.htm"],"accessionNumber":["0000811809-24-000001"],"filingDate":["2024-10-01"]}}}' > "$2";;
https://www.sec.gov/Archives/edgar/data/811809/000081180924000001/test.htm)
echo '<p>Test excerpt with Mike Henry.</p>' > "$2";;
*) exit 1;;
esac
printf 200
MOCK
chmod +x curl
export PATH="$tmp:$PATH" SEC_USER_AGENT="Test test@example.invalid"
php loader.php --sec
grep -q 'Test excerpt with Mike Henry' public/profiles.json
cp public/profiles.json before
php loader.php --sec > repeat
test "$(grep -c "Reusing extraction" repeat)" -eq 4
cmp before public/profiles.json
touch limited
if php loader.php --sec 2>err; then exit 1; fi
grep -q 429 err
test "$(wc -l < calls)" -eq 4
cmp before public/profiles.json
echo 'PASS simulated SEC download, mention and stop on HTTP 429'
