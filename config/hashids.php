<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Connection Name
    |--------------------------------------------------------------------------
    |
    | Here you may specify which of the connections below you wish to use as
    | your default connection for all work. Of course, you may use many
    | connections at once using the manager class.
    |
    */

    'default' => 'main',

    /*
    |--------------------------------------------------------------------------
    | Hashids Connections
    |--------------------------------------------------------------------------
    |
    | Here are each of the connections setup for your application. Example
    | configuration has been included, but you may add as many connections as
    | you would like.
    |
    */

    'connections' => [

        'main' => [
            // PERINGATAN ROTASI: production saat ini BELUM mengeset HASHIDS_SALT,
            // sehingga efektif memakai fallback di bawah. Mengganti salt (via
            // env atau default ini) mengubah SEMUA hashid yang sudah terbit —
            // seluruh URL berbasis hashid lama akan 404. Rotasi hanya boleh
            // dilakukan bersamaan dengan migrasi link/redirect yang disengaja.
            // Jangan pernah biarkan salt kosong; encode ID jadi mudah ditebak.
            'salt' => env('HASHIDS_SALT', 'ryaze-default-change-me'),
            'length' => 12,
            // 'alphabet' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890'
        ],

        'alternative' => [
            'salt' => 'your-salt-string',
            'length' => 'your-length-integer',
            // 'alphabet' => 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ1234567890'
        ],

    ],

];
