<?php

/**
 * php tests/SecurityHardeningCheck.php
 *
 * Serveur Vite cherché seulement en développement, mot de passe Admin lite rendu seulement à WP-CLI,
 * jeton GitHub jamais dans une URL, une seule adresse de MAW.
 */
declare(strict_types=1);

namespace AkyosUpdates\Service {
    final class BrandaService
    {
        public const ROLE_ADMIN_LITE = 'admin_lite';
        public static function ensureAdminLiteRoleExists(): void
        {
        }
        public static function getUsersWithAdminLiteRole(): array
        {
            return [];
        }
    }
}

namespace {
    $GLOBALS['env'] = 'production';
    $GLOBALS['filters'] = [];
    $GLOBALS['transients'] = [];
    function wp_get_environment_type(): string { return $GLOBALS['env']; }
    function apply_filters(string $hook, $value) { return $GLOBALS['filters'][$hook] ?? $value; }
    function get_transient(string $k) { return $GLOBALS['transients'][$k] ?? false; }
    function sanitize_email($v): string { return (string) $v; }
    function is_email($v): bool { return str_contains((string) $v, '@'); }
    function sanitize_text_field($v): string { return trim((string) $v); }
    function email_exists($v): bool { return false; }
    function sanitize_user($v, bool $strict = false): string { return (string) $v; }
    function username_exists($v): bool { return false; }
    function wp_generate_password(int $length = 12): string { return str_repeat('p', $length); }
    function wp_insert_user(array $user): int { return 7; }
    function is_wp_error($v): bool { return false; }
    function get_role(string $role) { return null; }

    define('HOUR_IN_SECONDS', 3600);
    define('MINUTE_IN_SECONDS', 60);
    $src = dirname(__DIR__) . '/src/';
    foreach (['Plugin/AdminPage', 'Core/Actions/ActionInterface', 'Core/Actions/ActionResult', 'Core/Actions/BackOffice/CreateAdminLiteUserAction', 'Service/GithubReleaseService', 'Service/MawRegistrationService'] as $file) {
        require $src . $file . '.php';
    }

    function assert_true(bool $ok, string $msg): void
    {
        if (!$ok) {
            fwrite(STDERR, "FAIL: {$msg}\n");
            exit(1);
        }
    }

    // 5. Serveur Vite : jamais sondé en production.
    assert_true(!AkyosUpdates\Plugin\AdminPage::isDevEnvironment(), 'production : pas de sonde');
    $GLOBALS['env'] = 'local';
    assert_true(AkyosUpdates\Plugin\AdminPage::isDevEnvironment(), 'environnement local : sonde');
    $GLOBALS['env'] = 'production';

    // 7. Admin lite : mot de passe jamais rendu hors WP-CLI, même demandé.
    $payload = ['email' => 'client@example.com', 'displayName' => 'Client', 'notify' => false, 'returnCredentials' => true];
    $result = (new AkyosUpdates\Core\Actions\CreateAdminLiteUserAction())->run($payload)->toArray();
    assert_true(true === $result['success'] && !str_contains((string) json_encode($result), 'pppp'), 'REST : pas de mot de passe dans la réponse');
    define('WP_CLI', true);
    $result = (new AkyosUpdates\Core\Actions\CreateAdminLiteUserAction())->run($payload)->toArray();
    assert_true(str_contains((string) json_encode($result), str_repeat('p', 24)) && str_contains((string) json_encode($result), '"login":"client"'), 'WP-CLI : identifiants rendus à MAW');

    // 8. Jeton GitHub : en en-tête pour le zip du dépôt, jamais dans l'URL ni vers un autre hôte.
    define('AKYOS_UPDATES_GITHUB_TOKEN', 'ghp_secret');
    $zip = 'https://api.github.com/repos/akyoscommunication/akyos-updates/zipball/v1.5.0';
    $GLOBALS['transients']['akyos_updates_github_release'] = ['version' => '1.5.0', 'detailsUrl' => '', 'zipballUrl' => $zip];
    $G = AkyosUpdates\Service\GithubReleaseService::class;
    assert_true($zip === $G::getZipballUrl(), 'URL du zip sans jeton');
    assert_true('Bearer ghp_secret' === $G::authorizeDownload(['headers' => ['Accept' => 'x']], $zip)['headers']['Authorization'], 'jeton en en-tête pour le zip');
    assert_true(['timeout' => 5] === $G::authorizeDownload(['timeout' => 5], 'https://example.com/zipball'), 'aucun jeton vers un autre hôte');
    assert_true(['timeout' => 5] === $G::authorizeDownload(['timeout' => 5], 'https://api.github.com/repos/autre/depot/zipball/v1'), 'aucun jeton vers un autre dépôt');

    // 8. Une seule adresse de MAW dans le code, d'où partent la liaison et le widget.
    $M = AkyosUpdates\Service\MawRegistrationService::class;
    assert_true($M::DEFAULT_URL === $M::baseUrl(), 'adresse par défaut');
    $hosts = [];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
        if (preg_match_all('#https?://(maw\.akyos\.com|[\w.-]*mon-agence-web\.io)#', (string) file_get_contents($file->getPathname()), $found)) {
            $hosts[$file->getFilename()] = $found[0];
        }
    }
    unset($hosts['LinkCommand.php']); // exemple de la documentation de la commande
    assert_true(['MawRegistrationService.php' => [$M::DEFAULT_URL]] === $hosts, 'adresse de MAW écrite ailleurs : ' . json_encode($hosts));

    echo "OK\n";
}
