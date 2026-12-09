<?php
// Aides de maj.sh qui ont besoin de WordPress : wp eval-file outils.php <mode>. Sortie courte, aucun secret affiché.
global $wpdb;
$args = $args ?? array_slice($argv ?? [], 1);
$mode = $args[0] ?? '';
// Vocabulaire de spam, en mots entiers : « spécialisé », « commercialiser » et « socialiste » contiennent « cialis ».
$spam = '/(?<!\p{L})(viagra|cialis|casino|porn\p{L}*|payday loan)(?!\p{L})|バイアグラ|カジノ/iu';
// Sortie de « akyos-updates analyze --format=json » en lignes courtes. Le JSON tient sur une ligne, parfois entre des avertissements PHP.
function analyse_lignes(string $brut): array
{
    $bruit = '/^(PHP )?(Warning|Notice|Deprecated)\b.* on line \d+$/';
    foreach (explode("\n", str_replace("\r", "\n", $brut)) as $l) {
        $j = ($l[0] ?? '') === '{' ? json_decode($l, true) : null;
        if (!isset($j['summary'])) { continue; }
        $o = [];
        foreach ($j['categories'] ?? [] as $n => $c) { $o[] = sprintf('%-13s ok %d / warn %d / fail %d', $n, $c['ok'] ?? 0, $c['warn'] ?? 0, $c['fail'] ?? 0); }
        foreach ($j['issues'] ?? [] as $i) { $o[] = strtoupper($i['status'] ?? '') . ' ' . ($i['categorie'] ?? '') . ' ' . ($i['id'] ?? '') . ' : ' . ($i['titre'] ?? '') . (($i['action'] ?? '') !== '' ? ' [fix : ' . $i['action'] . ']' : ''); }
        $t = $j['summary'];
        $o[] = sprintf('Total %d : ok %d / warn %d / fail %d', $t['total'] ?? 0, $t['ok'] ?? 0, $t['warn'] ?? 0, $t['fail'] ?? 0);
        return $o;
    }
    // pas de JSON (commande absente, erreur, version sans --format) : le texte, sans les avertissements PHP
    $o = array_values(array_filter(explode("\n", str_replace("\r", "\n", $brut)), fn ($l) => trim($l) !== '' && !preg_match($bruit, $l)));
    return array_merge(['KO analyse sans JSON lisible :'], array_slice($o, -30));
}
if ($mode === 'analyse') {   // sans WordPress : php outils.php analyse <fichier>
    echo implode("\n", analyse_lignes((string) file_get_contents($args[1]))), "\n";
    return;
}
if ($mode === 'autotest') {   // sans WordPress : php outils.php autotest (lancé par check.sh)
    $a = analyse_lignes("PHP Warning:  foreach() argument must be of type array|object, null given in /t/vc.php on line 2822\nWarning: x in /t/vc.php on line 3\n" . json_encode(['summary' => ['total' => 42, 'ok' => 36, 'warn' => 5, 'fail' => 1], 'categories' => ['seo' => ['ok' => 4, 'warn' => 1, 'fail' => 0, 'total' => 5]], 'issues' => [['status' => 'fail', 'categorie' => 'seo', 'id' => 'seo.blog_public', 'titre' => 'Indexation coupée', 'action' => 'enable_indexing']]]) . "\nWarning: y in /t/vc.php on line 9\n");
    if ($a !== ['seo           ok 4 / warn 1 / fail 0', 'FAIL seo seo.blog_public : Indexation coupée [fix : enable_indexing]', 'Total 42 : ok 36 / warn 5 / fail 1']) { echo "RATÉ analyse : ", implode(' | ', $a), "\n"; exit(1); }
    if (analyse_lignes("Warning: x in /t/vc.php on line 3\nError: commande inconnue\n") !== ['KO analyse sans JSON lisible :', 'Error: commande inconnue']) { echo "RATÉ analyse sans JSON\n"; exit(1); }
    foreach (['Paysagiste spécialisé' => 0, 'commercialiser, socialiste' => 0, 'Buy CIALIS online' => 1, 'best casino' => 1, 'porno' => 1, 'オンラインカジノ' => 1] as $t => $v) {
        if (preg_match($spam, $t) !== $v) { echo "RATÉ spam : $t\n"; exit(1); }
    }
    echo "ok\n";
    return;
}

