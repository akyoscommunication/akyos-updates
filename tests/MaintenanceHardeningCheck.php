<?php

/**
 * php tests/MaintenanceHardeningCheck.php
 *
 * install-theme-package : hôtes autorisés seulement. Sauvegardes hors de la racine web sur Bedrock.
 */
declare(strict_types=1);

function apply_filters(string $hook, $value) { return $GLOBALS['filters'][$hook] ?? $value; }
function wp_parse_url(string $url, int $component = -1) { return parse_url($url, $component); }
function untrailingslashit(string $path): string { return rtrim($path, '/\\'); }
function wp_mkdir_p(string $dir): bool { return is_dir($dir) || mkdir($dir, 0777, true); }

function assert_true(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$classic = 'classic' === ($argv[1] ?? '');
$root = sys_get_temp_dir() . '/akyos-updates-test-' . bin2hex(random_bytes(4));
// Bedrock : racine/web/wp et racine/web/app. Classique : WordPress à la racine, wp-content dedans.
define('ABSPATH', $classic ? $root . '/' : $root . '/web/wp/');
define('WP_CONTENT_DIR', $classic ? $root . '/wp-content' : $root . '/web/app');
mkdir(ABSPATH, 0777, true);
mkdir(WP_CONTENT_DIR, 0777, true);

require dirname(__DIR__) . '/src/Service/MaintenanceCommandService.php';

use AkyosUpdates\Service\MaintenanceCommandService as M;

if ($classic) {
    assert_true(WP_CONTENT_DIR . '/akyos-backups' === M::backupDir(), 'WordPress classique : dossier actuel gardé');
    assert_true(is_file(WP_CONTENT_DIR . '/akyos-backups/.htaccess'), 'dossier fermé au web');
    exec('rm -rf ' . escapeshellarg($root));
    echo "OK\n";
    exit(0);
}

// Hôtes du zip.
$signed = 'https://marketplace-downloads.customer.envatousercontent.com/files/1/theme.zip?Signature=a~b&Expires=1';
assert_true(M::packageHostAllowed($signed), 'lien Envato accepté par défaut');
foreach ([
    'https://evil.example/theme.zip',
    'http://marketplace-downloads.customer.envatousercontent.com/theme.zip',
    'https://envatousercontent.com.evil.example/theme.zip',
    'https://evilenvato.com/theme.zip',
    'https://envato.com@evil.example/theme.zip',
    'https://evil.example\\@envato.com/theme.zip',
    'https:///theme.zip',
    '',
] as $url) {
    assert_true(!M::packageHostAllowed($url), 'refusé : ' . $url);
}
$GLOBALS['filters']['akyos_updates_package_hosts'] = [];
assert_true(!M::packageHostAllowed($signed), 'liste vide : refus');
$GLOBALS['filters']['akyos_updates_package_hosts'] = ['Zips.Example.org'];
assert_true(M::packageHostAllowed('https://zips.example.org/t.zip') && !M::packageHostAllowed($signed), 'la liste du site remplace celle par défaut');

// Plus aucune vérification de certificat coupée en dur.
assert_true(!str_contains((string) file_get_contents(dirname(__DIR__) . '/src/Service/MaintenanceCommandService.php'), "'sslverify' => false"), 'sslverify => false retiré');

// Bedrock : sauvegardes au-dessus de web/, les anciennes suivent.
mkdir($root . '/config');
touch($root . '/config/application.php');
mkdir(WP_CONTENT_DIR . '/akyos-backups');
touch(WP_CONTENT_DIR . '/akyos-backups/db-20261201-000000-abc.sql.gz');
assert_true($root . '/akyos-backups' === M::backupDir(), 'Bedrock : racine du projet');
assert_true(is_file($root . '/akyos-backups/db-20261201-000000-abc.sql.gz') && !is_dir(WP_CONTENT_DIR . '/akyos-backups'), 'anciennes sauvegardes déplacées hors de web/');
exec('rm -rf ' . escapeshellarg($root));

// Même contrôle pour un WordPress classique : ABSPATH est une constante, d'où le second processus.
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' classic', $output, $code);
assert_true(0 === $code, 'cas WordPress classique : ' . implode("\n", $output));

echo "OK\n";
