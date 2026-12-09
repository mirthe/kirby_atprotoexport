<?php

$repo = option('mirthe.atprotoexport.repo');
$publicationId = option('mirthe.atprotoexport.publication');
$collection = 'site.standard.document';
$publication = "at://{$repo}/site.standard.publication/{$publicationId}";

$file = __DIR__ . '/atprotoexport-export.json';


/**
 * Display a simple result page
 */
function standardSiteResult(string $title, string $message): void
{
    header('Content-Type: text/html; charset=utf-8');

    echo '<!DOCTYPE html>';
    echo '<html lang="en">';
    echo '<head>';
    echo '<meta charset="UTF-8">';
    echo '<title>' . htmlspecialchars($title) . '</title>';
    echo '</head>';
    echo '<body>';

    echo '<h1>' . htmlspecialchars($title) . '</h1>';
    echo '<p>' . nl2br(htmlspecialchars($message)) . '</p>';
    echo '<p><a href="/atprotoexport/publish">Back</a></p>';

    echo '</body>';
    echo '</html>';

    exit;
}


/**
 * Read and validate the export file
 */
if (!is_file($file) || !is_readable($file)) {
    standardSiteResult(
        'Export file not found',
        'Generate an export first at atprotoexport/export.'
    );
}

$json = file_get_contents($file);
$export = json_decode($json, true);

if (
    !is_array($export) ||
    ($export['repo'] ?? null) !== $repo ||
    ($export['collection'] ?? null) !== $collection ||
    !isset($export['records']) ||
    !is_array($export['records'])
) {
    standardSiteResult(
        'Invalid export',
        'The export file does not have the expected structure.'
    );
}

if (count($export['records']) === 0) {
    standardSiteResult(
        'No records',
        'The export file contains no records.'
    );
}


/**
 * Validate records
 */
$records = [];
$seen = [];

foreach ($export['records'] as $item) {

    $rkey = $item['rkey'] ?? null;
    $record = $item['record'] ?? null;

    if (
        !is_string($rkey) ||
        preg_match(
            '/^[234567abcdefghij][234567abcdefghijklmnopqrstuvwxyz]{12}$/',
            $rkey
        ) !== 1
    ) {
        standardSiteResult(
            'Invalid record key',
            'Generate a new export before publishing. Record keys must be valid AT Protocol TIDs.'
        );
    }

    if (
        !is_array($record) ||
        ($record['$type'] ?? null) !== $collection ||
        ($record['site'] ?? null) !== $publication ||
        !is_string($record['path'] ?? null) ||
        $record['path'] === ''
    ) {
        standardSiteResult(
            'Invalid record',
            'One or more records contain invalid data.'
        );
    }

    if (isset($seen[$rkey])) {
        standardSiteResult(
            'Duplicate record key',
            'The export contains a duplicate record key: ' . $rkey
        );
    }

    $seen[$rkey] = true;

    $records[] = [
        'rkey' => $rkey,
        'record' => $record,
    ];
}


/**
 * Show a summary before publishing
 */
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {

    header('Content-Type: text/html; charset=utf-8');

    echo '<!DOCTYPE html>';
    echo '<html lang="en">';
    echo '<head>';
    echo '<meta charset="UTF-8">';
    echo '<title>Publish to AT Protocol</title>';
    echo '</head>';
    echo '<body>';

    echo '<h1>Publish to AT Protocol</h1>';

    echo '<p>Export file found.</p>';
    echo '<p>Number of records: <strong>' . count($records) . '</strong></p>';

    echo '<p>Repo: ' . htmlspecialchars($repo) . '</p>';
    echo '<p>Collection: ' . htmlspecialchars($collection) . '</p>';

    echo '<form method="post">';
    echo '<button type="submit">Publish to PDS</button>';
    echo '</form>';

    echo '</body>';
    echo '</html>';

    exit;
}


/**
 * Configuratie uitlezen
 */
$pds = option('mirthe.atprotoexport.pds');
$identifier = option('mirthe.atprotoexport.identifier');
$password = option('mirthe.atprotoexport.password');

if (
    !$repo ||
    $repo === 'did:plc:' ||
    !$publicationId ||
    !$pds ||
    !$identifier ||
    !$password
) {
    standardSiteResult(
        'Configuration missing',
        'Check the AT Protocol settings in config.php.'
    );
}


/**
 * Inloggen bij PDS
 */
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
        standardSiteResult(
            'Login failed',
            'The PDS rejected the login credentials. Check your configuration and app password.'
        );
    }

    if (($login['data']['did'] ?? null) !== $repo) {
        standardSiteResult(
            'Incorrect account',
            'The signed-in account does not have the expected DID.'
        );
    }

    $token = $login['data']['accessJwt'];

    /**
     * Find existing documents by their stable Kirby path as well as by rkey.
     */
    $existingByPath = [];

    foreach (
        mirtheAtprotoListRecords($pds, $repo, $collection, $token)
        as $existingRecord
    ) {
        $value = $existingRecord['value'] ?? null;
        $uri = $existingRecord['uri'] ?? null;

        if (
            !is_array($value) ||
            ($value['site'] ?? null) !== $publication ||
            !is_string($value['path'] ?? null) ||
            !is_string($uri)
        ) {
            continue;
        }

        $lastSlash = strrpos($uri, '/');

        if ($lastSlash === false || $lastSlash === strlen($uri) - 1) {
            continue;
        }

        $existingRkey = substr($uri, $lastSlash + 1);
        $existingByPath[$value['path']][$existingRkey] = true;
    }


    /**
     * Bestaande records controleren
     */
    $writes = [];
    $created = 0;
    $updated = 0;

    foreach ($records as $item) {

        $rkey = $item['rkey'];
        $record = $item['record'];

        foreach (array_keys($existingByPath[$record['path']] ?? []) as $existingRkey) {
            if ($existingRkey !== $rkey) {
                standardSiteResult(
                    'Possible duplicate document',
                    'A document with the same path already exists under a different record key (' .
                    $existingRkey . '). No records were published; review this key before continuing.'
                );
            }
        }

        $query = http_build_query([
            'repo' => $repo,
            'collection' => $collection,
            'rkey' => $rkey,
        ]);

        $existing = mirtheAtprotoRequest(
            $pds,
            'com.atproto.repo.getRecord?' . $query,
            'GET',
            null,
            $token
        );

        if ($existing['status'] === 200) {

            $action = 'update';
            $updated++;

        } elseif (
            in_array($existing['status'], [400, 404], true) &&
            ($existing['data']['error'] ?? '') === 'RecordNotFound'
        ) {

            $action = 'create';
            $created++;

        } else {

            standardSiteResult(
                'Record check failed',
                'Could not check record ' . $rkey . ': ' .
                json_encode($existing['data'])
            );
        }

        $writes[] = [
            '$type' => 'com.atproto.repo.applyWrites#' . $action,
            'collection' => $collection,
            'rkey' => $rkey,
            'value' => $record,
        ];
    }


    /**
     * Batch publiceren
     */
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

        standardSiteResult(
            'Publishing failed',
            json_encode($result['data'], JSON_PRETTY_PRINT)
        );
    }


    /**
     * Resultaat tonen
     */
    standardSiteResult(
        'Publishing succeeded',
        count($writes) . ' records processed.' . "\n\n" .
        'Created: ' . $created . "\n" .
        'Updated: ' . $updated
    );

} catch (Throwable $e) {

    standardSiteResult(
        'Something went wrong',
        $e->getMessage()
    );
}
