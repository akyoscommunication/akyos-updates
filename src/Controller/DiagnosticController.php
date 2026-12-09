<?php

namespace AkyosUpdates\Controller;

use AkyosUpdates\Service\CrmApiAuthService;
use AkyosUpdates\Service\DiagnosticGuard;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;

/**
 * Diagnostic en lecture seule pour MAW (fiche projet, MCP) : fin des logs, lecture d'un fichier, requête SELECT.
 *
 * Même authentification que l'API CRM (clé du site). Jamais d'écriture ; ce qui est refusé ou masqué est
 * décidé par {@see DiagnosticGuard}.
 */
final class DiagnosticController
{
    private const MAX_LINES = 500;
    private const MAX_BYTES = 65536;
    private const MAX_ROWS = 200;

    public function register(): void
    {
        register_rest_route('akyos-updates/v1', '/crm/logs', [
            'methods' => 'GET',
            'callback' => [$this, 'logs'],
            'permission_callback' => [CrmApiAuthService::class, 'permissionCallback'],
            'args' => ['lines' => ['required' => false, 'type' => 'integer']],
        ]);

        register_rest_route('akyos-updates/v1', '/crm/file', [
            'methods' => 'GET',
            'callback' => [$this, 'file'],
            'permission_callback' => [CrmApiAuthService::class, 'permissionCallback'],
            'args' => ['path' => ['required' => true, 'type' => 'string']],
        ]);

        register_rest_route('akyos-updates/v1', '/crm/query', [
            'methods' => 'POST',
            'callback' => [$this, 'query'],
            'permission_callback' => [CrmApiAuthService::class, 'permissionCallback'],
            'args' => ['sql' => ['required' => true, 'type' => 'string']],
        ]);
    }

    public function logs(WP_REST_Request $request): WP_REST_Response
    {
        $lines = max(1, min(self::MAX_LINES, (int) ($request->get_param('lines') ?: 100)));
        $candidates = array_filter([
            is_string(defined('WP_DEBUG_LOG') ? WP_DEBUG_LOG : null) ? WP_DEBUG_LOG : null,
            WP_CONTENT_DIR . '/debug.log',
            ini_get('error_log') ?: null,
        ]);

        $logs = [];
        foreach (array_unique($candidates) as $file) {
            if (is_file($file) && is_readable($file)) {
                $logs[] = ['file' => $this->relative($file), 'lines' => $this->tail($file, $lines)];
            }
        }

        return new WP_REST_Response(['logs' => $logs]);
    }

    public function file(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $root = $this->root();
        $path = realpath($root . '/' . ltrim((string) $request->get_param('path'), '/'));
        if (false === $path || !str_starts_with($path, $root . '/') || !is_file($path)) {
            return new WP_Error('akyos_updates_not_found', 'Fichier introuvable dans le site.', ['status' => 404]);
        }
        if (DiagnosticGuard::fileRefused($this->relative($path))) {
            return new WP_Error('akyos_updates_forbidden', 'Fichier de secrets : lecture refusée.', ['status' => 403]);
        }

        $size = (int) filesize($path);

        return new WP_REST_Response([
            'path' => $this->relative($path),
            'size' => $size,
            'truncated' => $size > self::MAX_BYTES,
            'content' => (string) file_get_contents($path, false, null, 0, self::MAX_BYTES),
        ]);
    }

    public function query(WP_REST_Request $request): WP_REST_Response|WP_Error
    {
        $sql = rtrim(trim((string) $request->get_param('sql')), ';');
        $refusal = DiagnosticGuard::sqlRefusal($sql);
        if (null !== $refusal) {
            return new WP_Error('akyos_updates_forbidden', $refusal, ['status' => 400]);
        }
        if (preg_match('/^SELECT\s/i', $sql) && !preg_match('/\bLIMIT\s+\d+/i', $sql)) {
            $sql .= ' LIMIT ' . self::MAX_ROWS;
        }

        global $wpdb;
        $rows = $wpdb->get_results($sql, ARRAY_A);
        if ('' !== $wpdb->last_error) {
            return new WP_Error('akyos_updates_query_error', $wpdb->last_error, ['status' => 400]);
        }

        $keyValue = DiagnosticGuard::readsKeyValueTable($sql);
        $secrets = $this->secrets();
        $rows = array_map(
            static fn (array $row): array => DiagnosticGuard::maskRow($row, $keyValue, $secrets),
            array_slice((array) $rows, 0, self::MAX_ROWS)
        );

        return new WP_REST_Response(['prefix' => $wpdb->prefix, 'rows' => $rows, 'count' => count($rows)]);
    }

    /**
     * Secrets du site reconnus dans une valeur, quel que soit le nom de la colonne qui la porte.
     *
     * @return list<string>
     */
    private function secrets(): array
    {
        $secrets = [CrmApiAuthService::getConfiguredKey()];
        foreach (['DB_PASSWORD', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $constant) {
            if (defined($constant)) {
                $secrets[] = (string) constant($constant);
            }
        }

        // Un secret trop court masquerait n'importe quelle valeur qui le contient par hasard.
        return array_values(array_filter($secrets, static fn (string $secret): bool => strlen($secret) >= 8));
    }

    /** Racine du site : dossier du projet Bedrock (au-dessus de web/wp) ou de WordPress. */
    private function root(): string
    {
        $wordpress = rtrim(ABSPATH, '/');
        $bedrock = dirname($wordpress, 2);

        return (string) realpath(is_file($bedrock . '/composer.json') && is_dir($bedrock . '/web') ? $bedrock : $wordpress);
    }

    private function relative(string $file): string
    {
        return ltrim(str_replace($this->root(), '', $file), '/');
    }

    /**
     * @return list<string>
     */
    private function tail(string $file, int $lines): array
    {
        $handle = new \SplFileObject($file, 'r');
        $handle->seek(PHP_INT_MAX);
        $last = $handle->key();
        $output = [];
        for ($line = max(0, $last - $lines); $line <= $last; ++$line) {
            $handle->seek($line);
            $output[] = rtrim((string) $handle->current(), "\r\n");
        }

        return array_values(array_filter($output, static fn (string $line): bool => '' !== $line));
    }
}
