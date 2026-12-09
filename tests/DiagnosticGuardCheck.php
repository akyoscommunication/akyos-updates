<?php

/**
 * php tests/DiagnosticGuardCheck.php
 *
 * Contournements du diagnostic « lecture seule » relevés à l'audit du 09/12/2026.
 */
declare(strict_types=1);

require dirname(__DIR__) . '/src/Service/DiagnosticGuard.php';

use AkyosUpdates\Service\DiagnosticGuard as G;

function assert_true(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

// Requêtes refusées.
foreach ([
    'SELECT user_pass AS x FROM wp_users',
    "SELECT option_value AS v FROM wp_options WHERE option_name = 'akyos_updates_link'",
    "SELECT ID INTO/**/OUTFILE '/tmp/x' FROM wp_users",
    "SELECT ID INTO OUTFILE '/tmp/x' FROM wp_users",
    'SELECT ID INTO @a FROM wp_users',
    'SELECT 1 -- commentaire',
    'SELECT 1 # commentaire',
    "SELECT meta_value FROM wp_usermeta WHERE meta_key = 'session_tokens'",
    'SELECT user_activation_key k FROM wp_users',
    'SELECT 1; DROP TABLE wp_users',
    'UPDATE wp_options SET option_value = 1',
    'SELECT SLEEP(5)',
] as $sql) {
    assert_true(null !== G::sqlRefusal($sql), 'refusée : ' . $sql);
}
// Requêtes de diagnostic ordinaires : toujours permises.
foreach ([
    "SELECT option_name, option_value FROM wp_options WHERE option_name LIKE 'siteurl'",
    'SELECT ID, user_login, user_email FROM wp_users',
    'SHOW TABLES',
    'DESCRIBE wp_posts',
    "SELECT COUNT(*) FROM wp_posts WHERE post_status = 'publish'",
] as $sql) {
    assert_true(null === G::sqlRefusal($sql), 'permise : ' . $sql);
}

$key = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789AbCdEfGhIjKl';
$link = 'a:2:{s:7:"api_key";s:48:"' . $key . '";s:9:"linked_at";s:0:"";}';

// Ligne nommée : le nom décide, quel que soit l'alias de la valeur.
$row = G::maskRow(['option_id' => '12', 'option_name' => 'akyos_updates_link', 'v' => $link], true);
assert_true($row === ['option_id' => '12', 'option_name' => 'akyos_updates_link', 'v' => G::MASK], 'option akyos_updates_link masquée sous alias');
$row = G::maskRow(['meta_key' => 'session_tokens', 'meta_value' => 'a:1:{...}'], true);
assert_true(G::MASK === $row['meta_value'], 'meta_value masquée d\'après meta_key');
$row = G::maskRow(['option_name' => 'blogname', 'option_value' => 'Mon site'], true);
assert_true('Mon site' === $row['option_value'], 'option ordinaire intacte');

// Ligne d'options lue sans son nom (alias, id) : la valeur décide.
assert_true(G::MASK === G::maskRow(['v' => $link], true)['v'], 'valeur sérialisée à clé sensible masquée');
assert_true(G::MASK === G::maskRow(['v' => $key], true)['v'], 'jeton long masqué');
assert_true('https://example.com' === G::maskRow(['v' => 'https://example.com'], true)['v'], 'valeur ordinaire intacte');
assert_true(['n' => G::MASK, 'v' => G::MASK] === G::maskRow(['n' => 'mailserver_pass', 'v' => 'azerty'], true), 'nom sous alias : toute la ligne masquée');

// Hors options : secret connu ou empreinte de mot de passe, même sans nom (UNION qui renomme les colonnes).
assert_true(G::MASK === G::maskRow(['3' => '$P$BabcdefghijklmnopqrstuvwxyzABCDE'], false)['3'], 'empreinte phpass masquée');
assert_true(G::MASK === G::maskRow(['3' => '$wp$2y$10$abcdefghijklmnopqrstuv'], false)['3'], 'empreinte bcrypt 6.8 masquée');
assert_true(G::MASK === G::maskRow(['x' => 'clé=' . $key], false, [$key])['x'], 'secret connu masqué');
assert_true(G::MASK === G::maskRow(['user_pass' => 'x'], false)['user_pass'], 'colonne sensible masquée');
assert_true(['ID' => '1', 'post_title' => 'Bonjour'] === G::maskRow(['ID' => '1', 'post_title' => 'Bonjour'], false), 'ligne ordinaire intacte');

// Fichiers refusés.
foreach ([
    'wp-config.php', 'wp-config.php.bak', 'web/wp-config-sample.php', 'config/local.php', '.git/config', 'web/app/.git/HEAD',
    'wp-content/wp-defender-secrets.php', '.env', '.env.local', 'auth.json', 'backup.sql', 'dump.sql.zip', 'dump.sql.gz',
    'site.zip', 'wp-content/akyos-backups/db-20261209.sql.gz', 'web/.htpasswd', 'functions.php.old', 'cert/site.key',
] as $path) {
    assert_true(G::fileRefused($path), 'refusé : ' . $path);
}
foreach (['composer.json', '.gitignore', 'config/application.php', 'web/app/themes/akyos/functions.php', 'wp-content/debug.log', '.htaccess'] as $path) {
    assert_true(!G::fileRefused($path), 'permis : ' . $path);
}

echo "OK\n";
