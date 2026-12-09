<?php

namespace AkyosUpdates\Service;

final class MawRegistrationService
{
    /** Seule adresse de MAW écrite dans le plugin : la liaison et le widget du tableau de bord en partent. */
    public const DEFAULT_URL = 'https://maw.akyos.com';

    public function __construct(private LinkSettingsService $link)
    {
    }

    /**
     * @return array{success: bool, message: string}
     */
    public function register(): array
    {
        $settings = $this->link->get();
        $pairingKey = trim((string) ($settings['pairing_key'] ?? ''));
        if ($pairingKey === '') {
            return [
                'success' => false,
                'message' => 'Saisis la clé de liaison fournie par MAW.',
            ];
        }

        $apiKey = $this->link->ensureApiKey();
        $url = $this->resolveRegisterUrl();

        $body = array_merge(
            SiteIdentityService::collect(),
            [
                'pairingKey' => $pairingKey,
                'apiKey' => $apiKey,
                'pluginVersion' => defined('AKYOS_UPDATES_VERSION') ? (string) constant('AKYOS_UPDATES_VERSION') : '',
                'company' => $this->company(),
            ]
        );

        $response = wp_remote_post($url, [
            'timeout' => 15,
            'headers' => [
                'Content-Type' => 'application/json',
                'X-Akyos-Api-Key' => $apiKey,
            ],
            'body' => wp_json_encode($body),
        ]);

        if (is_wp_error($response)) {
            $message = $response->get_error_message();
            $this->link->markLinkError($message);

            return [
                'success' => false,
                'message' => $message,
            ];
        }

        $status = (int) wp_remote_retrieve_response_code($response);
        $decoded = json_decode((string) wp_remote_retrieve_body($response), true);
        $remoteMessage = is_array($decoded) && is_string($decoded['message'] ?? null)
            ? (string) $decoded['message']
            : '';

        if ($status < 200 || $status >= 300) {
            $message = $remoteMessage !== ''
                ? $remoteMessage
                : sprintf('Échec de liaison MAW (HTTP %d).', $status);
            $this->link->markLinkError($message);

            return [
                'success' => false,
                'message' => $message,
            ];
        }

        $this->link->markLinked();

        return [
            'success' => true,
            'message' => $remoteMessage !== '' ? $remoteMessage : 'Site lié à MAW.',
        ];
    }

    /**
     * Mentions légales du panneau RGPD : MAW s'en sert pour créer le client quand le site lui est inconnu.
     *
     * @return array<string, string>
     */
    private function company(): array
    {
        $legal = (new RgpdSettingsService())->get();

        return array_filter([
            'name' => trim((string) ($legal['legal_company_name'] ?? '')),
            'siret' => trim((string) ($legal['legal_siret'] ?? '')),
            'vat' => trim((string) ($legal['legal_tva'] ?? '')),
            'email' => trim((string) ($legal['mail'] ?? '')),
        ], static fn (string $value): bool => $value !== '');
    }

    /**
     * URL d'enregistrement MAW, dérivée de l'URL de base configurable.
     */
    private function resolveRegisterUrl(): string
    {
        $url = rtrim(self::baseUrl(), '/') . '/api/akyos-updates/link';

        // Compat : le filtre historique peut surcharger l'URL complète.
        return (string) apply_filters('akyos_updates_maw_register_url', $url);
    }

    /**
     * URL de base de l'outil MAW. Priorité :
     *  1. constante AKYOS_UPDATES_MAW_URL (wp-config.php) ;
     *  2. filtre akyos_updates_maw_url ;
     *  3. DEFAULT_URL.
     */
    public static function baseUrl(): string
    {
        if (defined('AKYOS_UPDATES_MAW_URL')) {
            $constant = trim((string) constant('AKYOS_UPDATES_MAW_URL'));
            if ($constant !== '') {
                return $constant;
            }
        }

        return (string) apply_filters('akyos_updates_maw_url', self::DEFAULT_URL);
    }
}
