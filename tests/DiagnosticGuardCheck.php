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
    "SELECT ID, post_title FROM wp_posts WHERE post_status = 'private' AND post_title LIKE '%mot de passe%'",
    'SELECT ID, post_title FROM wp_posts WHERE post_type = "page"',
] as $sql) {
    assert_true(null === G::sqlRefusal($sql), 'hors table sensible, permise : ' . $sql . ' → ' . (string) G::sqlRefusal($sql));
}

// --- 1.5.2 : le masquage se décidait sur le nom, pas sur le contenu. ---
$mask = static fn (array $row): array => G::maskRow($row, true);
$allowed = static function (string $sql): void {
    assert_true(null === G::sqlRefusal($sql), 'permise : ' . $sql . ' → ' . (string) G::sqlRefusal($sql));
};

// Cas 1 : secret rangé dans une option au nom anodin. La requête passe, la valeur sous la clé sensible est masquée, le reste reste lisible.
$allowed("SELECT option_name, option_value FROM wp_options WHERE option_name = 'woocommerce_stripe_settings'");
$stripe = $mask(['option_name' => 'woocommerce_stripe_settings', 'option_value' => serialize(['enabled' => 'yes', 'testmode' => 'no', 'publishable_key' => 'pk_live_abc', 'secret_key' => 'sk_live_51Nabcdef', 'webhook' => ['secret' => 'whsec_123', 'url' => 'https://x.test/hook']])])['option_value'];
assert_true(!str_contains($stripe, 'sk_live') && !str_contains($stripe, 'whsec_') && !str_contains($stripe, 'pk_live'), 'cas 1 : clés Stripe masquées');
assert_true(str_contains($stripe, 'testmode') && str_contains($stripe, 'https://x.test/hook') && is_array(unserialize($stripe)), 'cas 1 : le reste des réglages reste lisible et sérialisé');
$smtp = $mask(['option_name' => 'wp_mail_smtp', 'option_value' => serialize(['mail' => ['from_email' => 'contact@x.test', 'mailer' => 'smtp'], 'smtp' => ['host' => 'smtp.x.test', 'user' => 'contact@x.test', 'pass' => 'hunter2']])])['option_value'];
assert_true(!str_contains($smtp, 'hunter2') && str_contains($smtp, 'smtp.x.test'), 'cas 1 : mot de passe SMTP masqué, hôte lisible');
// wpcf7 : la clé secrète est une valeur sous « recaptcha », rangée sous la clé de site.
$cf7 = $mask(['option_name' => 'wpcf7', 'option_value' => serialize(['version' => '5.9', 'recaptcha' => ['6LcSITEKEYsitekey' => '6LcSECRETsecretsecret']])])['option_value'];
assert_true(!str_contains($cf7, '6LcSECRET') && str_contains($cf7, '5.9'), 'cas 1 : clé secrète reCAPTCHA masquée par le nom du tableau parent');
// Même règle en JSON, dans un tableau imbriqué, et dans une valeur encodée à l'intérieur d'une autre.
$json = $mask(['option_name' => 'mon_extension', 'option_value' => '{"mode":"live","apiKey":"AIzaSyABC","comptes":[{"nom":"a","access_token":"ya29.abc"}],"brut":"{\"client_secret\":\"zzz999\"}"}'])['option_value'];
assert_true(!str_contains($json, 'AIzaSy') && !str_contains($json, 'ya29') && !str_contains($json, 'zzz999') && str_contains($json, '"mode":"live"'), 'cas 1 : JSON masqué clé par clé');
// Objet sérialisé et attributs de bloc dans un contenu : lus sans être décodés.
$object = $mask(['option_name' => 'mon_objet', 'option_value' => 'O:8:"stdClass":2:{s:4:"mode";s:4:"live";s:6:"secret";s:9:"sk_objet1";}'])['option_value'];
assert_true(!str_contains($object, 'sk_objet1') && str_contains($object, 'live'), 'cas 1 : objet sérialisé');
$nested = $mask(['option_name' => 'mon_objet', 'option_value' => 'O:8:"stdClass":2:{s:4:"mode";s:4:"live";s:6:"tokens";a:1:{i:0;s:9:"sk_objet2";}}'])['option_value'];
assert_true(!str_contains($nested, 'sk_objet2') && str_contains($nested, 'live'), 'cas 1 : tableau sous une clé sensible dans un objet, la suite est coupée');
$post = G::maskRow(['ID' => '12', 'post_content' => '<!-- wp:acme/carte {"zoom":12,"apiKey":"AIzaSyBLOC","style":{"couleur":"rouge"}} --><p>Bonjour</p>'], false)['post_content'];
assert_true(!str_contains($post, 'AIzaSyBLOC') && str_contains($post, '"zoom":12') && str_contains($post, '<p>Bonjour</p>'), 'cas 1 : attribut de bloc masqué, contenu lisible');
// Secret numérique sous une clé sensible (code, identifiant de compte) : masqué aussi, en sérialisé, en JSON et à la lecture.
foreach ([serialize(['mode' => 'live', 'api_key' => 123456789012345, 'pin' => ['token' => 3.14]]), '{"mode":"live","api_key":123456789012345,"token":3.14}', 'O:8:"stdClass":2:{s:4:"mode";s:4:"live";s:7:"api_key";i:123456789012345;}', '<!-- wp:x {"mode":"live","api_key":123456789012345} -->'] as $numeric) {
    $out = $mask(['option_name' => 'reglage', 'option_value' => $numeric])['option_value'];
    assert_true(!str_contains($out, '123456789012345') && !str_contains($out, '3.14') && str_contains($out, 'live'), 'cas 1 : secret numérique masqué : ' . $numeric);
}
// Mot de passe dans une adresse, sous une clé anodine.
$dsn = $mask(['option_name' => 'reglage', 'option_value' => serialize(['mailer_dsn' => 'smtp://contact:p4ssw0rd@smtp.x.test:587', 'site' => 'https://x.test/a:b@c'])])['option_value'];
assert_true(!str_contains($dsn, 'p4ssw0rd') && str_contains($dsn, 'smtp.x.test:587') && str_contains($dsn, 'https://x.test/a:b@c'), 'cas 1 : mot de passe d\'une adresse masqué');
// Ce qui n'est pas un secret reste intact : droits des rôles (booléens), requête enregistrée (meta_key), extensions actives.
foreach ([
    serialize(['administrator' => ['name' => 'Administrator', 'capabilities' => ['edit_private_posts' => true, 'read_private_pages' => true]]]),
    serialize(['orderby' => 'meta_value', 'meta_key' => 'prix', 'posts_per_page' => 12]),
    serialize(['advanced-custom-fields-pro/acf.php', 'two-factor/two-factor.php']),
    '{"version":3,"settings":{"color":{"palette":[{"slug":"primary","color":"#123456"}]}}}',
] as $plain) {
    assert_true($plain === $mask(['option_name' => 'reglage', 'option_value' => $plain])['option_value'], 'valeur sans secret intacte : ' . $plain);
}
// Sels rangés en base quand wp-config.php ne les définit pas : masqués par leur nom.
assert_true(G::MASK === $mask(['option_name' => 'auth_key', 'option_value' => 'x)7Kq%z'])['option_value'], 'option auth_key masquée');

