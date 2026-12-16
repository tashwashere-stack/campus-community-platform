<?php
/**
 * db/seed_civicfix_demo.php — add 5 demo CivicFix issues (with photos).
 *
 *     php db/seed_civicfix_demo.php
 *
 * Safe to run on the live database:
 *   * it only INSERTs into issue_report and issue_image (nothing is dropped,
 *     updated or deleted),
 *   * it is idempotent: an issue whose title already exists is skipped,
 *   * every id is looked up by email or name; a missing one aborts the run
 *     before anything is written.
 * Photos are small PNGs drawn in code (no GD needed) and stored like real
 * uploads in var/uploads/civicfix/ (or CAMPUS_UPLOAD_DIR).
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit("Run this from the command line: php db/seed_civicfix_demo.php\n");
}

require dirname(__DIR__) . '/shared/bootstrap.php';
require BASE_DIR . '/features/civicfix/queries.php';
require BASE_DIR . '/features/civicfix/uploads.php';

/**
 * A valid PNG of $width x $height pixels: a diagonal blend from colour $a
 * to colour $b. Built by hand: signature, IHDR, IDAT (zlib-compressed
 * scanlines, each starting with filter byte 0), IEND; each chunk ends with
 * the CRC-32 of its type + data.
 */
function demo_png(int $width, int $height, array $a, array $b): string
{
    $chunk = fn (string $type, string $data): string
        => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));

    $raw = '';
    for ($y = 0; $y < $height; $y++) {
        $raw .= "\x00";  // filter type 0 (none) for this row
        for ($x = 0; $x < $width; $x++) {
            $t = ($x / max(1, $width - 1) + $y / max(1, $height - 1)) / 2;
            // A few soft stripes so the photo is not one flat colour.
            $shade = (($x + $y) % 24) < 12 ? 1.0 : 0.92;
            $raw .= chr((int) (($a[0] + ($b[0] - $a[0]) * $t) * $shade))
                  . chr((int) (($a[1] + ($b[1] - $a[1]) * $t) * $shade))
                  . chr((int) (($a[2] + ($b[2] - $a[2]) * $t) * $shade));
        }
    }
    return "\x89PNG\r\n\x1a\n"
        . $chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))  // 8-bit RGB
        . $chunk('IDAT', gzcompress($raw, 9))
        . $chunk('IEND', '');
}

// The five demo issues. Photos: colour pairs for demo_png().
$issues = [
    [
        'title' => 'Cafeteria hand-wash sink leaking under the counter',
        'description' => "Water is pooling under the second sink near the cafeteria counter. The floor is slippery during lunch rush.",
        'category' => 'Plumbing', 'area' => 'Main Building / Floor 6 / Cafeteria',
        'reporter' => 'student@campus.edu', 'status' => 'Open', 'days_ago' => 0.2,
        'photos' => [[[40, 90, 160], [150, 200, 230]], [[70, 110, 150], [200, 210, 220]]],
    ],
    [
        'title' => 'Flickering ceiling lights in the library reading room',
        'description' => "Three tube lights above the long reading tables flicker constantly. It is hard to read for more than a few minutes.",
        'category' => 'Electrical', 'area' => 'Main Building / Floor 8 / Library',
        'reporter' => 'rahim@campus.edu', 'status' => 'In Progress', 'days_ago' => 2,
        'photos' => [[[230, 200, 90], [120, 100, 60]]],
    ],
    [
        'title' => 'Wi-Fi keeps dropping on the 9th-floor library',
        'description' => "CampusNet disconnects every few minutes near the window desks. Reconnecting works briefly, then drops again.",
        'category' => 'Internet', 'area' => 'Main Building / Floor 9 / Library',
        'reporter' => 'student@campus.edu', 'status' => 'Open', 'days_ago' => 1,
        'photos' => [],
    ],
    [
        'title' => 'Broken seats in the back rows of the auditorium',
        'description' => "Two seats in row R have snapped hinges and sharp metal edges. Someone could get hurt during the next event.",
        'category' => 'Safety', 'area' => 'Main Building / Auditorium',
        'reporter' => 'rahim@campus.edu', 'status' => 'Resolved', 'days_ago' => 6,
        'photos' => [[[150, 40, 40], [60, 30, 30]], [[120, 60, 50], [210, 170, 150]]],
    ],
    [
        'title' => 'Overflowing bins at the Annex north entrance',
        'description' => "Both bins beside the Annex north door have been overflowing since the morning, and rubbish is blowing into the corridor.",
        'category' => 'Cleanliness', 'area' => 'Annex Building / Ground Floor / North Side',
        'reporter' => 'student@campus.edu', 'status' => 'In Progress', 'days_ago' => 3,
        'photos' => [[[60, 140, 80], [170, 210, 160]]],
    ],
];