if ($mode === 'piratage') {   // lecture seule ; une ligne qui commence par « ! » est un signe à lire
    echo 'siteurl ' . get_option('siteurl') . ' | home ' . get_option('home') . "\n";
    echo "ADMINISTRATEURS (identifiant, e-mail, création) :\n";
    foreach (get_users(['role' => 'administrator', 'orderby' => 'registered']) as $u) {
        echo '  ' . $u->user_login . ' | ' . $u->user_email . ' | ' . substr($u->user_registered, 0, 10) . "\n";
    }
    $o = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '\_transient%' AND option_name NOT LIKE '\_site\_transient%' AND (option_value LIKE '%eval(%base64_decode%' OR option_value LIKE '%<script%src=%http%' OR option_value LIKE '%display:none%<a %href%') LIMIT 15");
    if ($o) { echo '!Options qui portent un script, un lien caché ou du code (à lire : les réglages de traceurs en font partie) : ' . implode(', ', $o) . "\n"; }
    $like = implode(' OR ', array_map(static fn ($m) => "post_title LIKE '%$m%' OR post_content LIKE '%$m%'", ['viagra', 'cialis', 'casino', 'porn', 'payday loan', 'バイアグラ', 'カジノ']));
    $ids = [];
    foreach ($wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND ($like)") as $id) {   // LIKE trie, le mot entier se juge en PHP
        if (preg_match($spam, (string) $wpdb->get_var("SELECT CONCAT(post_title, ' ', post_content) FROM {$wpdb->posts} WHERE ID = " . (int) $id))) { $ids[] = $id; }
    }
    if ($ids) { echo '!Contenus publiés au vocabulaire de spam : ' . count($ids) . ' (ID : ' . implode(',', array_slice($ids, 0, 10)) . ")\n"; }
    $n = (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_status = 'publish' AND (post_content LIKE '%<script%src=%' OR post_content LIKE '%display:none%<a %')");
    if ($n) { echo "!Contenus publiés avec un script externe ou un lien caché : $n (ID : " . implode(',', $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE post_status = 'publish' AND (post_content LIKE '%<script%src=%' OR post_content LIKE '%display:none%<a %') LIMIT 10")) . ")\n"; }
    $hooks = [];
    foreach ((array) get_option('cron') as $ev) { foreach (array_keys((array) $ev) as $h) { $hooks[$h] = 1; } }
    $connus = '/^(wp_|wphb|wdev|wpmudev|wp-smush|smush|wd_|defender|wpdef|firewall|action_scheduler|akyos|delete_expired|recovery_mode|woocommerce|wc_|elementor|wpseo|smartcrawl|wds_|forminator|branda|ub_|acf_|rocket|um_|wpcf7|do_pings|publish_future|importer_|update_network|jetpack|puc_|check_plugin|shipper|snapshot|hustle|beehive|polylang|pll_|wpml|redirection|rank_math|updraft|mailpoet|gform|nf_|monsterinsights|googlesitekit|litespeed|w3tc|autoptimize|imagify|ewww|shortpixel|akismet|wordfence|rsssl|tribe|give_|edd_|learndash|bp_|bbp_|et_|fusion|avada|rs-|revslider|vc_|wpb_|kirki|astra|generate_|oceanwp|ninja|formidable|frm_|wpforms|mc4wp|sib_|newsletter|cmplz|cookie|complianz|borlabs|iubenda|aioseo|seopress|the_seo|yoast|duplicator|ai1wm|backwpup|wpvivid|itsec|limit_login|wsal|simple_history|wp_mail|post_smtp|fluent|wpdm|tablepress|ml-slider|envira|nextgen|mec_|em_|amelia|bookly|latepoint)/i';
    $inconnus = array_values(array_filter(array_keys($hooks), static fn ($h) => !preg_match($connus, (string) $h)));
    echo 'Tâches cron hors extensions connues (' . count($inconnus) . ') : ' . implode(', ', array_slice($inconnus, 0, 20)) . "\n";
}

if ($mode === 'connexion') {   // pages de connexion ou de compte : par l'adresse, le gabarit ou le contenu
    $besoin = '/login|connexion|reset|account|checkout|mon-compte|mot-de-passe|inscription|register|panier|commande/i';
    foreach (get_pages(['number' => 2000]) as $p) {
        if (preg_match($besoin, get_page_template_slug($p->ID) . ' ' . $p->post_name) || preg_match('/\[(ultimatemember|woocommerce_my_account|woocommerce_checkout|woocommerce_cart|wp_login_form|theme-my-login)/', $p->post_content)) {
            echo get_permalink($p->ID) . "\n";
        }
    }
}

if ($mode === 'archives') {   // ce que le plan du site ne liste pas
    foreach (get_post_types(['public' => true], 'objects') as $t) {
        if ($t->has_archive && ($l = get_post_type_archive_link($t->name))) {
            echo $l . "\n";
            if (function_exists('pll_languages_list') && function_exists('pll_home_url')) {
                foreach (pll_languages_list() as $lang) { echo str_replace(untrailingslashit(pll_home_url(pll_default_language())), untrailingslashit(pll_home_url($lang)), $l) . "\n"; }
            }
        }
    }
    echo home_url('/?s=test') . "\n";
    $a = get_users(['has_published_posts' => true, 'number' => 1]);
    if ($a) { echo get_author_posts_url($a[0]->ID) . "\n"; }
}

if ($mode === 'traceurs') {   // scripts collés dans les options, iframes dans les contenus
    $r = 'googletagmanager|google-analytics|GTM-[A-Z0-9]{4}|fbq\\\\(|connect\\\\.facebook\\\\.net|hotjar|clarity\\\\.ms|snap\\\\.licdn|matomo|piwik|plausible|calendly|typeform|hs-scripts|crisp\\\\.chat|tawk\\\\.to';
    $o = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name NOT LIKE '%transient%' AND option_name NOT LIKE 'akyos\_updates%' AND option_value REGEXP '$r' LIMIT 20");
    echo 'Options : ' . ($o ? implode(', ', $o) : 'aucune') . "\n";
    $i = "post_status = 'publish' AND post_content REGEXP '<iframe[^>]+(youtube|youtu\\\\.be|vimeo|google\\\\.com/maps|calendly|typeform)|\\\\[vc_video'";
    echo 'Contenus publiés avec une iframe ou une vidéo tierce : ' . (int) $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->posts} WHERE $i") . ' (ID : ' . implode(',', $wpdb->get_col("SELECT ID FROM {$wpdb->posts} WHERE $i LIMIT 15")) . ")\n";
    $s = class_exists('\AkyosUpdates\Service\RgpdSettingsService') ? (new \AkyosUpdates\Service\RgpdSettingsService())->get() : null;
    echo 'Module RGPD (tac_tags) : ' . ($s === null ? 'akyos-updates absent' : (implode(', ', array_column((array) ($s['tac_tags'] ?? []), 'id')) ?: 'vide')) . "\n";
}

