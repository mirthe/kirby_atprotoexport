<?php

$kirby = kirby();
$repo = option('mirthe.atprotoexport.repo');
$publicationId = option('mirthe.atprotoexport.publication');
$publication = "at://{$repo}/site.standard.publication/{$publicationId}";
$collection = 'site.standard.document';
$pds = option('mirthe.atprotoexport.pds');
$identifier = option('mirthe.atprotoexport.identifier');
$password = option('mirthe.atprotoexport.password');
$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';

function mirtheAtprotoMigrationResult(string $title, string $message): void
{
    header('Content-Type: text/html; charset=utf-8');

    echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">';
    echo '<title>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</title>';
    echo '</head><body>';
    echo '<h1>' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</h1>';
    echo '<p>' . nl2br(htmlspecialchars($message, ENT_QUOTES, 'UTF-8')) . '</p>';
    echo '<p><a href="/atprotoexport/migrate">Review migration</a></p>';
    echo '</body></html>';

    exit;
}

function mirtheAtprotoMigrationCanonicalize(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }

    if (array_is_list($value)) {
        return array_map('mirtheAtprotoMigrationCanonicalize', $value);
    }

    ksort($value);

    foreach ($value as $key => $item) {
        $value[$key] = mirtheAtprotoMigrationCanonicalize($item);
    }

    return $value;
}

