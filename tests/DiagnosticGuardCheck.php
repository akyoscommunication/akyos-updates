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

// --- Tables sensibles (utilisateurs, métas d'utilisateur, options) : cas relevés sur la 1.5.0. ---

// Cas 1 : la clé du site lue par morceaux, la ligne désignée par son option_id.
assert_true(null !== G::sqlRefusal('SELECT SUBSTRING(option_value, 60, 20) s FROM wp_options WHERE option_id = 4212'), 'cas 1 : SUBSTRING sur option_value');
// Cas 2 : un UNION renomme les colonnes de wp_users, user_pass n'est jamais nommé.
assert_true(null !== G::sqlRefusal('SELECT SUBSTRING(c, 5, 20) s FROM (SELECT 1 a, 2 b, 3 c, 4 d, 5 e, 6 f, 7 g, 8 h, 9 i, 10 j UNION SELECT * FROM wp_users) t'), 'cas 2 : UNION sur wp_users');
// Cas 3 : chercher l'option_id reste permis (ni le nom ni l'id ne sont secrets), mais il ne sert plus à rien :
// la valeur ne se lit qu'avec son nom, et la ligne ainsi nommée est masquée.
assert_true(null === G::sqlRefusal("SELECT option_id, option_name FROM wp_options WHERE option_name LIKE 'akyos_updates_l%'"), 'cas 3 : recherche par nom permise');
assert_true(null !== G::sqlRefusal('SELECT option_value FROM wp_options WHERE option_id = 4212'), 'cas 3 : valeur sans son nom refusée');
assert_true(null === G::sqlRefusal('SELECT option_name, option_value FROM wp_options WHERE option_id = 4212'), 'cas 3 : valeur avec son nom permise…');
assert_true(G::MASK === G::maskRow(['option_name' => 'akyos_updates_link', 'option_value' => 'a:2:{…}'], true)['option_value'], 'cas 3 : … et masquée d\'après ce nom');

