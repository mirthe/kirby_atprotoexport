<?php

$repo = option('mirthe.atprotoexport.repo');
$publicationId = option('mirthe.atprotoexport.publication');
$publication = "at://{$repo}/site.standard.publication/{$publicationId}";
$collection = 'site.standard.document';
$pds = option('mirthe.atprotoexport.pds');
$identifier = option('mirthe.atprotoexport.identifier');
$password = option('mirthe.atprotoexport.password');
$exportFile = __DIR__ . '/atprotoexport-export.json';

function mirtheAtprotoDedupeResult(string $title, string $message): void
{
    header('Content-Type: text/html; charset=utf-8');

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">';
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
    echo '</head><body>';
    echo '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<p>' . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')) . '</p>';
    echo '<p><a href="/atprotoexport/dedupe">Back to duplicate review</a></p>';
    echo '</body></html>';

    exit;
}

function mirtheAtprotoDedupeKey(array $record): ?string
{
    $title = $record['title'] ?? null;
    $publishedAt = $record['publishedAt'] ?? null;

    if (!is_string($title) || !is_string($publishedAt)) {
        return null;
    }

    $normalizedTitle = preg_replace('/\s+/u', ' ', $title);

    if (!is_string($normalizedTitle) || trim($normalizedTitle) === '') {
        return null;
    }

    $normalizedTitle = mb_strtolower(trim($normalizedTitle), 'UTF-8');

    if (
        preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $publishedAt, $date) !== 1 ||
        !checkdate((int)$date[2], (int)$date[3], (int)$date[1])
    ) {
        return null;
    }

    return hash('sha256', $normalizedTitle . "\0" . $date[0]);
}

function mirtheAtprotoDedupePlan(
    array $pdsRecords,
    array $exportKeys,
    string $publication
): array {
    $groups = [];

    foreach ($pdsRecords as $pdsRecord) {
        $value = $pdsRecord['value'];

        if (($value['site'] ?? null) !== $publication) {
            continue;
        }

        $groupKey = mirtheAtprotoDedupeKey($value);

        if ($groupKey === null) {
            continue;
        }

        $groups[$groupKey]['title'] = $value['title'];
        $groups[$groupKey]['date'] = substr($value['publishedAt'], 0, 10);
        $groups[$groupKey]['records'][$pdsRecord['rkey']] = $pdsRecord['rkey'];
    }

    $duplicates = [];
    $unresolved = [];

    foreach ($groups as $groupKey => $group) {
        $rkeys = array_values($group['records'] ?? []);

        if (count($rkeys) < 2) {
            continue;
        }

        $exportMatches = array_values(array_intersect(
            $rkeys,
            array_keys($exportKeys[$groupKey] ?? [])
        ));

        if (count($exportMatches) !== 1) {
            $unresolved[] = [
                'title' => $group['title'],
                'date' => $group['date'],
                'rkeys' => $rkeys,
            ];
            continue;
        }

        $keep = $exportMatches[0];
        $delete = array_values(array_diff($rkeys, [$keep]));

        if ($delete !== []) {
            $duplicates[] = [
                'title' => $group['title'],
                'date' => $group['date'],
                'keep' => $keep,
                'delete' => $delete,
            ];
        }
    }

    return [
        'duplicates' => $duplicates,
        'unresolved' => $unresolved,
    ];
}

if (
    !$repo ||
    $repo === 'did:plc:' ||
    !$publicationId ||
    !$pds ||
    !$identifier ||
    !$password
) {
    mirtheAtprotoDedupeResult(
        'Configuration missing',
        'Check the AT Protocol settings in config.php.'
    );
}

if (!is_file($exportFile) || !is_readable($exportFile)) {
    mirtheAtprotoDedupeResult(
        'Export file not found',
        'Generate an export first at atprotoexport/export.'
    );
}

$exportJson = file_get_contents($exportFile);

if ($exportJson === false) {
    mirtheAtprotoDedupeResult('Export read failed', 'Could not read the export file.');
}

$export = json_decode($exportJson, true);

if (
    !is_array($export) ||
    ($export['repo'] ?? null) !== $repo ||
    ($export['collection'] ?? null) !== $collection ||
    !isset($export['records']) ||
    !is_array($export['records'])
) {
    mirtheAtprotoDedupeResult(
        'Invalid export',
        'The export file does not have the expected structure. Generate a new export.'
    );
}

$exportKeys = [];

foreach ($export['records'] as $item) {
    $rkey = $item['rkey'] ?? null;
    $record = $item['record'] ?? null;

    if (
        is_string($rkey) &&
        is_array($record) &&
        ($record['site'] ?? null) === $publication &&
        ($groupKey = mirtheAtprotoDedupeKey($record)) !== null
    ) {
        $exportKeys[$groupKey][$rkey] = true;
    }
}

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

if (
    $isPost &&
    (
        !is_string($_POST['csrf'] ?? null) ||
        csrf($_POST['csrf']) !== true ||
        ($_POST['confirm'] ?? null) !== 'delete'
    )
) {
    mirtheAtprotoDedupeResult(
        'Confirmation failed',
        'The confirmation or security token was invalid. Review the duplicates again.'
    );
}

