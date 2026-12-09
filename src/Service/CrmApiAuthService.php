<?php

namespace AkyosUpdates\Service;

use WP_Error;
use WP_REST_Request;

final class CrmApiAuthService
{
    public const HEADER_API_KEY = 'X-Akyos-Api-Key';

    public static function isConfigured(): bool
    {
        return self::getConfiguredKey() !== '';
    }

    public static function getConfiguredKey(): string
    {
        if (defined('AKYOS_UPDATES_MAW_KEY')) {
            $key = constant('AKYOS_UPDATES_MAW_KEY');
            if (is_string($key) && trim($key) !== '') {
                return trim($key);
            }
        }

        static $linkService = null;
        if ($linkService === null) {
            $linkService = new LinkSettingsService();
        }

        return $linkService->getApiKey();
    }

    /** Adresse de l'appelant. Derrière un proxy (Cloudflare…), le filtre rend l'adresse d'origine. */
    public static function remoteIp(): string
    {
        return trim((string) apply_filters('akyos_updates_remote_ip', (string) ($_SERVER['REMOTE_ADDR'] ?? '')));
    }

    /**
     * Adresses autorisées à appeler crm/* : constante AKYOS_UPDATES_MAW_IPS (liste ou « a,b »), puis filtre
     * akyos_updates_maw_ips. Liste vide : pas de restriction.
     *
     * @return list<string>
     */
    public static function allowedIps(): array
    {
        $ips = defined('AKYOS_UPDATES_MAW_IPS') ? constant('AKYOS_UPDATES_MAW_IPS') : [];
        $ips = apply_filters('akyos_updates_maw_ips', is_string($ips) ? explode(',', $ips) : (array) $ips);

        return array_values(array_filter(array_map(static fn ($ip): string => trim((string) $ip), (array) $ips)));
    }

    /**
     * ponytail: adresses exactes seulement ; plages CIDR à ajouter si MAW sort un jour par plusieurs adresses.
     *
     * @param list<string> $allowed
     */
    public static function ipAllowed(string $ip, array $allowed): bool
    {
        if ([] === $allowed) {
            return true;
        }
        // inet_pton : « ::1 » et « 0:0:0:0:0:0:0:1 » sont la même adresse.
        $packed = @inet_pton($ip);
        foreach ($allowed as $candidate) {
            if (false !== $packed && $packed === @inet_pton($candidate)) {
                return true;
            }
        }

        return false;
    }

    /** @return true|WP_Error */
    public static function validate(?WP_REST_Request $request = null): bool|WP_Error
    {
        // Avant la clé : une adresse étrangère n'apprend rien, pas même si la clé est bonne.
        if (!self::ipAllowed(self::remoteIp(), self::allowedIps())) {
            return new WP_Error('akyos_updates_forbidden_ip', 'Adresse non autorisée pour l\'API CRM.', ['status' => 403]);
        }

        $expected = self::getConfiguredKey();
        if ($expected === '') {
            return new WP_Error(
                'akyos_updates_unauthorized',
                'Clé API CRM non configurée (Réglages → Connexion MAW ou AKYOS_UPDATES_MAW_KEY dans wp-config.php).',
                ['status' => 401]
            );
        }

        $provided = self::extractKeyFromRequest($request);
        if ($provided === '') {
            return new WP_Error(
                'akyos_updates_unauthorized',
                'Clé API manquante (header X-Akyos-Api-Key ou Authorization: Bearer).',
                ['status' => 401]
            );
        }

        if (!hash_equals($expected, $provided)) {
            return new WP_Error(
                'akyos_updates_unauthorized',
                'Clé API invalide.',
                ['status' => 401]
            );
        }

        return true;
    }

    public static function permissionCallback(WP_REST_Request $request): bool|WP_Error
    {
        $result = self::validate($request);

        return $result === true ? true : $result;
    }

    private static function extractKeyFromRequest(?WP_REST_Request $request): string
    {
        if ($request instanceof WP_REST_Request) {
            $header = $request->get_header(self::HEADER_API_KEY);
            if (is_string($header) && trim($header) !== '') {
                return trim($header);
            }

            $auth = $request->get_header('authorization');
            if (is_string($auth) && preg_match('/^\s*Bearer\s+(.+)$/i', $auth, $m) === 1) {
                return trim($m[1]);
            }
        }

        if (isset($_SERVER['HTTP_X_AKYOS_API_KEY']) && is_string($_SERVER['HTTP_X_AKYOS_API_KEY'])) {
            return trim($_SERVER['HTTP_X_AKYOS_API_KEY']);
        }

        if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            if (preg_match('/^\s*Bearer\s+(.+)$/i', $_SERVER['HTTP_AUTHORIZATION'], $m) === 1) {
                return trim($m[1]);
            }
        }

        return '';
    }
}
