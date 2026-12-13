<?php
declare(strict_types=1);

const MIRROR = 'https://raw.githubusercontent.com/NatDy96/RAG/86da1772dc0a01ebc092b4e70a29f2dc541f85ca/data/reports/';
const REPORTS = [
    'bhp' => ['BHP Group', 102, 104, 11, '43507c2870ef1ffdbcd20f24bdcfa21022732b89a235a4e283d225012b32f3c9'],
    'cba' => ['Commonwealth Bank of Australia', 47, 48, 9, '395cf8d9a6332ce78a463353ed59987b9545faa58dc3f2aa23ba61a777da1d60'],
    'wow' => ['Woolworths Group', 38, 39, 9, 'ddb87d10253c39e151e66e8db74b95623eeb1dc537aec6a96ea4f786533bb73f'],
];

function clean(string $s): string {
    return trim(preg_replace('/\s+/u', ' ', str_replace('‑', '-', $s)));
}

function extractBoard(string $code, string $text): array {
    $people = [];
    // These rules apply only to the pinned PDFs and Poppler's raw reading order.
    if ($code === 'bhp') {
        preg_match_all('/^([\p{Lu}][\p{L}’‑-]+ [\p{Lu}][\p{L}’‑-]+)\n(?:[^\n]+\n){1,3}Appointment\n(.+?)\nSkills and experience\n(.{1,300})/msu', $text, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $name, $appointment, $bio]) {
            if (preg_match('/^(.+?) since ([A-Z][a-z]+ \d{4})(.*)$/', clean($appointment), $m)) {
                $people[] = [clean($name), $m[1], $m[2], trim($m[3]), $bio];
            }
        }
    } elseif ($code === 'cba') {
        // Column order separates headings from bios. Join only unique first names on this page.
        preg_match_all('/^(\p{Lu}\p{L}+ [\p{L}’\-]+(?: AM)?)\n(?:[^\n]+\n){1,2}((?:Chair and )?Independent Non-Executive Director|Managing Director and Chief Executive Officer)$/mu', $text, $headings, PREG_SET_ORDER);
        preg_match_all('/^Contribution to the Board\n((\w+) .{1,300})/ms', $text, $bios, PREG_SET_ORDER);
        preg_match_all('/^Appointed: ([^\n,]+)(?:, Chair from\n([^\n]+))?/m', $text, $dates, PREG_SET_ORDER);
        preg_match_all('/^Age: (\d{1,3}) years\b/m', $text, $ages, PREG_SET_ORDER);
        if (count($ages) !== count($dates)) throw new RuntimeException('Unmatched CBA ages');
        if (count($dates) !== count($bios)) throw new RuntimeException('Unmatched CBA dates');
        foreach ($bios as $i => $bio) {
            $date = $dates[$i];
            $matches = array_values(array_filter($headings, fn($h) => str_starts_with($h[1], $bio[2].' ')));
            if (count($matches) !== 1) throw new RuntimeException('Ambiguous CBA heading for '.$bio[2]);
            $people[] = [$matches[0][1], $matches[0][2], $date[1], isset($date[2]) ? 'Chair from '.$date[2] : '', $bio[1], [
                'event'=>'report', 'year'=>2024, 'age'=>(int)$ages[$i][1], 'quote'=>$ages[$i][0],
            ]];
        }
    } elseif ($code === 'wow') {
        preg_match_all('/^([A-Z][a-z]+ (?:\(Kathee\) )?[\w-]+) [^\n]+? (INDEPENDENT CHAIR|INDEPENDENT NON-EXECUTIVE DIRECTOR|MANAGING DIRECTOR AND CHIEF EXECUTIVE OFFICER)\nBackground and experience: (.*?)\nAppointed(?: Chair: (.*?) Appointed Director)?: ([^\n]+)/ms', $text, $rows, PREG_SET_ORDER);
        foreach ($rows as [, $name, $role, $bio, $chair, $date]) {
            $people[] = [$name, ucwords(strtolower($role)), $date, $chair ? 'Chair from '.$chair : '', $bio];
        }
    }
    return $people;
}

function profiles(string $code, string $pdf, string $textFile, string $binary = 'pdftotext'): array {
    [$company, $first, $last, $expected, $hash] = REPORTS[$code];
    if (hash_file('sha256', $pdf) !== $hash) throw new RuntimeException("Unexpected PDF for $code");
    $proc = proc_open([$binary, '-raw', '-f', (string)$first, '-l', (string)$last, $pdf, $textFile], [], $pipes);
    if (proc_close($proc) !== 0) throw new RuntimeException("Cannot extract $code");
    $result = [];
    foreach (explode("\f", file_get_contents($textFile)) as $offset => $text) {
        $page = $first + $offset;
        foreach (extractBoard($code, $text) as $record) {
            [$name, $role, $appointed, $detail, $bio] = $record;
            $snippet = preg_replace('/^(.{1,200})\s.*$/u', '$1…', clean($bio));
            $result[$name] = compact('company', 'name', 'role', 'appointed', 'detail', 'snippet', 'page') + [
                'year' => 2024, 'source' => MIRROR.$code.'_2024.pdf#page='.$page,
            ];
            if (isset($record[5])) $result[$name]['age_observations'] = [$record[5]];
        }
    }
    if (count($result) !== $expected) throw new RuntimeException("Check $code extraction, found ".count($result)." of $expected");
    return array_values($result);
}