try {
    $login = mirtheAtprotoRequest(
        $pds,
        'com.atproto.server.createSession',
        'POST',
        [
            'identifier' => $identifier,
            'password' => $password,
        ]
    );

    if (
        $login['status'] !== 200 ||
        empty($login['data']['accessJwt'])
    ) {
        mirtheAtprotoDedupeResult(
            'Login failed',
            'The PDS rejected the login credentials. Check the configured app password.'
        );
    }

    if (($login['data']['did'] ?? null) !== $repo) {
        mirtheAtprotoDedupeResult(
            'Incorrect account',
            'The signed-in account does not have the expected DID.'
        );
    }

    $token = $login['data']['accessJwt'];
    $listedRecords = mirtheAtprotoListRecords($pds, $repo, $collection, $token);
    $pdsRecords = [];

    foreach ($listedRecords as $record) {
        $uri = $record['uri'] ?? null;
        $value = $record['value'] ?? null;
        $prefix = "at://{$repo}/{$collection}/";

        if (
            !is_string($uri) ||
            !str_starts_with($uri, $prefix) ||
            !is_array($value)
        ) {
            continue;
        }

        $rkey = substr($uri, strlen($prefix));

        if ($rkey !== '') {
            $pdsRecords[$rkey] = [
                'rkey' => $rkey,
                'value' => $value,
            ];
        }
    }

    $plan = mirtheAtprotoDedupePlan(array_values($pdsRecords), $exportKeys, $publication);
    $duplicates = $plan['duplicates'];

    $planTargets = [];

    foreach ($duplicates as $group) {
        foreach ($group['delete'] as $rkey) {
            $planTargets[$rkey] = $group['keep'];
        }
    }

    ksort($planTargets);
    $planSignature = hash('sha256', json_encode($planTargets));

    if ($isPost) {
        if (
            !is_string($_POST['plan'] ?? null) ||
            !hash_equals($planSignature, $_POST['plan'])
        ) {
            mirtheAtprotoDedupeResult(
                'PDS changed',
                'The duplicate list changed after preview. Review the current list before deleting.'
            );
        }

        $deleteRkeys = array_keys($planTargets);

        if ($deleteRkeys === []) {
            mirtheAtprotoDedupeResult(
                'No duplicates removed',
                'No safely identifiable duplicate records were found.'
            );
        }

        $deleted = 0;

        foreach (array_chunk($deleteRkeys, 100) as $batch) {
            $writes = [];

            foreach ($batch as $rkey) {
                $writes[] = [
                    '$type' => 'com.atproto.repo.applyWrites#delete',
                    'collection' => $collection,
                    'rkey' => $rkey,
                ];
            }

            $result = mirtheAtprotoRequest(
                $pds,
                'com.atproto.repo.applyWrites',
                'POST',
                [
                    'repo' => $repo,
                    'writes' => $writes,
                ],
                $token
            );

            if ($result['status'] !== 200) {
                mirtheAtprotoDedupeResult(
                    'Deduplication failed',
                    $deleted . ' records were removed before the PDS returned an error: ' .
                    json_encode($result['data'])
                );
            }

            $deleted += count($batch);
        }

        mirtheAtprotoDedupeResult(
            'Deduplication complete',
            $deleted . ' duplicate records removed. Records matching the current export keys were kept.'
        );
    }
} catch (Throwable $e) {
    mirtheAtprotoDedupeResult('Deduplication failed', $e->getMessage());
}

header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">';
echo '<title>Review AT Protocol duplicates</title></head><body>';
echo '<h1>Review AT Protocol duplicates</h1>';
echo '<p>Duplicates are records with a case-insensitive, whitespace-normalized title and the same publication date. Only groups with exactly one record matching the current export key can be cleaned automatically.</p>';

if ($duplicates === []) {
    echo '<p>No safely identifiable duplicate records found.</p>';
} else {
    $deleteCount = array_sum(array_map(
        static fn(array $group): int => count($group['delete']),
        $duplicates
    ));

    echo '<p>Duplicate groups: <strong>' . count($duplicates) . '</strong>; records to remove: <strong>' .
        $deleteCount . '</strong>.</p><ul>';

    foreach ($duplicates as $group) {
        echo '<li><strong>' . htmlspecialchars($group['title'], ENT_QUOTES, 'UTF-8') .
            '</strong> (' . htmlspecialchars($group['date'], ENT_QUOTES, 'UTF-8') . '): keep <code>' .
            htmlspecialchars($group['keep'], ENT_QUOTES, 'UTF-8') . '</code>; remove <code>' .
            htmlspecialchars(implode(', ', $group['delete']), ENT_QUOTES, 'UTF-8') . '</code></li>';
    }

    echo '</ul>';
}

if ($plan['unresolved'] !== []) {
    echo '<h2>Needs manual review</h2><ul>';

    foreach ($plan['unresolved'] as $group) {
        echo '<li><strong>' . htmlspecialchars($group['title'], ENT_QUOTES, 'UTF-8') .
            '</strong> (' . htmlspecialchars($group['date'], ENT_QUOTES, 'UTF-8') . '): <code>' .
            htmlspecialchars(implode(', ', $group['rkeys']), ENT_QUOTES, 'UTF-8') . '</code></li>';
    }

    echo '</ul><p>No records in these groups will be removed.</p>';
}

if ($duplicates !== []) {
    echo '<form method="post">';
    echo '<input type="hidden" name="csrf" value="' . htmlspecialchars((string)csrf(), ENT_QUOTES, 'UTF-8') . '">';
    echo '<input type="hidden" name="plan" value="' . htmlspecialchars($planSignature, ENT_QUOTES, 'UTF-8') . '">';
    echo '<label><input type="checkbox" name="confirm" value="delete" required> I reviewed the list and want to remove the listed duplicates.</label>';
    echo '<p><button type="submit">Remove duplicates from PDS</button></p>';
    echo '</form>';
}

echo '<p><a href="/atprotoexport/publish">Back to publishing</a></p>';
echo '</body></html>';

exit;
