<?php

/**
 * php tests/UninstallCheck.php
 *
 * Désinstallation : clé du site, journal, transients et sauvegardes supprimés ; le reste gardé.
 */
declare(strict_types=1);

$GLOBALS['deleted'] = [];
function delete_option(string $k): bool { $GLOBALS['deleted'][] = $k; return true; }

function assert_true(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$wpdb = new class {
    public string $options = 'wp_options';
    /** @var list<string> */
    public array $queries = [];
    public function esc_like(string $text): string { return addcslashes($text, '_%\\'); }
    public function prepare(string $sql, string $arg): string { return str_replace('%s', "'" . $arg . "'", $sql); }
    public function query(string $sql): int { $this->queries[] = $sql; return 1; }
};

$root = sys_get_temp_dir() . '/akyos-updates-test-' . bin2hex(random_bytes(4));
define('ABSPATH', $root . '/web/wp/');
define('WP_CONTENT_DIR', $root . '/web/app');
foreach ([ABSPATH, WP_CONTENT_DIR . '/akyos-backups/rollback-theme-x/inc', WP_CONTENT_DIR . '/uploads', $root . '/akyos-backups', $root . '/config'] as $dir) {
    mkdir($dir, 0777, true);
}
foreach ([WP_CONTENT_DIR . '/akyos-backups/.htaccess', WP_CONTENT_DIR . '/akyos-backups/rollback-theme-x/inc/a.php', WP_CONTENT_DIR . '/uploads/photo.jpg', $root . '/akyos-backups/db-1.sql.gz', $root . '/config/application.php'] as $file) {
    touch($file);
}

// Appelé hors désinstallation : ne fait rien.
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/uninstall.php'), $output, $code);
assert_true(0 === $code && [] === $output, 'sans WP_UNINSTALL_PLUGIN : sortie immédiate');

define('WP_UNINSTALL_PLUGIN', 'akyos-updates/akyos-updates.php');
require dirname(__DIR__) . '/uninstall.php';

assert_true(in_array('akyos_updates_link', $GLOBALS['deleted'], true), 'option akyos_updates_link supprimée');
assert_true(!in_array('akyos_updates_rgpd', $GLOBALS['deleted'], true) && 2 === count($GLOBALS['deleted']), 'réglages RGPD gardés');
$sql = implode("\n", $wpdb->queries);
assert_true(4 === count($wpdb->queries) && str_contains($sql, "LIKE '\\_transient\\_akyos\\_%'") && str_contains($sql, "LIKE '\\_transient\\_timeout\\_akyos\\_%'"), 'transients du plugin et minuteurs supprimés');
assert_true(!preg_match("/LIKE '%|LIKE '\\\\_transient\\\\_%'/", $sql), 'pas les transients des autres');
assert_true(!is_dir(WP_CONTENT_DIR . '/akyos-backups') && !is_dir($root . '/akyos-backups'), 'dossiers akyos-backups supprimés');
assert_true(is_file(WP_CONTENT_DIR . '/uploads/photo.jpg') && is_file($root . '/config/application.php'), 'rien d\'autre touché');

exec('rm -rf ' . escapeshellarg($root));
echo "OK\n";
