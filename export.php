<?php

$kirby = kirby();

$repo = option('mirthe.atprotoexport.repo');
if (!is_string($repo) || $repo === 'did:plc:') {
    throw new RuntimeException('Missing repository ID in atprotoexport.repo configuration.');
}

$collection = 'site.standard.document';
$publication = "at://{$repo}/site.standard.publication/". option('mirthe.atprotoexport.publication');

// Export posts published on or after this date (optional)
$fromDate = '2026-10-01';

// Filter posts by this tag (optional)
$tag = 'uitgelicht';

// get posts
$pages = $kirby->site()->index()
    ->filterBy('template', 'blogpost')
    // ->filter(function ($page) {
    //     $date = $page->date()->toDate('yyyy-MM-dd');
    //     return $date >= '2026-01-01' && $date <= '2026-12-31';
    // })
    // ->filterBy('tags', $tag, ',')
    ->sortBy('date', 'desc')
    ->limit(10);

$records = [];
$seenRkeys = [];

foreach ($pages as $page) {
    $item = mirtheAtprotoDocumentRecord($page, $publication);
    $rkey = $item['rkey'];

    if (isset($seenRkeys[$rkey])) {
        throw new RuntimeException('Two blog posts generated the same AT Protocol record key: ' . $rkey);
    }

    $seenRkeys[$rkey] = true;
    $records[] = $item;
}


$payload = [
    'repo' => $repo,
    'collection' => $collection,
    'records' => $records,
];

$json = json_encode(
    $payload,
    JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT
);

if ($json === false) {
    throw new RuntimeException('JSON encoding failed: ' . json_last_error_msg());
}

$file = __DIR__ . '/atprotoexport-export.json';

if (file_put_contents($file, $json, LOCK_EX) === false) {
    throw new RuntimeException('Could not write export file.');
}

header('Content-Type: application/json; charset=utf-8');

echo $json;

exit();