// Cas 2 : clé de double authentification en méta d'utilisateur.
$allowed("SELECT meta_key, meta_value FROM wp_usermeta WHERE meta_key = '_two_factor_totp_key'");
foreach (['_two_factor_totp_key', 'wp_2fa_totp_key', '_two_factor_backup_codes', 'mo2f_otp_token', 'wfls_2fa', 'googleauthenticator_secret'] as $name) {
    $row = $mask(['meta_key' => $name, 'meta_value' => 'JBSWY3DPEHPK3PXP']);
    assert_true(G::MASK === $row['meta_value'] && $name === $row['meta_key'], 'cas 2 : méta masquée, son nom lisible : ' . $name);
}
assert_true('prix' === $mask(['meta_key' => 'prix', 'meta_value' => '12 €'])['meta_key'] && '12 €' === $mask(['meta_key' => 'prix', 'meta_value' => '12 €'])['meta_value'], 'cas 2 : méta ordinaire intacte');

// Cas 3 : tables que la forme stricte ne couvrait pas.
foreach ([
    // colonne au nom sensible : ni alias, ni fonction, ni filtre, ni tri, quelle que soit la table
    'SELECT consumer_secret x FROM wp_woocommerce_api_keys',
    'SELECT SUBSTRING(consumer_secret, 1, 10) FROM wp_woocommerce_api_keys',
    "SELECT key_id FROM wp_woocommerce_api_keys WHERE consumer_secret LIKE 'cs_a%'",
    'SELECT key_id FROM wp_woocommerce_api_keys ORDER BY consumer_secret',
    "SELECT COUNT(*) FROM wp_wc_webhooks WHERE secret > 'm'",
    "SELECT ID FROM wp_posts WHERE post_password LIKE 'a%'",
    'SELECT MAX(secret) FROM wp_wc_webhooks',
    // toute table de métas : la valeur avec son nom, jamais filtrée ni découpée
    "SELECT meta_value FROM wp_postmeta WHERE meta_key = '_license_key'",
    "SELECT SUBSTRING(meta_value, 1, 20) s FROM wp_postmeta WHERE meta_key = '_stripe_secret'",
    "SELECT post_id FROM wp_postmeta WHERE meta_value LIKE 'sk_live_a%'",
    'SELECT meta_value FROM wp_termmeta',
    'SELECT meta_value v FROM wp_commentmeta',
    "SELECT order_item_id FROM wp_woocommerce_order_itemmeta WHERE meta_value > 'm'",
    // colonnes renommées sans être nommées, sur une table au nom anodin
    'SELECT 1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13 UNION SELECT * FROM wp_wc_webhooks',
    'SELECT 1, 2 UNION ALL (SELECT * FROM wp_wc_webhooks)',
    'SELECT * FROM (WITH c (a, b, c) AS (SELECT * FROM wp_wc_webhooks) SELECT * FROM c) t',
    'SELECT * FROM (TABLE wp_wc_webhooks) AS t (a, b, c)',
    "SELECT 1 FROM wp_posts WHERE (SELECT * FROM wp_wc_webhooks WHERE webhook_id = 1) > (1, 'active', 'm') LIMIT 1",
    'SELECT a.* FROM (SELECT w.* FROM wp_wc_webhooks w) a',
    'SELECT 1 EXCEPT SELECT webhook_id FROM wp_wc_webhooks',
    // chaînes que MySQL pourrait découper autrement que nous
    'SELECT option_name FROM wp_options WHERE option_name = "siteurl"',
    "SELECT option_name FROM wp_options WHERE option_name = 'a\\' OR option_value LIKE 'b%' OR option_name = '\\'",
    "SELECT option_name FROM wp_options `'` WHERE option_value > 'm' AND 1 = `'`.option_id",
    "SELECT option_name FROM wp_options WHERE option_name = 'a",
] as $sql) {
    assert_true(null !== G::sqlRefusal($sql), 'cas 3, refusée : ' . $sql);
}
// La colonne au nom sensible se lit seule, et sort masquée par son nom ; la méta se lit avec son nom, et sort masquée par ce nom.
$allowed('SELECT key_id, description, consumer_secret FROM wp_woocommerce_api_keys');
$allowed('SELECT * FROM wp_woocommerce_api_keys');
$allowed('SELECT * FROM wp_wc_webhooks');
$keys = G::maskRow(['key_id' => '1', 'description' => 'Zapier', 'consumer_key' => 'abc', 'consumer_secret' => 'cs_abc', 'truncated_key' => 'f00'], false);
assert_true('Zapier' === $keys['description'] && G::MASK === $keys['consumer_secret'] && G::MASK === $keys['consumer_key'] && G::MASK === $keys['truncated_key'], 'cas 3 : colonnes au nom sensible masquées');
$allowed("SELECT meta_key, meta_value FROM wp_postmeta WHERE meta_key = '_license_key'");
assert_true(G::MASK === G::maskRow(['meta_key' => '_license_key', 'meta_value' => 'ABCD-1234'], false)['meta_value'], 'cas 3 : méta de licence masquée par son nom');

