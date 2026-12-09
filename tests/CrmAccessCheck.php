<?php

/**
 * php tests/CrmAccessCheck.php
 *
 * Liste d'adresses autorisées pour crm/* et journal des appels, sans la clé.
 */
declare(strict_types=1);

$GLOBALS['options'] = [];
function get_option(string $k, $d = false) { return $GLOBALS['options'][$k] ?? $d; }
function update_option(string $k, $v, $a = null): bool { $GLOBALS['options'][$k] = $v; return true; }
function sanitize_text_field($v): string { return trim((string) $v); }
function apply_filters(string $hook, $value) { return $value; }

final class WP_Error
{
    public function __construct(public string $code = '', public string $message = '', public array $data = [])
    {
    }
}
final class WP_REST_Request
{
    public function __construct(private array $headers = [], private string $route = '/akyos-updates/v1/crm/site-status')
    {
    }
    public function get_header(string $name): ?string { return $this->headers[strtolower($name)] ?? null; }
    public function get_route(): string { return $this->route; }
    public function get_method(): string { return 'GET'; }
}
final class FakeResponse
{
    public function __construct(private int $status)
    {
    }
    public function get_status(): int { return $this->status; }
}

foreach (['CrmApiAuthService', 'LinkSettingsService', 'AccessLogService'] as $class) {
    require dirname(__DIR__) . '/src/Service/' . $class . '.php';
}

use AkyosUpdates\Service\AccessLogService as Log;
use AkyosUpdates\Service\CrmApiAuthService as Auth;

function assert_true(bool $ok, string $msg): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$msg}\n");
        exit(1);
    }
}

$key = 'AbCdEfGhIjKlMnOpQrStUvWxYz0123456789AbCdEfGhIjKl';
$GLOBALS['options']['akyos_updates_link'] = ['api_key' => $key];
$request = new WP_REST_Request(['x-akyos-api-key' => $key]);

// Pas de liste : la clé suffit, comme avant.
assert_true(Auth::ipAllowed('198.51.100.7', []), 'liste vide : aucune restriction');
$_SERVER['REMOTE_ADDR'] = '198.51.100.7';
assert_true(true === Auth::validate($request), 'bonne clé acceptée sans liste');

// Liste posée : la bonne clé venue d'ailleurs est refusée, avant même d'être comparée.
define('AKYOS_UPDATES_MAW_IPS', '203.0.113.10, 2001:db8::1');
assert_true(['203.0.113.10', '2001:db8::1'] === Auth::allowedIps(), 'constante lue');
$refused = Auth::validate($request);
assert_true($refused instanceof WP_Error && 'akyos_updates_forbidden_ip' === $refused->code && 403 === $refused->data['status'], 'adresse étrangère : 403');
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
assert_true(true === Auth::validate($request), 'adresse de la liste acceptée');
assert_true(Auth::ipAllowed('2001:0db8:0:0:0:0:0:1', Auth::allowedIps()), 'IPv6 comparée sous sa forme normale');
assert_true(!Auth::ipAllowed('', Auth::allowedIps()) && !Auth::ipAllowed('203.0.113.100', Auth::allowedIps()), 'adresse vide ou voisine refusée');
$bad = Auth::validate(new WP_REST_Request(['x-akyos-api-key' => 'mauvaise']));
assert_true($bad instanceof WP_Error && 'akyos_updates_unauthorized' === $bad->code, 'mauvaise clé toujours 401');

// Journal : route, adresse, code ; les refus ne sont pas gardés en base ; jamais la clé.
$errorLog = tempnam(sys_get_temp_dir(), 'akyos');
ini_set('error_log', $errorLog);
Log::logCrmCall(new FakeResponse(200), null, $request);
Log::logCrmCall(new FakeResponse(401), null, $request);
Log::logCrmCall(new FakeResponse(200), null, new WP_REST_Request([], '/wp/v2/posts'));
$kept = $GLOBALS['options'][Log::OPTION_KEY];
assert_true(1 === count($kept), 'un seul appel gardé : le 401 et la route étrangère n\'y sont pas');
assert_true('GET /akyos-updates/v1/crm/site-status' === $kept[0]['event'] && '203.0.113.10' === $kept[0]['ip'] && '200' === $kept[0]['result'], 'route, adresse et code');
$written = (string) file_get_contents($errorLog);
unlink($errorLog);
assert_true(2 === substr_count($written, '[akyos-updates]') && str_contains($written, '| 401'), 'les deux appels crm, refus compris, dans le journal PHP');
assert_true(!str_contains($written . json_encode($kept), $key), 'la clé n\'est écrite nulle part');

echo "OK\n";
