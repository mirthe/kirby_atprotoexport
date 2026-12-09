<?php

function mirtheAtprotoDocumentRkey(string $uuid): string
{
    $alphabet = '234567abcdefghijklmnopqrstuvwxyz';
    $firstCharacterAlphabet = substr($alphabet, 0, 16);
    $digest = hash('sha256', $uuid, true);

    $rkey = $firstCharacterAlphabet[ord($digest[0]) % strlen($firstCharacterAlphabet)];

    for ($i = 1; $i < 13; $i++) {
        $rkey .= $alphabet[ord($digest[$i]) % strlen($alphabet)];
    }

    return $rkey;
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

        [
            'pattern' => 'atprotoexport/dedupe',
            'method'  => 'GET|POST',
            'action'  => function () {
                $kirby = kirby();

                if (
                    ($user = $kirby->user()) &&
                    $user->role()->id() === 'admin'
                ) {
                    return include __DIR__ . '/dedupe.php';
                }

                throw new \Kirby\Exception\PermissionException('Unauthorized');
            }
        ],

        [
            'pattern' => 'atprotoexport/migrate',
            'method'  => 'GET|POST',
            'action'  => function () {
                $kirby = kirby();

                if (
                    ($user = $kirby->user()) &&
                    $user->role()->id() === 'admin'
                ) {
                    return include __DIR__ . '/migrate.php';
                }

                throw new \Kirby\Exception\PermissionException('Unauthorized');
            }
        ]

    ]
]);