function mirtheAtprotoMigrationRecordHash(array $record): string
{
    $canonical = mirtheAtprotoMigrationCanonicalize($record);
    $json = json_encode($canonical, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($json === false) {
        throw new RuntimeException('Could not compare PDS records.');
    }

    return hash('sha256', $json);
}

function mirtheAtprotoMigrationPlan(
    array $pdsRecords,
    array $localPages,
    string $publication
): array {
    $candidates = [];
    $unresolved = [];

    foreach ($pdsRecords as $rkey => $pdsRecord) {
        if (preg_match('/^[a-z0-9]{16}$/', $rkey) !== 1) {
            continue;
        }

        $record = $pdsRecord['value'] ?? null;

        if (
            !is_array($record) ||
            ($record['site'] ?? null) !== $publication
        ) {
            continue;
        }

        $pages = $localPages[$rkey] ?? [];

        if (count($pages) !== 1) {
            $unresolved[] = [
                'rkey' => $rkey,
                'path' => $record['path'] ?? '',
                'reason' => count($pages) === 0
                    ? 'No local page has this UUID key.'
                    : 'More than one local page has this UUID key.',
            ];
            continue;
        }

        $page = $pages[0];

        if (
            ($record['$type'] ?? null) !== 'site.standard.document' ||
            !is_string($record['path'] ?? null) ||
            $record['path'] !== $page['path']
        ) {
            $unresolved[] = [
                'rkey' => $rkey,
                'path' => $record['path'] ?? '',
                'reason' => 'The PDS record does not match the local page path or document type.',
            ];
            continue;
        }

        $newRkey = $page['newRkey'];

        if (
            preg_match(
                '/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/',
                $newRkey
            ) !== 1
        ) {
            $unresolved[] = [
                'rkey' => $rkey,
                'path' => $record['path'],
                'reason' => 'The current key helper returned an invalid TID.',
            ];
            continue;
        }

        $candidates[] = [
            'oldRkey' => $rkey,
            'newRkey' => $newRkey,
            'record' => $record,
            'sourceCid' => $pdsRecord['cid'] ?? null,
        ];
    }

    $targetCounts = [];

    foreach ($candidates as $candidate) {
        $targetCounts[$candidate['newRkey']] = ($targetCounts[$candidate['newRkey']] ?? 0) + 1;
    }

    $migrations = [];

    foreach ($candidates as $candidate) {
        $oldRkey = $candidate['oldRkey'];
        $newRkey = $candidate['newRkey'];
        $target = $pdsRecords[$newRkey]['value'] ?? null;
        $targetCid = $pdsRecords[$newRkey]['cid'] ?? null;

        if (!is_string($candidate['sourceCid']) || $candidate['sourceCid'] === '') {
            $unresolved[] = [
                'rkey' => $oldRkey,
                'path' => $candidate['record']['path'],
                'reason' => 'The PDS did not provide a record CID for a safe migration.',
            ];
            continue;
        }

        if (($targetCounts[$newRkey] ?? 0) !== 1) {
            $unresolved[] = [
                'rkey' => $oldRkey,
                'path' => $candidate['record']['path'],
                'reason' => 'Multiple legacy records map to the same new key.',
            ];
            continue;
        }

        if ($target !== null) {
            if (
                !is_array($target) ||
                !is_string($targetCid) ||
                mirtheAtprotoMigrationRecordHash($target) !==
                    mirtheAtprotoMigrationRecordHash($candidate['record'])
            ) {
                $unresolved[] = [
                    'rkey' => $oldRkey,
                    'path' => $candidate['record']['path'],
                    'reason' => 'The target key already contains different data.',
                ];
                continue;
            }

            $mode = 'remove-legacy-copy';
        } else {
            $mode = 'copy-then-remove';
        }

        $migrations[] = [
            'oldRkey' => $oldRkey,
            'newRkey' => $newRkey,
            'record' => $candidate['record'],
            'sourceCid' => $candidate['sourceCid'],
            'mode' => $mode,
            'targetCid' => $targetCid,
        ];
    }

    usort(
        $migrations,
        static fn(array $a, array $b): int => strcmp($a['oldRkey'], $b['oldRkey'])
    );
    usort(
        $unresolved,
        static fn(array $a, array $b): int => strcmp($a['rkey'], $b['rkey'])
    );

    return [
        'migrations' => $migrations,
        'unresolved' => $unresolved,
    ];
}

function mirtheAtprotoMigrationSignature(array $migrations): string
{
    $snapshot = [];

    foreach ($migrations as $migration) {
        $snapshot[] = [
            'oldRkey' => $migration['oldRkey'],
            'newRkey' => $migration['newRkey'],
            'mode' => $migration['mode'],
            'sourceCid' => $migration['sourceCid'],
            'recordHash' => mirtheAtprotoMigrationRecordHash($migration['record']),
            'targetCid' => $migration['targetCid'],
        ];
    }

    $json = json_encode($snapshot, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    if ($json === false) {
        throw new RuntimeException('Could not create the migration confirmation token.');
    }

    return hash('sha256', $json);
}

if (
    !$repo ||
    $repo === 'did:plc:' ||
    !$publicationId ||
    !$pds ||
    !$identifier ||
    !$password
) {
    mirtheAtprotoMigrationResult(
        'Configuration missing',
        'Check the AT Protocol settings in config.php.'
    );
}

if (
    $isPost &&
    (
        !is_string($_POST['csrf'] ?? null) ||
        csrf($_POST['csrf']) !== true ||
        ($_POST['confirm'] ?? null) !== 'migrate'
    )
) {
    mirtheAtprotoMigrationResult(
        'Confirmation failed',
        'The confirmation or security token was invalid. Review the migration again.'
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
        mirtheAtprotoMigrationResult(
            'Login failed',
            'The PDS rejected the login credentials. Check the configured app password.'
        );
    }

    if (($login['data']['did'] ?? null) !== $repo) {
        mirtheAtprotoMigrationResult(
            'Incorrect account',
            'The signed-in account does not have the expected DID.'
        );
    }

    $token = $login['data']['accessJwt'];
    $listedRecords = mirtheAtprotoListRecords($pds, $repo, $collection, $token);
    $pdsRecords = [];
    $uriPrefix = "at://{$repo}/{$collection}/";

    foreach ($listedRecords as $listedRecord) {
        $uri = $listedRecord['uri'] ?? null;
        $value = $listedRecord['value'] ?? null;

        if (
            !is_string($uri) ||
            !str_starts_with($uri, $uriPrefix) ||
            !is_array($value)
        ) {
            continue;
        }

        $rkey = substr($uri, strlen($uriPrefix));

        if ($rkey !== '') {
            $pdsRecords[$rkey] = [
                'value' => $value,
                'cid' => $listedRecord['cid'] ?? null,
            ];
        }
    }

    $localPages = [];

    foreach (
        $kirby->site()->index()->filterBy('template', 'blogpost')
        as $page
    ) {
        $uuid = (string)$page->uuid();
        $separator = strpos($uuid, '://');

        if ($separator === false) {
            continue;
        }

        $legacyRkey = substr($uuid, $separator + 3);

        if (preg_match('/^[a-z0-9]{16}$/', $legacyRkey) !== 1) {
            continue;
        }

        $localPages[$legacyRkey][] = [
            'path' => '/' . $page->id(),
            'newRkey' => mirtheAtprotoDocumentRkey($uuid),
        ];
    }

    $plan = mirtheAtprotoMigrationPlan($pdsRecords, $localPages, $publication);
    $migrations = $plan['migrations'];
    $unresolved = $plan['unresolved'];
    $signature = mirtheAtprotoMigrationSignature($migrations);

    if ($isPost) {
        if (
            !is_string($_POST['plan'] ?? null) ||
            !hash_equals($signature, $_POST['plan'])
        ) {
            mirtheAtprotoMigrationResult(
                'PDS changed',
                'The PDS records changed after preview. Review the current migration plan before continuing.'
            );
        }

        if ($migrations === []) {
            mirtheAtprotoMigrationResult(
                'Nothing migrated',
                'No safely matched legacy records were available to migrate.'
            );
        }

        $completed = 0;

        foreach (array_chunk($migrations, 50) as $batch) {
            $writes = [];

            foreach ($batch as $migration) {
                if ($migration['mode'] === 'copy-then-remove') {
                    $writes[] = [
                        '$type' => 'com.atproto.repo.applyWrites#create',
                        'collection' => $collection,
                        'rkey' => $migration['newRkey'],
                        'value' => $migration['record'],
                    ];
                }

                $writes[] = [
                    '$type' => 'com.atproto.repo.applyWrites#delete',
                    'collection' => $collection,
                    'rkey' => $migration['oldRkey'],
                    'swapRecord' => $migration['sourceCid'],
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
                mirtheAtprotoMigrationResult(
                    'Migration failed',
                    $completed . ' records were migrated before the PDS returned an error: ' .
                    json_encode($result['data'], JSON_PRETTY_PRINT)
                );
            }

            $completed += count($batch);
        }

        mirtheAtprotoMigrationResult(
            'Migration complete',
            $completed . ' legacy record keys migrated. Existing target records were only kept when their contents matched exactly.'
        );
    }
} catch (Throwable $e) {
    mirtheAtprotoMigrationResult('Migration failed', $e->getMessage());
}

header('Content-Type: text/html; charset=utf-8');
echo '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8">';
echo '<title>Migrate AT Protocol record keys</title></head><body>';
echo '<h1>Migrate AT Protocol record keys</h1>';
echo '<p>This migration matches a 16-character key to the exact UUID key and path of a local blog post. It creates the 13-character key used by the current exporter, then removes the old record. Each batch is submitted with one applyWrites request.</p>';
echo '<p>No PDS changes happen until you confirm the preview below.</p>';
echo '<p><strong>Changing a record key changes its AT-URI. External references to the old URI will not be redirected.</strong></p>';

if ($migrations === []) {
    echo '<p>No safely matched legacy records found.</p>';
} else {
    echo '<p>Records to migrate: <strong>' . count($migrations) . '</strong></p><ul>';

    foreach ($migrations as $migration) {
        $path = $migration['record']['path'];
        $title = $migration['record']['title'] ?? $path;
        $action = $migration['mode'] === 'copy-then-remove'
            ? 'create target, then remove legacy record'
            : 'remove identical legacy copy';

        echo '<li><strong>' . htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8') .
            '</strong> (' . htmlspecialchars($path, ENT_QUOTES, 'UTF-8') . '): <code>' .
            htmlspecialchars($migration['oldRkey'], ENT_QUOTES, 'UTF-8') . '</code> &rarr; <code>' .
            htmlspecialchars($migration['newRkey'], ENT_QUOTES, 'UTF-8') . '</code>; ' .
            htmlspecialchars($action, ENT_QUOTES, 'UTF-8') . '</li>';
    }

    echo '</ul>';
}

if ($unresolved !== []) {
    echo '<h2>Needs manual review</h2><ul>';

    foreach ($unresolved as $item) {
        echo '<li><code>' . htmlspecialchars($item['rkey'], ENT_QUOTES, 'UTF-8') .
            '</code> ' . htmlspecialchars((string)$item['path'], ENT_QUOTES, 'UTF-8') .
            ': ' . htmlspecialchars($item['reason'], ENT_QUOTES, 'UTF-8') . '</li>';
    }

    echo '</ul><p>These records will not be changed.</p>';
}

if ($migrations !== []) {
    echo '<form method="post">';
    echo '<input type="hidden" name="csrf" value="' .
        htmlspecialchars((string)csrf(), ENT_QUOTES, 'UTF-8') . '">';
    echo '<input type="hidden" name="plan" value="' .
        htmlspecialchars($signature, ENT_QUOTES, 'UTF-8') . '">';
    echo '<label><input type="checkbox" name="confirm" value="migrate" required> I reviewed the list and want to migrate these record keys.</label>';
    echo '<p><button type="submit">Migrate records in PDS</button></p>';
    echo '</form>';
}

echo '<p><a href="/atprotoexport/publish">Back to publishing</a></p>';
echo '</body></html>';

exit;
