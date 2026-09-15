<?php

// ADR-L1-10 (contrat gele ARCHI-L1) : le DEFAUT de ce fichier committe vaut
// argon2id, pas bcrypt. ET-05 est une exigence Must ; une exigence de
// securite dont le respect depend d'un .env non committe n'est pas une
// exigence tenue (BUG-16, meme mecanique appliquee au hachage). Parametres
// Laravel par defaut, superieurs au minimum OWASP (m=19456, t=2, p=1).

return [

    /*
    |--------------------------------------------------------------------------
    | Default Hash Driver
    |--------------------------------------------------------------------------
    |
    | This option lets you specify the default hash driver that will be used
    | to hash passwords for your application. By default, the bcrypt
    | algorithm is used; however, you remain free to modify this option.
    |
    | Supported: "bcrypt", "argon", "argon2id"
    |
    */

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => true,
    ],

    'argon' => [
        'memory' => 65536,
        'threads' => 1,
        'time' => 4,
        'verify' => true,
    ],

    'argon2id' => [
        'memory' => 65536,
        'threads' => 1,
        'time' => 4,
        'verify' => true,
    ],

    'rehash_on_login' => true,

];