// Requêtes légitimes : toujours permises.
foreach ([
    "SELECT option_name, option_value FROM wp_options WHERE option_name = 'blogname'",
    "SELECT option_name, option_value FROM wp_options WHERE option_name LIKE '%license%'",
    "SELECT option_name, option_value FROM wp_options WHERE option_name LIKE '\\_transient\\_%' LIMIT 20",
    "SELECT option_name, option_value FROM wp_options WHERE option_name = 'l''option'",
    'SELECT ID, user_login, user_email, user_registered FROM wp_users',
    'SELECT meta_key, meta_value FROM wp_usermeta WHERE user_id = 1',
    'SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = 12',
    'SELECT * FROM wp_postmeta WHERE post_id = 12',
    "SELECT p.ID, p.post_title, m.meta_key, m.meta_value FROM wp_posts p JOIN wp_postmeta m ON m.post_id = p.ID WHERE p.post_type = 'page' AND m.meta_key = '_wp_page_template'",
    "SELECT meta_key, COUNT(*) FROM wp_postmeta GROUP BY meta_key ORDER BY COUNT(*) DESC LIMIT 20",
    "SELECT post_id, meta_key, LENGTH(meta_value) FROM wp_postmeta ORDER BY LENGTH(meta_value) DESC LIMIT 10",
    'SELECT ID, post_title, post_password FROM wp_posts LIMIT 5',
    "SELECT post_type, COUNT(*) n FROM wp_posts GROUP BY post_type",
    "SELECT ID FROM wp_posts WHERE post_content LIKE '%union%' OR post_title LIKE '%with%' OR post_title LIKE '%except%'",
    "SHOW VARIABLES LIKE '%password%'",
    'SHOW CREATE TABLE wp_woocommerce_api_keys',
    "SHOW TABLE STATUS LIKE 'wp_postmeta'",
] as $sql) {
    $allowed($sql);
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