// Mêmes fuites par d'autres chemins : toutes refusées.
foreach ([
    // découpe et encodage
    'SELECT option_name, HEX(option_value) FROM wp_options WHERE option_id = 4212',
    'SELECT option_name, TO_BASE64(option_value) FROM wp_options',
    'SELECT CONCAT(user_login, 1) FROM wp_users',
    'SELECT ID FROM wp_users WHERE ASCII(MID(user_login, 1, 1)) > 64',
    'SELECT option_name, CAST(option_value AS CHAR) FROM wp_options',
    'SELECT GROUP_CONCAT(option_name) FROM wp_options',
    'SELECT option_name, REVERSE (option_value) FROM wp_options',
    'SELECT option_name FROM wp_options WHERE `SUBSTRING`(option_name, 1, 1) = 1',
    // alias : le nom rendu ne serait plus celui de la ligne
    'SELECT option_value AS v FROM wp_options WHERE option_id = 4212',
    "SELECT 'blogname' AS option_name, option_value FROM wp_options WHERE option_id = 4212",
    'SELECT option_id option_name, option_value FROM wp_options',
    'SELECT LENGTH(option_value) option_name, option_value FROM wp_options',
    // sous-requête, UNION, HAVING
    'SELECT * FROM (SELECT * FROM wp_usermeta) t',
    'SELECT ID FROM wp_posts WHERE post_author IN (SELECT ID FROM wp_users)',
    'SELECT 1, 2, 3, 4 UNION SELECT * FROM wp_options',
    'SELECT option_name, option_value v FROM wp_options HAVING v > 1',
    // la valeur comme critère : réponse par oui ou non, caractère par caractère
    "SELECT option_id, option_name FROM wp_options WHERE option_id = 4212 AND option_value LIKE 'a:4%'",
    "SELECT option_id FROM wp_options WHERE option_value REGEXP '^a'",
    "SELECT COUNT(*) FROM wp_options WHERE option_id = 4212 AND option_value > 'M'",
    "SELECT umeta_id FROM wp_usermeta WHERE meta_value LIKE '%administrator%'",
    "SELECT option_name, SUM(option_value > 'M') FROM wp_options",
    "EXPLAIN ANALYZE SELECT option_name FROM wp_options WHERE option_id = 4212 AND option_value > 'M'",
    'SELECT option_name, option_value FROM wp_options ORDER BY 2',
    'SELECT * FROM wp_users ORDER BY 3 DESC',
    'SELECT option_name, MIN(option_value) FROM wp_options',
    'SELECT option_name, option_value FROM wp_options GROUP BY autoload',
    'SELECT * FROM wp_options GROUP BY autoload',
    'SELECT option_name, option_value, COUNT(*) FROM wp_options WHERE option_id IN (1, 4212)',
    // colonnes renommées sans UNION ni second SELECT (MySQL 8), fonctions à fenêtre, analyse de colonnes
    'SELECT * FROM (TABLE wp_options) AS t(a, b, c, d)',
    'SELECT option_name, ROW_NUMBER() OVER (ORDER BY option_id) FROM wp_options',
    'SELECT option_name, option_value FROM wp_options PROCEDURE ANALYSE()',
    "SELECT option_name FROM wp_options WHERE MATCH(option_value) AGAINST ('a')",
    'SELECT option_name, option_value, option_value FROM wp_options WHERE option_value > 1',
    "SHOW TABLES WHERE (SELECT COUNT(*) FROM wp_options WHERE option_id = 4212 AND option_value > 'M') > 0",
    // nom d'une ligne, valeur d'une autre
    'SELECT o2.option_name, o1.option_value FROM wp_options o1 JOIN wp_options o2 ON o2.option_id = 1 WHERE o1.option_id = 4212',
    'SELECT o.option_name, m.meta_value FROM wp_options o, wp_usermeta m',
    'SELECT pm.meta_key, um.meta_value FROM wp_usermeta um STRAIGHT_JOIN wp_postmeta pm ON pm.meta_id = 1',
    'SELECT u.*, o.option_value FROM wp_users u JOIN wp_options o ON o.option_id = 4212',
    // autre préfixe, réseau
    'SELECT meta_value FROM wp_sitemeta WHERE meta_id = 3',
    'SELECT SUBSTR(option_value, 1, 20) FROM `wp_7_options`',
] as $sql) {
    assert_true(null !== G::sqlRefusal($sql), 'table sensible, refusée : ' . $sql);
}
// Diagnostics courants sur ces tables : toujours permis.
foreach ([
    "SELECT option_name, option_value FROM wp_options WHERE option_name IN ('template','stylesheet','active_plugins','permalink_structure','blog_public')",
    "SELECT * FROM wp_options WHERE option_name LIKE '%transient%' LIMIT 5",
    "SELECT option_name, LENGTH(option_value) FROM wp_options WHERE autoload = 'yes' ORDER BY LENGTH(option_value) DESC LIMIT 20",
    "SELECT SUM(LENGTH(option_value)) FROM wp_options WHERE autoload = 'yes'",
    "SELECT autoload, COUNT(*) FROM wp_options GROUP BY autoload",
    'SELECT COUNT(*) FROM wp_users',
    'SELECT ID, user_login, user_email, user_registered FROM wp_users ORDER BY user_registered DESC LIMIT 10',
    "SELECT u.user_login, m.meta_key, m.meta_value FROM wp_users u JOIN wp_usermeta m ON m.user_id = u.ID WHERE m.meta_key = 'wp_capabilities'",
    'SELECT DISTINCT meta_key FROM wp_usermeta',
    "SHOW TABLES LIKE '%options'",
    'DESCRIBE wp_users',
    'EXPLAIN SELECT option_name FROM wp_options WHERE autoload = 1',
] as $sql) {
    assert_true(null === G::sqlRefusal($sql), 'table sensible, permise : ' . $sql . ' → ' . (string) G::sqlRefusal($sql));
}
// Hors de ces tables, rien ne change.
foreach ([
    "SELECT SUBSTRING(post_title, 1, 20) t, COUNT(*) n FROM wp_posts WHERE post_type IN (SELECT post_type FROM wp_posts) GROUP BY 1 HAVING n > 1",
    "SELECT post_id FROM wp_postmeta WHERE meta_value LIKE '%wp-content/uploads%'",
] as $sql) {
    assert_true(null === G::sqlRefusal($sql), 'hors table sensible, permise : ' . $sql);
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
// Cas 4 : les journaux ne se lisent plus par crm/file (requêtes, chemins et jetons peuvent y traîner).
foreach (['wp-content/debug.log', 'web/app/debug.log', 'web/app/uploads/wc-logs/fatal-errors-2026-12-09.log', 'logs/php.log.1', 'error_log', 'web/wp/error_log', 'error_log.1', 'logs/error_log.2', 'php_errorlog.1', 'access_log', 'web/logs/access_log', 'logs/access_log-20261209', 'logs/access_ssl_log.processed'] as $path) {
    assert_true(G::fileRefused($path), 'cas 4, journal refusé : ' . $path);
}
foreach (['composer.json', '.gitignore', 'config/application.php', 'web/app/themes/akyos/functions.php', 'web/app/themes/akyos/inc/logger.php', 'web/app/plugins/x/class-wc-log-handler.php', 'web/app/themes/akyos/blog.php', 'CHANGELOG.md', '.htaccess'] as $path) {
    assert_true(!G::fileRefused($path), 'permis : ' . $path);
}

echo "OK\n";