// --- 1. Look up every id first; abort before writing if any is missing ------
$lookup = transaction(function (PDO $db) use ($issues): array {
    $ids = [];
    $missing = [];
    foreach ($issues as $i => $issue) {
        $ids[$i] = [
            'user_id'     => CivicFixQueries::findUserIdByEmail($db, $issue['reporter']),
            'category_id' => CivicFixQueries::findCategoryIdByName($db, $issue['category']),
            'area_id'     => CivicFixQueries::findAreaIdByName($db, $issue['area']),
            'exists'      => CivicFixQueries::issueTitleExists($db, $issue['title']),
        ];
        if ($ids[$i]['user_id'] === null)     { $missing[] = "user {$issue['reporter']}"; }
        if ($ids[$i]['category_id'] === null) { $missing[] = "issue category {$issue['category']}"; }
        if ($ids[$i]['area_id'] === null)     { $missing[] = "campus area {$issue['area']}"; }
    }
    return ['ids' => $ids, 'missing' => array_unique($missing)];
});

if ($lookup['missing']) {
    fwrite(STDERR, "Aborted, nothing was written. Not found in database " . config('db_name') . ":\n  - "
        . implode("\n  - ", $lookup['missing']) . "\n");
    exit(1);
}

// --- 2. Insert each new issue with its photos ------------------------------
$dir = CivicFixUploads::dir();
$inserted = 0;
foreach ($issues as $i => $issue) {
    $ids = $lookup['ids'][$i];
    if ($ids['exists']) {
        echo "skipped   \"{$issue['title']}\" (already exists)\n";
        continue;
    }

    // Write the photo files first; undo them if the database insert fails.
    $stored = [];
    try {
        foreach ($issue['photos'] as [$from, $to]) {
            $name = CivicFixUploads::newName('png');
            if (file_put_contents("{$dir}/{$name}", demo_png(320, 240, $from, $to)) === false) {
                throw new RuntimeException("Could not write {$dir}/{$name}");
            }
            chmod("{$dir}/{$name}", 0600);
            $stored[] = $name;
        }
        $createdAt = (new DateTimeImmutable())->modify('-' . (int) round($issue['days_ago'] * 24 * 60) . ' minutes')
                                              ->format('Y-m-d H:i:s');
        $issueId = transaction(function (PDO $db) use ($issue, $ids, $stored, $createdAt): int {
            $issueId = CivicFixQueries::createIssueWithStatus($db, $ids['user_id'], $ids['area_id'], $ids['category_id'],
                                                              $issue['title'], $issue['description'],
                                                              $issue['status'], $createdAt);
            foreach ($stored as $name) {
                CivicFixQueries::addImage($db, $issueId, $name);
            }
            return $issueId;
        });
    } catch (Throwable $error) {
        CivicFixUploads::remove($stored);
        fwrite(STDERR, "FAILED    \"{$issue['title']}\": {$error->getMessage()}\n");
        exit(1);
    }

    $inserted++;
    printf("inserted  #%d \"%s\" (%s, %s, %s, %d photo%s)\n", $issueId, $issue['title'], $issue['status'],
           $issue['category'], $issue['area'], count($stored), count($stored) === 1 ? '' : 's');
}

printf("Done: %d inserted, %d skipped, database %s.\n", $inserted, count($issues) - $inserted, config('db_name'));
