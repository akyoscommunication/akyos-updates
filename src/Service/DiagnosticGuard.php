<?php

namespace AkyosUpdates\Service;

/**
 * Garde-fous du diagnostic distant (crm/query, crm/file) : ce qui est refusé, ce qui est masqué.
 * Sans dépendance à WordPress, pour être rejoué seul (tests/DiagnosticGuardCheck.php).
 *
 * ponytail: filtre par expressions régulières, pas un analyseur SQL. Une valeur découpée ou transformée
 * (SUBSTRING, HEX, ASCII…) d'une ligne lue sans la nommer passe encore : la vraie barrière serait un
 * utilisateur MySQL à droits restreints ou la clé du site chiffrée au repos.
 */
final class DiagnosticGuard
{
    public const MASK = '•••';

    /** Colonne, option ou méta dont la valeur est masquée. */
    private const SENSITIVE_NAME = '/pass|secret|token|salt|api[_-]?key|private|license|activation_key|akyos_updates_link/i';

    /** Ce qu'une requête ne peut pas nommer : la valeur sortirait sous un alias ou par morceaux. */
    private const FORBIDDEN_NAME = '/user_pass|user_activation_key|session_tokens|akyos_updates_link/i';

    /** Empreinte de mot de passe WordPress (phpass, bcrypt, argon2, hachage rapide de la 6.8). */
    private const PASSWORD_HASH = '/\$(P|H|2[axy]|wp|argon2\w*|generic)\$/';

    /** Fichiers porteurs de secrets : jamais lus. */
    private const DENIED_FILES = ['auth.json', '.htpasswd', '.npmrc', '.netrc', '.my.cnf', '.pgpass', 'wp-defender-secrets.php', 'wp-salt.php', 'id_rsa', 'id_dsa', 'id_ed25519', 'id_ecdsa'];
    /** .env*, clés et certificats, export SQL (même renommé .sql.zip), archives et copies de sauvegarde. */
    private const DENIED_NAME = '/^\.env|\.(pem|key|p12|pfx|kdbx)$|\.sql(\.|$)|\.(zip|gz|tgz|tar|bz2|xz|7z|rar|bak|old|orig|save|swp|dump)$|~$/';
    private const DENIED_PATH = '#(^|/)(\.git|\.ssh|\.aws)(/|$)|(^|/)config/local\.php$#';

    /** Motif du refus, null si la requête peut partir. */
    public static function sqlRefusal(string $sql): ?string
    {
        if (!preg_match('/^(SELECT|SHOW|DESCRIBE|DESC|EXPLAIN)\s/i', $sql) || str_contains($sql, ';')) {
            return 'Requête refusée : une seule instruction SELECT, SHOW, DESCRIBE ou EXPLAIN.';
        }
        if (preg_match('~/\*|\*/|--|#~', $sql)) {
            return 'Requête refusée : pas de commentaire SQL (/* */, -- ou #).';
        }
        if (preg_match('/\b(INTO|LOAD_FILE|SLEEP|BENCHMARK|GET_LOCK)\b/i', $sql)) {
            return 'Requête refusée : INTO, LOAD_FILE, SLEEP, BENCHMARK et GET_LOCK ne sont pas permis.';
        }
        if (preg_match(self::FORBIDDEN_NAME, $sql)) {
            return 'Requête refusée : user_pass, user_activation_key, session_tokens et akyos_updates_link ne se lisent pas.';
        }

        return null;
    }

    /** La requête lit-elle les options ou les métas d'utilisateur, où le secret dépend du nom de la ligne ? */
    public static function readsKeyValueTable(string $sql): bool
    {
        return 1 === preg_match('/(options|usermeta|sitemeta)\b/i', $sql);
    }

    /**
     * @param array<string, mixed> $row
     * @param bool                 $keyValue la requête lit les options ou les métas d'utilisateur
     * @param list<string>         $secrets  secrets connus du site (clé API, mot de passe de base, sels)
     *
     * @return array<string, mixed>
     */
    public static function maskRow(array $row, bool $keyValue, array $secrets = []): array
    {
        $nameColumn = isset($row['option_name']) ? 'option_name' : (isset($row['meta_key']) ? 'meta_key' : null);
        $texts = array_filter($row, static fn ($value): bool => is_string($value) && '' !== $value && !is_numeric($value));
        // Ligne nommée : le nom décide. Ligne d'options ou de métas d'utilisateur lue sans son nom (alias, UNION, fonction) :
        // la valeur décide, et un seul champ suspect masque tous les autres.
        $whole = null !== $nameColumn
            ? 1 === preg_match(self::SENSITIVE_NAME, (string) $row[$nameColumn])
            : $keyValue && [] !== array_filter($texts, [self::class, 'looksSecret']);

        foreach ($row as $column => $value) {
            if ($column === $nameColumn) {
                continue;
            }
            if (preg_match(self::SENSITIVE_NAME, (string) $column)
                || (isset($texts[$column]) && ($whole || self::holdsSecret($value, $secrets)))) {
                $row[$column] = self::MASK;
            }
        }

        return $row;
    }

    /** Chemin relatif à la racine du site, une fois les liens symboliques résolus. */
    public static function fileRefused(string $relativePath): bool
    {
        $path = strtolower(str_replace('\\', '/', $relativePath));
        $name = basename($path);

        return str_starts_with($name, 'wp-config')
            || in_array($name, self::DENIED_FILES, true)
            || 1 === preg_match(self::DENIED_NAME, $name)
            || 1 === preg_match(self::DENIED_PATH, $path);
    }

    /** Nom sensible dans la valeur (tableau sérialisé, JSON) ou suite de 24 caractères de jeton. */
    private static function looksSecret(string $value): bool
    {
        return 1 === preg_match(self::SENSITIVE_NAME, $value) || 1 === preg_match('/[A-Za-z0-9+\/=_-]{24,}/', $value);
    }

    /** @param list<string> $secrets */
    private static function holdsSecret(string $value, array $secrets): bool
    {
        if (preg_match(self::PASSWORD_HASH, $value)) {
            return true;
        }
        foreach ($secrets as $secret) {
            if (str_contains($value, $secret)) {
                return true;
            }
        }

        return false;
    }
}
