<?php
/*
 * Catchalias – configuration
 * Copy this file to config/config.php and adjust the values.
 * This file contains passwords: it lives outside the web root (public/).
 *
 * The values below are examples for a typical Plesk web hosting package.
 * Look up your own values in the Plesk panel (Databases, Mail).
 */
return [
    'app' => [
        // Address of the web interface, without trailing slash (HTTPS!)
        'base_url' => 'https://alias.example.com',
        // Long random value, e.g.: php -r "echo bin2hex(random_bytes(32));"
        'secret' => 'CHANGE-ME-at-least-32-random-characters',
        // Asked once when creating the first user (/setup)
        'setup_token' => 'CHANGE-ME-setup-code',
        // For running the processor via URL: https://alias.example.com/cron?token=...
        'cron_token' => 'CHANGE-ME-cron-token',
        'timezone' => 'Europe/Berlin',
        // Interface language: 'en' (default) or 'de'. Can also be changed under Settings.
        'locale' => 'en',
        // Allowed origins for the API (Bitwarden, addy.io browser extension). '*' = all.
        'cors_origins' => ['*'],
        // Optional: addy.io version reported to the addy.io apps. They refuse instances older
        // than their minimum; only raise this if a future app version asks for a newer one.
        // 'addy_api_version' => '1.7.5',
    ],

    // Database: MySQL 8 / MariaDB (recommended on shared hosting) …
    // host:   the database host shown in Plesk under "Databases" → "Connection info".
    //         On many hosting platforms the database runs on a separate server –
    //         then this is a host name or IP address, not "localhost".
    // dbname: the DATABASE name (some hosts add a prefix, e.g. k123456_catchalias)
    // user:   the database USER (its own name, not the database name)
    'db' => [
        'dsn' => 'mysql:host=localhost;port=3306;dbname=catchalias;charset=utf8mb4',
        'user' => 'DATABASE-USER',
        'password' => 'DATABASE-PASSWORD',
    ],
    // … or SQLite (file in the data/ folder):
    // 'db' => ['dsn' => 'sqlite:' . __DIR__ . '/../data/catchalias.sqlite'],

    // Domains on which aliases live (all of them must end up in the same mailbox via catch-all)
    'domains' => [
        'mail.example.com',
    ],

    // The catch-all mailbox (created in Plesk under Mail)
    'imap' => [
        'host' => 'mail.example.com',       // IMAP server, see Plesk → Mail → "Mail client setup"
        'port' => 993,
        'encryption' => 'ssl',              // ssl | starttls | none
        'username' => 'catchall@mail.example.com',
        'password' => 'MAILBOX-PASSWORD',
        'inbox' => 'INBOX',
        'folder_root' => 'Catchalias',      // archive folders created by Catchalias
        'verify_peer' => true,              // set to false only if the server's certificate does not match the host name
        'timeout' => 30,
    ],

    // Sending (same mailbox)
    'smtp' => [
        'host' => 'mail.example.com',
        'port' => 465,
        'encryption' => 'ssl',              // ssl | starttls | none
        'username' => 'catchall@mail.example.com',
        'password' => 'MAILBOX-PASSWORD',
        'envelope_from' => '',              // empty = username
        'allow_null_sender' => true,        // bounces with an empty sender (like a real mail server)
        'helo' => 'mail.example.com',
        'verify_peer' => true,
        'timeout' => 30,
    ],

    'mail' => [
        // Address of the catch-all mailbox itself (never treated as an alias)
        'catchall_address' => 'catchall@mail.example.com',
        // Ending of your inbound mail server's host name, as it appears after "by" in the
        // Received headers (see the message diagnostics in the Mailbox view). Catchalias
        // uses it to find the IP of the delivering server for its SPF check.
        // Examples: 'example.com', 'plesk-server.example.net'.
        'mx_hostname_suffix' => 'example.com',
        // Optional: authserv-id of the topmost "Authentication-Results:" header, if your
        // mail server adds one (e.g. 'mail.example.com'). Leave empty if unsure.
        'trusted_authserv_id' => '',
    ],
];
