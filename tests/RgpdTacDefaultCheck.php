<?php

/**
 * php tests/RgpdTacDefaultCheck.php
 *
 * tarteaucitron : copie embarquée par défaut pour une nouvelle installation, CDN gardé par les sites déjà réglés.
 */
declare(strict_types=1);

$GLOBALS['options'] = [];
function get_option(string $k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function sanitize_email($v): string { return (string) $v; }
function sanitize_text_field($v): string { return trim((string) $v); }
function sanitize_textarea_field($v): string { return trim((string) $v); }
function sanitize_key($v): string { return strtolower((string) $v); }
function esc_url_raw($v): string { return (string) $v; }
function wp_kses_post($v): string { return (string) $v; }
function wp_strip_all_tags($v): string { return strip_tags((string) $v); }
function wp_unslash($v) { return $v; }
function absint($v): int { return abs((int) $v); }
function apply_filters(string $hook, $value) { return $value; }

define('DAY_IN_SECONDS', 86400);
define('HOUR_IN_SECONDS', 3600);
define('MINUTE_IN_SECONDS', 60);
function get_transient(string $k) { return false; }
function set_transient(string $k, $v, int $ttl = 0): bool { return true; }
function is_wp_error($v): bool { return false; }
function wp_remote_get(string $url, array $args = []) { return ['response' => ['code' => 503], 'body' => '']; }
function wp_remote_retrieve_response_code($r): int { return 503; }
function wp_remote_retrieve_body($r): string { return ''; }
define('AKYOS_UPDATES_PLUGIN_DIR', dirname(__DIR__) . '/');
require AKYOS_UPDATES_PLUGIN_DIR . 'src/Autoloader.php';
AkyosUpdates\Autoloader::register();

use AkyosUpdates\Service\RgpdSettingsService as S;

function assert_true(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

assert_true(false === S::defaults()['tac_use_cdn'], 'défaut : copie embarquée');
assert_true(false === (new S())->get()['tac_use_cdn'], 'nouvelle installation : copie embarquée');

$GLOBALS['options'][S::OPTION_KEY] = ['enabled' => true, 'service_type' => S::SERVICE_TARTEAUCITRON, 'site_name' => 'Ancien site'];
assert_true(true === (new S())->get()['tac_use_cdn'], 'site réglé avant ce choix : reste sur le CDN');
$GLOBALS['options'][S::OPTION_KEY]['tac_use_cdn'] = false;
assert_true(false === (new S())->get()['tac_use_cdn'], 'choix enregistré respecté (copie embarquée)');
$GLOBALS['options'][S::OPTION_KEY]['tac_use_cdn'] = true;
assert_true(true === (new S())->get()['tac_use_cdn'], 'choix enregistré respecté (CDN)');

// La copie embarquée existe bien là où RgpdFrontend la charge.
$vendor = AKYOS_UPDATES_PLUGIN_DIR . 'assets/rgpd/vendor/tarteaucitronjs/';
foreach (['tarteaucitron.js', 'tarteaucitron.services.js', 'tarteaucitron.services.min.js', 'css/tarteaucitron.min.css', 'lang/tarteaucitron.fr.min.js', 'lang/tarteaucitron.en.min.js'] as $file) {
    assert_true(is_file($vendor . $file), 'copie embarquée : ' . $file);
}
exec('git -C ' . escapeshellarg(AKYOS_UPDATES_PLUGIN_DIR) . ' check-ignore -q assets/rgpd/vendor/tarteaucitronjs/tarteaucitron.js', $output, $ignored);
assert_true(1 === $ignored, 'la copie embarquée n\'est pas ignorée par Git');

echo "OK\n";