if ($mode === 'antibot') {   // IPM = adresse de MAW donnée par le DNS ; ECRIRE=1 seulement si le journal la montre refusée
    $ip = (string) getenv('IPM');
    if (!filter_var($ip, FILTER_VALIDATE_IP)) { echo "ARRÊT : adresse invalide\n"; return; }
    $table = $wpdb->base_prefix . 'defender_antibot';
    $dans = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $table)) ? (int) $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE ip = %s", $ip)) : 0;
    if (!function_exists('wd_di')) { echo "liste mondiale AntiBot : " . ($dans ? 'oui' : 'non') . " | Defender inactif : ne rien ajouter\n"; return; }
    $s = wd_di()->get(\WP_Defender\Model\Setting\Blacklist_Lockout::class);
    $blanche = in_array($ip, (array) $s->get_list('allowlist'), true);
    if (!$blanche && getenv('ECRIRE') === '1') {
        $s->add_to_list($ip, 'allowlist');
        $blanche = in_array($ip, (array) wd_di()->get(\WP_Defender\Model\Setting\Blacklist_Lockout::class)->get_list('allowlist'), true);
        echo $blanche ? "AJOUTÉE : adresse de MAW mise en liste blanche de Defender (à écrire dans le compte rendu de l'équipe)\n" : "ÉCHEC de l'ajout en liste blanche\n";
    }
    echo 'liste mondiale AntiBot : ' . ($dans ? 'oui' : 'non') . ' | liste blanche de Defender : ' . ($blanche ? 'oui' : 'non') . "\n";
}

if ($mode === 'smush') {
    if (class_exists('\Smush\Core\Stats\Global_Stats')) {
        $g = \Smush\Core\Stats\Global_Stats::get();
        echo 'Images : ' . (int) $g->get_remaining_count() . ' à compresser sur ' . (int) $g->get_total_optimizable_items_count() . "\n";
    } else {
        echo "Images : Smush Pro absent ou inactif\n";
    }
}
