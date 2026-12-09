<?php

/**
 * php tests/LinkKeyExposureCheck.php
 *
 * La clé du site ne sort ni des écrans du plugin ni des réponses crm/* ; le jeton de connexion n'est pas en base.
 */
declare(strict_types=1);

namespace AkyosUpdates\Service {
    final class SiteIdentityService
    {
        public static function collect(): array
        {
            return ['loginUrl' => 'https://example.com/wp-login.php'];
        }
    }
}

namespace {
    $GLOBALS['options'] = [];
    $GLOBALS['transients'] = [];
    $GLOBALS['errors'] = [];
    function get_option(string $k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
    function update_option(string $k, $v, $a = null): bool { $GLOBALS['options'][$k] = $v; return true; }
    function sanitize_text_field($v): string { return trim((string) $v); }
    function wp_unslash($v) { return $v; }
    function apply_filters(string $hook, $value) { return $value; }
    function set_transient(string $k, $v, int $ttl = 0): bool { $GLOBALS['transients'][$k] = $v; return true; }
    function get_transient(string $k) { return $GLOBALS['transients'][$k] ?? false; }
    function delete_transient(string $k): bool { unset($GLOBALS['transients'][$k]); return true; }
    function admin_url(string $p = ''): string { return 'https://example.com/wp-admin/' . $p; }
    function wp_login_url(): string { return 'https://example.com/wp-login.php'; }
    function add_query_arg(string $k, string $v, string $url): string { return $url . '?' . $k . '=' . $v; }
    function is_user_logged_in(): bool { return false; }

    foreach (['CrmApiAuthService', 'LinkSettingsService', 'AccessLogService', 'LoginTokenService'] as $class) {
        require dirname(__DIR__) . '/src/Service/' . $class . '.php';
    }

    function assert_true(bool $ok, string $msg): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL: {$msg}\n");
            exit(1);
        }
    }

    $key = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789AbCdEfGhIjKl';
    $GLOBALS['options']['akyos_updates_link'] = ['pairing_key' => '', 'api_key' => $key, 'linked_at' => '2026-12-09T10:00:00+00:00', 'link_error' => ''];

    $link = new AkyosUpdates\Service\LinkSettingsService();
    $view = $link->publicView();
    assert_true(!str_contains((string) json_encode($view), $key), 'publicView sans la clé entière');
    assert_true(!array_key_exists('api_key', $view), 'publicView sans champ api_key');
    assert_true(str_starts_with($view['api_key_preview'], 'AbCd') && str_contains($view['api_key_preview'], '•'), 'aperçu masqué gardé');
    assert_true(true === $view['linked'] && true === $view['configured'], 'état de liaison gardé');
    assert_true($key === $link->getApiKey(), 'la clé reste lisible côté serveur');

    // Lien de connexion : le transient porte l'empreinte du jeton, pas le jeton.
    ini_set('error_log', '/dev/null');
    $created = (new AkyosUpdates\Service\LoginTokenService())->createLoginLink();
    $token = substr($created['url'], -64);
    assert_true(1 === preg_match('/^[a-f0-9]{64}$/', $token), 'jeton dans le lien');
    $names = implode(' ', array_keys($GLOBALS['transients']));
    assert_true(!str_contains($names, $token), 'jeton absent du nom du transient');
    assert_true(isset($GLOBALS['transients']['akyos_maw_login_' . hash('sha256', $token)]), 'transient nommé par l\'empreinte');

    echo "OK\n";
}
