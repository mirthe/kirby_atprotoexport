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

                throw new \Kirby\Exception('Unauthorized', 403);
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

                throw new \Kirby\Exception('Unauthorized', 403);
            }
        ]

    ]
]);
