<?php

/**
 * Suppression du plugin depuis l'écran Extensions : la clé du site, le journal d'accès, les transients et les
 * sauvegardes ne restent pas derrière lui. Les réglages RGPD et d'affichage sont gardés : une réinstallation
 * les retrouve.
 *
 * ponytail: site courant seulement (pas de boucle multisite), transients en base seulement (avec un cache objet
 * persistant ils expirent d'eux-mêmes). Sur Bedrock, Composer retire le plugin sans passer par ici.
 */
if (!defined('WP_UNINSTALL_PLUGIN')) {
    exit;
}

global $wpdb;

delete_option('akyos_updates_link');
delete_option('akyos_updates_access_log');

// Transients du plugin (akyos_updates_*, akyos_maw_login_*) et leurs minuteurs.
foreach (['_transient_', '_transient_timeout_', '_site_transient_', '_site_transient_timeout_'] as $prefix) {
    $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like($prefix . 'akyos_') . '%'));
}

// Sauvegardes : dans wp-content, et à la racine du projet sur Bedrock (au-dessus de web/).
$bedrock = dirname(rtrim(ABSPATH, '/\\'), 2);
foreach ([WP_CONTENT_DIR, @is_file($bedrock . '/config/application.php') ? $bedrock : null] as $parent) {
    $dir = $parent . '/akyos-backups';
    if (null === $parent || !@is_dir($dir)) {
        continue;
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) {
        $file->isDir() && !$file->isLink() ? rmdir($file->getPathname()) : unlink($file->getPathname());
    }
    rmdir($dir);
}
