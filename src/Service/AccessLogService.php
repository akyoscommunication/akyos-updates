<?php

namespace AkyosUpdates\Service;

/**
 * Journal des accès distants : appels crm/* et connexions par lien. Jamais la clé ni le jeton, seulement
 * la route, l'adresse et le résultat.
 *
 * Tout part dans le journal d'erreurs PHP. Les accès acceptés sont aussi gardés en base (les 300 derniers,
 * option akyos_updates_access_log) ; pas les refus, que n'importe qui peut provoquer en rafale.
 */
final class AccessLogService
{
    public const OPTION_KEY = 'akyos_updates_access_log';
    private const KEPT = 300;

    public static function register(): void
    {
        add_filter('rest_post_dispatch', [self::class, 'logCrmCall'], 10, 3);
    }

    /**
     * @param mixed $response
     * @param mixed $server
     * @param mixed $request
     *
     * @return mixed
     */
    public static function logCrmCall($response, $server, $request)
    {
        $route = is_object($request) && method_exists($request, 'get_route') ? (string) $request->get_route() : '';
        if (str_starts_with($route, '/akyos-updates/v1/crm/')) {
            $status = is_object($response) && method_exists($response, 'get_status') ? (int) $response->get_status() : 0;
            self::add($request->get_method() . ' ' . $route, (string) $status, !in_array($status, [401, 403], true));
        }

        return $response;
    }

    public static function add(string $event, string $result, bool $keep = true): void
    {
        $entry = ['at' => gmdate('c'), 'event' => $event, 'ip' => CrmApiAuthService::remoteIp(), 'result' => $result];
        error_log('[akyos-updates] ' . implode(' | ', $entry));
        if (!$keep) {
            return;
        }
        $log = get_option(self::OPTION_KEY, []);
        $log = is_array($log) ? $log : [];
        $log[] = $entry;
        update_option(self::OPTION_KEY, array_slice($log, -self::KEPT), false);
    }
}
