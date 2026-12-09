<?php
// Anti-robot : pour chaque extension qui en porte un, la clé de site (début seulement) et la validité de la clé secrète.
// La clé secrète n'est jamais affichée : elle est seulement envoyée à l'éditeur du service, comme à chaque envoi de formulaire.
$paires = [];
$cf7 = (array) (get_option('wpcf7')['recaptcha'] ?? []);
foreach ($cf7 as $k => $s) { $paires[] = ['Contact Form 7', $k, $s, 'recaptcha']; }
foreach (['forminator_captcha' => 'recaptcha', 'forminator_v2_invisible_captcha' => 'recaptcha', 'forminator_v3_captcha' => 'recaptcha', 'forminator_hcaptcha' => 'hcaptcha', 'forminator_turnstile' => 'turnstile'] as $o => $t) {
    $k = (string) get_option($o . '_key', ''); $s = (string) get_option($o . '_secret', '');
    if ($k !== '' || $s !== '') { $paires[] = ['Forminator (' . $o . ')', $k, $s, $t]; }
}
$classe = class_exists('\WP_Defender\Model\Setting\Captcha') ? '\WP_Defender\Model\Setting\Captcha' : (class_exists('\WP_Defender\Model\Setting\Recaptcha') ? '\WP_Defender\Model\Setting\Recaptcha' : '');
if (function_exists('wd_di') && $classe !== '') {   // Defender 6 : Captcha ; avant : Recaptcha
    $d = wd_di()->get($classe);
    $type = (string) ($d->active_type ?? '');
    $data = (array) ($d->{'data_' . $type} ?? []);
    echo 'Defender : ' . (empty($d->enabled) ? 'anti-robot inactif' : 'anti-robot actif (' . ($d->provider ?? 'recaptcha') . ' ' . $type . ') sur ' . implode(',', (array) ($d->locations ?? []))) . "\n";
    if (!empty($data['key']) || !empty($data['secret'])) { $paires[] = ['Defender (' . $type . ')', (string) ($data['key'] ?? ''), (string) ($data['secret'] ?? ''), 'recaptcha']; }
}
if (function_exists('UM')) {
    foreach ([['g_recaptcha_sitekey', 'g_recaptcha_secretkey'], ['g_reCAPTCHA_site_key', 'g_reCAPTCHA_secret_key']] as $c) {
        $k = (string) UM()->options()->get($c[0]); $s = (string) UM()->options()->get($c[1]);
        if ($k !== '' || $s !== '') { $paires[] = ['Ultimate Member', $k, $s, 'recaptcha']; }
    }
}
$wf = (array) get_option('wpforms_settings', []);
if (!empty($wf['recaptcha-site-key']) || !empty($wf['recaptcha-secret-key'])) { $paires[] = ['WPForms', (string) ($wf['recaptcha-site-key'] ?? ''), (string) ($wf['recaptcha-secret-key'] ?? ''), 'recaptcha']; }
$adresses = ['recaptcha' => 'https://www.google.com/recaptcha/api/siteverify', 'hcaptcha' => 'https://api.hcaptcha.com/siteverify', 'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify'];
if (!$paires) { echo "AUCUNE CLE anti-robot enregistrée sur ce site\n"; }
foreach ($paires as [$source, $cle, $secret, $type]) {
    $verdict = 'vide';
    if ($secret !== '') {
        $r = wp_remote_post($adresses[$type], ['timeout' => 15, 'body' => ['secret' => $secret, 'response' => 'controle']]);
        $codes = is_wp_error($r) ? ['injoignable'] : (array) (json_decode(wp_remote_retrieve_body($r), true)['error-codes'] ?? []);
        $verdict = in_array('invalid-input-secret', $codes, true) ? 'INVALIDE' : (in_array('injoignable', $codes, true) ? 'non vérifiée (service injoignable)' : 'valide');
    }
    echo 'CLE ' . $source . ' | site : ' . ($cle !== '' ? substr($cle, 0, 8) . '…' : 'vide') . ' | secrète : ' . $verdict . "\n";
}
