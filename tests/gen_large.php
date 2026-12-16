<?php
// Usage: php tests/gen_large.php <rows> <outfile> [seed-offset]
// Generates a messy but mostly valid export: mixed-case emails, padded names, a few bad rows, duplicates.
declare(strict_types=1);
$rows = (int) ($argv[1] ?? 200000);
$out = $argv[2] ?? 'php://stdout';
$off = (int) ($argv[3] ?? 0);
$h = fopen($out, 'wb');
fputcsv($h, ['email','first_name','last_name','course_code','role','starts_at','ends_at','status','source_updated_at'], ',', '"', '');
$roles = ['student','teacher','assistant'];
for ($i = 1; $i <= $rows; $i++) {
    $n = $i + $off;
    $email = ($i % 7 === 0 ? 'USER' : 'user') . $n . '@Example.com';
    $row = [$email, ' alice ', 'SMITH', 'C' . ($n % 500), $roles[$n % 3], '2026-03-11T09:00:00', '2026-11-11T17:00:00', $n % 5 ? 'active' : 'suspended', '2026-02-11T08:00:00'];
    if ($i % 997 === 0) { $row[0] = 'not-an-email'; }
    if ($i % 1999 === 0) { $row[6] = '2026-01-01T00:00:00'; }
    fputcsv($h, $row, ',', '"', '');
    if ($i % 5003 === 0) { fputcsv($h, $row, ',', '"', ''); } // exact duplicate
}
fclose($h);