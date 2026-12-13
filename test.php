<?php
declare(strict_types=1);
require __DIR__.'/loader.php';
chdir(__DIR__);
function check(bool $ok, string $label): void {
    if (!$ok) throw new RuntimeException($label);
    echo "PASS $label\n";
}
$recent = [
    'form' => ['6-K', '8-K', '20-F', '6-K', '6-K', '6-K'],
    'primaryDocument' => ['report.htm', 'ignore.htm', '../bad.htm', 'a.html', 'b.htm', 'c.htm'],
    'accessionNumber' => array_fill(0, 6, '0000811809-24-000001'),
    'filingDate' => array_fill(0, 6, '2024-09-01'),
];
$docs = filings($recent);
check(count($docs) === 3 && str_ends_with($docs[2]['url'], '/b.htm'), 'SEC filtering and request cap');
check($docs[0]['url'] === 'https://www.sec.gov/Archives/edgar/data/811809/000081180924000001/report.htm', 'SEC archive URL');
check(filingText('<script>x</script><ix:header>hidden</ix:header><p>Mike</p><b>Henry &amp; Co</b>') === 'Mike Henry & Co', 'filing text');
$expected = json_decode(file_get_contents('snapshot.json'), true, 512, JSON_THROW_ON_ERROR);
$expected = array_values(array_filter($expected, fn($p) => !isset($p["ticker"]) && empty($p["network_only"])));
$expected = array_map(static fn($p) => array_diff_key($p, ['company_id'=>1,'person_id'=>1]), $expected);
$actual = json_decode(file_get_contents('public/profiles.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($actual as &$person) {
    check(strlen($person['snippet']) > 60 && str_contains($person['snippet'], explode(' ', $person['name'])[0]) ||
        ($person['name'] === 'Kathryn (Kathee) Tesija' && str_starts_with($person['snippet'], 'Kathee ')), $person['name']);
    unset($person['snippet'], $person['mentions']);
}
check(count($actual) === 29 && $actual === $expected, 'all extracted appointments and source pages match snapshot');
