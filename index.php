<?php

function mirtheAtprotoPageDateTime(string $date): DateTimeImmutable
{
    $timezone = option('mirthe.atprotoexport.timezone');

    if (!is_string($timezone) || $timezone === '') {
        throw new InvalidArgumentException('Missing timezone for AT Protocol publication dates.');
    }

    return new DateTimeImmutable($date, new DateTimeZone($timezone));
}

function mirtheAtprotoPublishedAt(string $date): string
{
    return mirtheAtprotoPageDateTime($date)
        ->setTimezone(new DateTimeZone('UTC'))
        ->format('Y-m-d\TH:i:s.v\Z');
}

function mirtheAtprotoDocumentRkey(string $uuid, string $publishedAt): string
{
    $alphabet = '234567abcdefghijklmnopqrstuvwxyz';
    $digest = hash('sha256', $uuid, true);
    $date = new DateTimeImmutable($publishedAt);
    $timestampMicros = (int)$date->format('U') * 1_000_000 + (int)$date->format('u');
    // Keep the TID tied to the publication time while deriving stable tie-breakers from the UUID.
    $timestampMicros += ((ord($digest[1]) << 8) | ord($digest[2])) % 1_000;

    if ($timestampMicros < 0 || $timestampMicros > 9_007_199_254_740_991) {
        throw new InvalidArgumentException('The publication date is outside the TID timestamp range.');
    }

    $clockId = ((ord($digest[0]) << 2) | (ord($digest[1]) >> 6)) & 0x3ff;
    $value = $timestampMicros * 1_024 + $clockId;
    $rkey = '';

    for ($i = 0; $i < 13; $i++) {
        $rkey = $alphabet[$value % 32] . $rkey;
        $value = intdiv($value, 32);
    }

    if ($value !== 0) {
        throw new InvalidArgumentException('The generated TID exceeds 13 characters.');
    }

    return $rkey;
}

function mirtheAtprotoDocumentRecord($page, string $publication): array
{
    $uuid = (string)$page->uuid();
    $publishedAt = mirtheAtprotoPublishedAt((string)$page->date()->value());

    return [
        'rkey' => mirtheAtprotoDocumentRkey($uuid, $publishedAt),
        'record' => [
            '$type' => 'site.standard.document',
            'site' => $publication,
            'title' => $page->title()->value(),
            'description' => html_entity_decode(
                $page->intro()->excerpt(200)->value(),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ),
            'tags' => array_values(array_filter(array_merge(
                [$page->category()->value()],
                $page->tags()->split(',')
            ))),
            'path' => '/' . $page->id(),
            'publishedAt' => $publishedAt,
        ],
    ];
}

function mirtheAtprotoRequest(
    string $pds,
    string $endpoint,
    string $method = 'POST',
    ?array $payload = null,
    ?string $token = null
): array {
    $ch = curl_init(rtrim($pds, '/') . '/xrpc/' . $endpoint);

    $headers = ['Accept: application/json'];

    if ($payload !== null) {
        $headers[] = 'Content-Type: application/json';
    }

    if ($token !== null) {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_TIMEOUT => 30,
    ]);

    if ($payload !== null) {
        curl_setopt(
            $ch,
            CURLOPT_POSTFIELDS,
            json_encode(
                $payload,
                JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
            )
        );
    }

    $response = curl_exec($ch);
    $status = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);

    curl_close($ch);

    if ($response === false) {
        throw new RuntimeException('Connection error: ' . $error);
    }

    $data = json_decode($response, true);

    return [
        'status' => $status,
        'data' => is_array($data) ? $data : [],
    ];
}

function mirtheAtprotoListRecords(
    string $pds,
    string $repo,
    string $collection,
    string $token
): array {
    $records = [];
    $cursor = null;
    $seenCursors = [];

    do {
        $query = [
            'repo' => $repo,
            'collection' => $collection,
            'limit' => 100,
        ];

        if ($cursor !== null) {
            $query['cursor'] = $cursor;
        }

        $response = mirtheAtprotoRequest(
            $pds,
            'com.atproto.repo.listRecords?' . http_build_query($query),
            'GET',
            null,
            $token
        );

        if (
            $response['status'] !== 200 ||
            !isset($response['data']['records']) ||
            !is_array($response['data']['records'])
        ) {
            throw new RuntimeException(
                'Could not list PDS records: ' . json_encode($response['data'])
            );
        }

        $records = array_merge($records, $response['data']['records']);
        $cursor = $response['data']['cursor'] ?? null;

        if ($cursor !== null && !is_string($cursor)) {
            throw new RuntimeException('The PDS returned an invalid pagination cursor.');
        }

        if ($cursor !== null && $cursor !== '') {
            if (isset($seenCursors[$cursor])) {
                throw new RuntimeException('The PDS repeated a pagination cursor.');
            }

            $seenCursors[$cursor] = true;
        }
    } while ($cursor !== null && $cursor !== '');

    return $records;
}

Kirby::plugin('mirthe/atprotoexport', [
    'options' => [
        'repo'        => 'did:plc:' . option('atprotoexport.repo'),
        'publication' => option('atprotoexport.publication'),
        'pds'         => option('atprotoexport.pds'),
        'identifier'  => option('atprotoexport.identifier'),
        'password'    => option('atprotoexport.password'),
        'timezone'    => option('atprotoexport.timezone', 'Europe/Amsterdam'),
    ],
    'routes' => [
        [
            'pattern' => 'atprotoexport/export',
            'action'  => function () {
                $kirby = kirby();

                if (($user = $kirby->user()) && $user->role()->id() === 'admin') {
                    return include __DIR__ . '/export.php';
                }

                throw new \Kirby\Exception\PermissionException('Unauthorized');
            }
        ],

        [
            'pattern' => 'atprotoexport/publish',
            'method'  => 'GET|POST',
            'action'  => function () {
                $kirby = kirby();

                if (
                    ($user = $kirby->user()) &&
                    $user->role()->id() === 'admin'
                ) {
                    return include __DIR__ . '/publish.php';
                }

                throw new \Kirby\Exception\PermissionException('Unauthorized');
            }
        ],

    ]
]);
