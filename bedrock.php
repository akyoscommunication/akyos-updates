<?php
// Aides de bedrock.sh, sans WordPress chargé : php bedrock.php <mode> … Aucune valeur secrète n'est affichée.
// Repris des scripts d'une migration réelle (12/2026). Contrôle local : sh check.sh
$mode = $argv[1] ?? '';
$lit = static fn (string $f): string => is_file($f) ? (string) file_get_contents($f) : '';
$json = static fn (array $j): string => json_encode($j, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";

// env <wp-config.php> <.env> <adresse du site> : .env de production tiré du wp-config.php classique (même base, mêmes salts)
if ($mode === 'env') {
    [$conf, $dest, $home] = [$argv[2], $argv[3], rtrim($argv[4], '/')];
    $c = $lit($conf);
    $v = [];
    foreach (['DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_HOST', 'DB_CHARSET', 'AUTH_KEY', 'SECURE_AUTH_KEY', 'LOGGED_IN_KEY', 'NONCE_KEY', 'AUTH_SALT', 'SECURE_AUTH_SALT', 'LOGGED_IN_SALT', 'NONCE_SALT'] as $k) {
        if (preg_match('/^\s*define\(\s*[\'"]' . $k . '[\'"]\s*,\s*(\'((?:[^\'\\\\]|\\\\.)*)\'|"((?:[^"\\\\]|\\\\.)*)")\s*\)/m', $c, $m)) {
            $v[$k] = stripslashes($m[2] !== '' ? $m[2] : ($m[3] ?? ''));
        } elseif ($k !== 'DB_CHARSET') {
            echo "MANQUE $k\n";
        }
    }
    $v['DB_PREFIX'] = preg_match('/^\s*\$table_prefix\s*=\s*[\'"]([^\'"]+)[\'"]/m', $c, $m) ? $m[1] : 'wp_';
    $v += ['WP_ENV' => 'production', 'WP_HOME' => $home, 'WP_SITEURL' => "$home/wp"];   // adresses absolues : pas d'interpolation
    $q = static fn (string $s): string => strpbrk($s, "'\\") === false ? "'$s'" : '"' . addcslashes($s, "\\\"\$") . '"';
    $env = '';
    foreach ($v as $k => $x) { $env .= "$k=" . $q($x) . "\n"; }
    umask(077);
    file_put_contents($dest, $env);
    chmod($dest, 0600);
    echo '.env : ' . count($v) . " clés, préfixe {$v['DB_PREFIX']}, " . substr_count($env, '="') . " entre guillemets doubles\n";
    return;
}

// squelette <dépôt> <classique> <plugins.tsv> <PHP x.y> <nom> : adapte le Bedrock tout juste créé au site
if ($mode === 'squelette') {
    [$R, $H, $tsv, $php, $nom] = [$argv[2], $argv[3], $argv[4], $argv[5], $argv[6]];
    $j = json_decode($lit("$R/composer.json"), true) ?: exit("ARRÊT : composer.json de Bedrock illisible\n");
    $old = json_decode($lit("$H/composer.json"), true) ?: [];
    $j['name'] = "akyos-wp/$nom";
    $j['description'] = "$nom — WordPress Bedrock";
    foreach (array_keys($j['require']) as $k) {
        if (preg_match('#^(wp-theme|wpackagist-theme)/twenty#', $k)) { unset($j['require'][$k]); }   // jamais de thème Twenty*
    }
    if (preg_match('/\$wp_version\s*=\s*\'([^\']+)\'/', $lit("$H/wp-includes/version.php"), $m)) { $j['require']['roots/wordpress'] = $m[1]; }
    $depots = array_column($j['repositories'] ?? [], 'url');
    $depot = static function (array $r) use (&$j, &$depots): void {
        if (!in_array($r['url'] ?? '', $depots, true)) { $j['repositories'][] = $r; $depots[] = $r['url'] ?? ''; }
    };
    $repris = [];   // dossiers d'extension déjà fournis par le composer.json du classique
    foreach (array_values($old['repositories'] ?? []) as $r) { if (is_array($r)) { $depot($r); } }
    foreach ($old['require'] ?? [] as $k => $ver) {
        if (in_array($k, ['php', 'composer/installers'], true) || str_starts_with($k, 'roots/') || str_contains($k, 'aky-gdpr')) { continue; }
        $j['require'][$k] = $ver;
        $repris[] = basename($k);
    }
    $pile = ['wpmudev-updates' => 'wpmu-dev-dashboard', 'wpmu-dev-dashboard' => 'wpmu-dev-dashboard', 'wp-defender' => 'wp-defender', 'wp-hummingbird' => 'wp-hummingbird', 'wp-smush-pro' => 'wp-smush-pro'];
    $locales = $composer = $ecartes = [];
    $hb = false;
    foreach (array_filter(explode("\n", $lit($tsv))) as $l) {
        [$slug, $ver, $wporg] = explode("\t", $l) + ['', '', '0'];
        $hb = $hb || $slug === 'wp-hummingbird';
        if ($slug === 'aky-gdpr') { $ecartes[] = $slug; continue; }   // le bandeau passe par akyos-updates
        if (in_array($slug, $repris, true) || in_array($pile[$slug] ?? '', $repris, true)) { continue; }
        if (isset($pile[$slug])) {
            $depot(['type' => 'composer', 'url' => 'https://premium.wpmudev.org/']);
            $j['require']['wpmudev/' . $pile[$slug]] = '*';
        } elseif ($slug === 'akyos-updates') {
            $depot(['type' => 'vcs', 'url' => 'https://github.com/akyoscommunication/akyos-updates.git']);
            $j['require']['akyos/akyos-updates'] = 'dev-master';
        } elseif ($wporg === '1') {
            $j['require']["wp-plugin/$slug"] = preg_match('/^\d+(\.\d+){1,2}$/', $ver) ? "^$ver" : '*';
        } else {
            $locales[] = $slug;
            continue;
        }
        $composer[] = $slug;
    }
    file_put_contents("$R/composer.json", $json($j));
    file_put_contents(dirname($tsv) . '/locales.txt', implode("\n", $locales) . ($locales ? "\n" : ''));

    $a = $lit("$R/config/application.php");
    $apres = "Config::apply();\n\n// Constantes propres au serveur, hors dépôt\nif (file_exists(\$root_dir . '/config/local.php')) {\n    require_once \$root_dir . '/config/local.php';\n}";
    if ($hb) { $apres = "// Hummingbird écrit lui-même define('WP_CACHE', true) dans web/wp-config.php\ndefined('WP_CACHE') || Config::define('WP_CACHE', true);\n\n" . $apres; }
    $n = 0;
    if (!str_contains($a, 'config/local.php')) { $a = str_replace('Config::apply();', $apres, $a, $n); file_put_contents("$R/config/application.php", $a); }
    if ($hb && !str_contains($w = $lit("$R/web/wp-config.php"), 'WP_CACHE')) {   // sinon Hummingbird modifie ce fichier suivi et le déploiement Git se bloque
        file_put_contents("$R/web/wp-config.php", str_replace("require_once dirname(__DIR__) . '/vendor/autoload.php';", "define('WP_CACHE', true); // Added by Hummingbird\nrequire_once dirname(__DIR__) . '/vendor/autoload.php';", $w));
    }

    $ig = "\n# Extensions hors Composer (premium, sur mesure) : versionnées\n";
    foreach ($locales as $s) { $ig .= "!web/app/plugins/$s/\n!web/app/plugins/$s/**\n"; }
    $ig .= "\n# Serveur\n/config/local.php\nweb/.wp-toolkit-ignore\nweb/wp-content\nweb/app/languages/\nweb/app/advanced-cache.php\nweb/app/object-cache.php\nweb/app/maintenance.php\nweb/app/maintenance/\nweb/app/wphb-cache/\nweb/app/wphb-logs/\nweb/app/smush-webp/\nweb/app/smush-avif/\nweb/app/akyos-backups/\nweb/app/upgrade-temp-backup/\nweb/app/wp-defender-secrets.php\nweb/app/.defender-security-quarantine/\nweb/app/mu-plugins/wp-toolkit.php\n.DS_Store\n.idea\n.vscode\n.migrate-stash/\n";
    if (!str_contains($lit("$R/.gitignore"), '/config/local.php')) { file_put_contents("$R/.gitignore", $ig, FILE_APPEND); }
    if (in_array('https://premium.wpmudev.org/', $depots, true)) {
        file_put_contents("$R/auth.json.example", $json(['http-basic' => ['wpmudev.com' => ['username' => '', 'password' => '']]]));
    }

    // Docker du local : FrankenPHP + MySQL + phpMyAdmin (règle du skill), PHP du serveur qui génère le verrou
    @mkdir("$R/docker");
    file_put_contents("$R/Dockerfile", "FROM dunglas/frankenphp:1-php$php\n\nRUN install-php-extensions \\\n    bcmath exif gd intl mysqli pdo_mysql zip opcache\n\nCOPY --from=composer:2 /usr/bin/composer /usr/bin/composer\n\nWORKDIR /app\n\nCOPY docker/Caddyfile /etc/caddy/Caddyfile\nCOPY docker/entrypoint.sh /usr/local/bin/entrypoint.sh\nRUN chmod +x /usr/local/bin/entrypoint.sh\n\nENTRYPOINT [\"entrypoint.sh\"]\nCMD [\"frankenphp\", \"run\", \"--config\", \"/etc/caddy/Caddyfile\"]\n");
    file_put_contents("$R/docker/Caddyfile", "{\n\tfrankenphp\n\torder php_server before file_server\n}\n\n{\$SERVER_NAME:localhost} {\n\troot * /app/web\n\tencode zstd gzip\n\tphp_server\n}\n");
    file_put_contents("$R/docker/entrypoint.sh", "#!/bin/bash\nset -euo pipefail\ncd /app\nif [ -f composer.json ]; then\n  composer install --no-interaction --prefer-dist --optimize-autoloader --no-dev\nfi\nchmod -R ug+rwX web/app/uploads web/app/cache 2>/dev/null || true\nexec \"\$@\"\n");
    chmod("$R/docker/entrypoint.sh", 0755);
    file_put_contents("$R/docker-compose.yml", <<<'YML'
services:
  app:
    build: .
    ports:
      - "127.0.0.1:8080:80"
    volumes:
      - .:/app
      - caddy_data:/data
      - caddy_config:/config
    env_file:
      - .env
    environment:
      SERVER_NAME: ":80"
      DB_HOST: db
      DB_NAME: wordpress
      DB_USER: wordpress
      DB_PASSWORD: wordpress
      WP_HOME: http://localhost:8080
      WP_SITEURL: http://localhost:8080/wp
      WP_ENV: development
    depends_on:
      db:
        condition: service_healthy
    tty: true

  db:
    image: mysql:8.0
    environment:
      MYSQL_DATABASE: wordpress
      MYSQL_USER: wordpress
      MYSQL_PASSWORD: wordpress
      MYSQL_ROOT_PASSWORD: root
    volumes:
      - db_data:/var/lib/mysql
    healthcheck:
      test: ["CMD", "mysqladmin", "ping", "-h", "127.0.0.1", "-uroot", "-proot"]
      interval: 5s
      timeout: 5s
      retries: 20

  phpmyadmin:
    image: phpmyadmin:5
    ports:
      - "127.0.0.1:8081:80"
    environment:
      PMA_HOST: db
      PMA_USER: root
      PMA_PASSWORD: root
    depends_on:
      db:
        condition: service_healthy

volumes:
  db_data:
  caddy_data:
  caddy_config:

YML);
    echo 'COMPOSER : ' . implode(' ', array_keys($j['require'])) . "\n";
    echo 'VERSIONNÉES (hors Composer) : ' . (implode(' ', $locales) ?: 'aucune') . "\n";
    if ($ecartes) { echo 'ÉCARTÉES : ' . implode(' ', $ecartes) . "\n"; }
    echo "config/application.php : local.php " . ($n ? 'ajouté' : 'déjà là ou ancre absente (à vérifier)') . ($hb ? ', WP_CACHE' : '') . "\n";
    return;
}

// essai <racine bedrock> <uri> <hôte> <dossier de sortie> : rend une vraie page hors serveur web, une ligne sur la sortie d'erreur
if ($mode === 'essai') {
    [$root, $uri, $host, $out] = [$argv[2], $argv[3], $argv[4], $argv[5]];
    $qs = (string) parse_url($uri, PHP_URL_QUERY);
    $_SERVER = array_merge($_SERVER, ['HTTP_HOST' => $host, 'SERVER_NAME' => $host, 'REQUEST_URI' => $uri, 'HTTPS' => 'on', 'SERVER_PORT' => '443', 'REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_USER_AGENT' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/130 Safari/537.36', 'SERVER_PROTOCOL' => 'HTTP/1.1', 'SCRIPT_NAME' => '/index.php', 'PHP_SELF' => '/index.php', 'SCRIPT_FILENAME' => "$root/web/index.php", 'DOCUMENT_ROOT' => "$root/web", 'QUERY_STRING' => $qs, 'HTTP_ACCEPT' => 'text/html']);
    parse_str($qs, $_GET);
    ob_start();
    register_shutdown_function(static function () use ($root, $uri, $host, $out): void {
        while (ob_get_level() > 1) { ob_end_flush(); }
        $h = (string) ob_get_clean();
        file_put_contents("$out/essai-" . md5($uri) . '.html', $h);
        preg_match('/<title>\s*(.*?)\s*<\/title>/s', $h, $t);
        preg_match_all('/(?:href|src)=[\'"](?:https?:\/\/' . preg_quote($host, '/') . ')?(\/(?:app|wp|wp-content)\/[^\'"?#]+)/', $h, $m);
        $ko = [];
        foreach (array_unique($m[1]) as $p) {
            if (!file_exists("$root/web" . preg_replace('#^/wp-content/#', '/app/', $p))) { $ko[] = $p; }
        }
        fwrite(STDERR, sprintf("BEDROCK %s code=%s taille=%d h1h2=%d css=%d fatal=%d titre=%s | fichiers absents=%d %s\n", $uri, http_response_code() ?: 200, strlen($h), preg_match_all('/<h[12]/', $h), preg_match_all('/rel=[\'"]stylesheet/', $h), preg_match_all('/fatal error|erreur critique|Warning<\/b>/i', $h), substr(trim($t[1] ?? '?'), 0, 60), count($ko), implode(' ', array_slice($ko, 0, 6))));
    });
    chdir("$root/web");
    require "$root/web/index.php";
    return;
}

echo "Modes : env | squelette | essai\n";
exit(1);
