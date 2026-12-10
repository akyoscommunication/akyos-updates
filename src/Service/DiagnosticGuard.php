<?php

namespace AkyosUpdates\Service;

/**
 * Garde-fous du diagnostic distant (crm/query, crm/file) : ce qui est refusé, ce qui est masqué.
 * Sans dépendance à WordPress, pour être rejoué seul (tests/DiagnosticGuardCheck.php).
 *
 * Deux régimes. Une requête ordinaire est libre et ses lignes sont masquées après coup. Dès qu'elle touche les
 * utilisateurs, les options ou une table de métas, ou qu'elle nomme une colonne au nom sensible, seule une forme
 * simple passe : des colonnes rendues sous leur nom, la valeur jamais sans son nom, jamais filtrée ni transformée.
 * Le masquage par nom ne peut alors plus être trompé par un alias, un UNION ou une lecture par morceaux.
 *
 * Le masquage regarde aussi le contenu : dans une valeur sérialisée ou JSON, ce qui est rangé sous une clé au nom
 * sensible est masqué, même si l'option ou la méta porte un nom anodin.
 *
 * ponytail: expressions régulières, pas un analyseur SQL : dans le doute la requête est refusée. Un secret rangé
 * dans une colonne au nom anodin d'une table d'extension (val, data, settings) n'est reconnu que par son contenu,
 * qu'une fonction de découpe défait : la clé chiffrée au repos ou un utilisateur MySQL à droits restreints
 * resteraient la vraie barrière.
 */
final class DiagnosticGuard
{
    public const MASK = '•••';

    /**
     * Colonne, option, méta ou clé d'un tableau dont la valeur est masquée. Double authentification comprise
     * (totp, otp, 2fa, two_factor) et tout nom qui finit par _key, sauf meta_key qui est un nom et non une valeur.
     */
    private const SENSITIVE_NAME = '/pass|secret|token|salt|api[_-]?key|private|licen[sc]e|totp|2fa|two_?factor|(?<![a-z])otp(?![a-z])|(?<!meta)[_-]key$|activation_key|akyos_updates_link/i';
    /** Clé d'un tableau seulement : « key » seul, apiKey, et les tableaux d'un anti-robot (clé de site => clé secrète). */
    private const SENSITIVE_KEY = '/^key$|[a-z0-9]Key$|captcha|turnstile/';

    /** Ce qu'une requête ne peut pas nommer : la valeur sortirait sous un alias ou par morceaux. */
    private const FORBIDDEN_NAME = '/user_pass|user_activation_key|session_tokens|akyos_updates_link/i';

    /** Empreinte de mot de passe WordPress (phpass, bcrypt, argon2, hachage rapide de la 6.8). */
    private const PASSWORD_HASH = '/\$(P|H|2[axy]|wp|argon2\w*|generic)\$/';

    /** Tables où un secret se lit en clair : utilisateurs, options et toute table de métas, quel que soit le préfixe. */
    private const SENSITIVE_TABLE = '/(users|options|meta)\b/i';
    /** Tables clé/valeur : le nom (option_name, meta_key) et la valeur doivent venir de la même ligne. */
    private const KEY_VALUE_TABLE = '/(options|meta)$/i';
    private const VALUE_COLUMN = '/option_value|meta_value/i';
    /** Seuls mots permis devant une parenthèse sur une table sensible : aucune fonction de découpe ou d'encodage. */
    private const ALLOWED_CALLS = ['', 'COUNT', 'SUM', 'MIN', 'MAX', 'LENGTH', 'CHAR_LENGTH', 'NOW', 'IN', 'AND', 'OR', 'NOT', 'ON', 'WHERE', 'FROM', 'JOIN', 'USING'];
    private const SELECT_ITEM = '~^(\*|[\w`]+\.\*|`?\w+`?(\.`?\w+`?)?|(COUNT|SUM|MIN|MAX|LENGTH|CHAR_LENGTH)\s*\([^()]*(\([^()]*\))?[^()]*\))$~i';

    /** Fichiers porteurs de secrets : jamais lus. Les journaux se lisent par crm/logs, par leur fin seulement. */
    private const DENIED_FILES = ['auth.json', '.htpasswd', '.npmrc', '.netrc', '.my.cnf', '.pgpass', 'wp-defender-secrets.php', 'wp-salt.php', 'id_rsa', 'id_dsa', 'id_ed25519', 'id_ecdsa'];
    /**
     * .env*, clés et certificats, export SQL (même renommé .sql.zip), archives et copies, et les journaux : *.log,
     * *.log.1, et ceux sans extension (error_log, access_log, php_errorlog, error_log.1, access_log-20261209).
     */
    private const DENIED_NAME = '/^\.env|\.(pem|key|p12|pfx|kdbx)$|\.sql(\.|$)|log(\.\d+)?$|[._]log[._-]|\.(zip|gz|tgz|tar|bz2|xz|7z|rar|bak|old|orig|save|swp|dump)$|~$/';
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

        // Ce qui rend une colonne sous un autre nom sans la nommer : le masquage par nom de colonne ne la reconnaîtrait plus.
        if (preg_match('/\b(UNION|INTERSECT|EXCEPT)\b[\s(]*((ALL|DISTINCT)\b[\s(]*)?(SELECT|TABLE|VALUES)\b|\bWITH\s+(RECURSIVE\s+)?[`\w$]+\s*(\([^)]*\)\s*)?AS\s*\(|\(\s*TABLE\b/i', $sql)
            || (preg_match('/\bSELECT\b.*?\bSELECT\b(.*)$/is', $sql, $inner) && str_contains((string) preg_replace('/\bCOUNT\s*\(\s*\*\s*\)/i', '', $inner[1]), '*'))) {
            return 'Requête refusée : pas de UNION, INTERSECT, EXCEPT, WITH ni TABLE, et pas de « * » dans une sous-requête (y nommer les colonnes).';
        }

        // Dans le doute, chaînes comprises : la forme stricte décide ensuite, une fois les chaînes retirées.
        return preg_match(self::SENSITIVE_TABLE, $sql) || [] !== self::sensitiveWords($sql) ? self::sensitiveRefusal($sql) : null;
    }

    /**
     * Requête qui touche une table sensible ou nomme une colonne sensible : forme simple exigée. Les chaînes sont
     * d'abord retirées, pour qu'un nom cité comme critère (WHERE meta_key = '_license_key') ne compte pas ; ce
     * retrait n'est sûr que si MySQL découpe les chaînes comme nous, d'où les trois refus qui le précèdent.
     */
    private static function sensitiveRefusal(string $sql): ?string
    {
        $prefix = 'Requête refusée sur une table sensible (utilisateurs, options, métas) ou une colonne au nom sensible : ';
        if (preg_match('/"|\\\\\'|`[^`]*\'[^`]*`/', $sql)) {
            return $prefix . 'chaînes entre apostrophes seulement, sans guillemet double ni barre oblique inverse devant une apostrophe (la doubler).';
        }
        $sql = (string) preg_replace("/'(?:[^']|'')*'/", "''", $sql);
        if (str_contains(str_replace("''", '', $sql), "'")) {
            return $prefix . 'apostrophe non fermée.';
        }
        if (!preg_match(self::SENSITIVE_TABLE, $sql) && [] === self::sensitiveWords($sql)) {
            return null; // Le nom sensible n'était que dans une chaîne.
        }
        if (preg_match('/\b(UNION|HAVING)\b/i', $sql) || preg_match_all('/\bSELECT\b/i', $sql) > 1) {
            return $prefix . 'pas de UNION, de sous-requête ni de HAVING.';
        }
        preg_match_all('/([\w$`.]*)\s*\(/', $sql, $calls);
        foreach ($calls[1] as $call) {
            if (!in_array(strtoupper($call), self::ALLOWED_CALLS, true)) {
                return $prefix . sprintf('fonction %s() non permise (seulement COUNT, SUM, MIN, MAX, LENGTH, CHAR_LENGTH, NOW).', $call);
            }
        }
        // Tri ou regroupement par numéro de colonne : il classerait les lignes d'après une valeur masquée.
        if (preg_match('/\b(?:ORDER|GROUP)\s+BY\b((?:(?!\bLIMIT\b).)*)/is', $sql, $by) && preg_match('/(^|,)\s*\d+\s*(ASC|DESC)?\s*(,|$)/i', $by[1])) {
            return $prefix . 'tri ou regroupement par nom de colonne, pas par numéro.';
        }
        // Nom d'une ligne et valeur d'une autre : il faudrait deux tables clé/valeur dans la même requête.
        preg_match_all('/(?:\bFROM|JOIN|,)[\s(]*([\w`.]+)/i', (string) preg_replace('/^.*?\bFROM\b/is', 'FROM', $sql), $tables);
        if (count(preg_grep(self::KEY_VALUE_TABLE, array_map(static fn (string $table): string => trim($table, '`'), $tables[1]))) > 1) {
            return $prefix . 'une seule table d\'options ou de métas par requête.';
        }
        // EXPLAIN ANALYZE exécute la requête et rend le nombre de lignes trouvées : son SELECT suit la même règle.
        if (!preg_match('/\bSELECT\b.*$/is', $sql, $select)) {
            return null; // SHOW, DESCRIBE : la structure, aucune ligne de données.
        }
        $sql = $select[0];
        if (!preg_match('/^SELECT\s+(?:DISTINCT\s+)?(.+?)\s+FROM\s/is', $sql, $list)) {
            return $prefix . 'forme attendue « SELECT colonnes FROM table ».';
        }
        $columns = [];
        foreach (explode(',', $list[1]) as $item) {
            $item = trim($item);
            if (!preg_match(self::SELECT_ITEM, $item)) {
                return $prefix . sprintf('colonne « %s » : nom de colonne seul, sans alias ni expression (ou COUNT, SUM, MIN, MAX, LENGTH).', $item);
            }
            // Dernier segment sans accents graves : « o.`option_value` » compte comme option_value ; « o.* » ne compte pas comme « * ».
            $columns[] = str_contains($item, '(') || str_ends_with($item, '.*') ? $item : strtolower(trim((string) substr($item, (int) strrpos('.' . $item, '.')), '`'));
        }
        foreach (['option_value' => 'option_name', 'meta_value' => 'meta_key'] as $value => $name) {
            if (in_array($value, $columns, true) && !in_array($name, $columns, true) && !in_array('*', $columns, true)) {
                return $prefix . sprintf('%s ne se lit qu\'avec %s dans les colonnes (ou SELECT *).', $value, $name);
            }
        }
        // Une valeur ou une colonne au nom sensible n'apparaît que rendue telle quelle (ou, pour la valeur, mesurée) :
        // ni filtrée (LIKE, =, <), ni triée, ni transformée. Une table au nom sensible se nomme après FROM ou JOIN.
        preg_match_all('/\b(?:FROM|JOIN)[\s(]+(?:`?[\w$]+`?\.)?`?([\w$]+)/i', $sql, $from);
        $allowed = count(self::sensitiveWords(implode(' ', array_merge($from[1], preg_grep('/^[\w$]+$/', $columns)))))
            + preg_match_all('/LENGTH\s*\(\s*[\w`.]*(option_value|meta_value)`?\s*\)/i', $sql);
        // Regroupement (GROUP BY, COUNT, SUM, MIN, MAX) : le nom et la valeur rendus pourraient venir de deux lignes du groupe.
        $whole = [] !== array_intersect($columns, ['option_value', 'meta_value']) || [] !== preg_grep('/\*$/', $columns);
        $grouped = preg_match('/\bGROUP\s+BY\b/i', $sql) || [] !== preg_grep('/^(COUNT|SUM|MIN|MAX)\s*\(/i', $columns);
        if (count(self::sensitiveWords($sql)) > $allowed || ($whole && $grouped)) {
            return $prefix . 'option_value, meta_value et les colonnes au nom sensible ne se lisent que seules dans les colonnes : ni filtre, ni tri, ni regroupement, ni fonction (LENGTH() permis sur la valeur) ; filtrer par option_name ou meta_key.';
        }

        return null;
    }

    /**
     * Mots du texte au nom sensible, plus option_value et meta_value.
     *
     * @return list<string>
     */
    private static function sensitiveWords(string $text): array
    {
        preg_match_all('/[\w$]+/', $text, $words);

        return array_values(array_filter($words[0], static fn (string $word): bool => 1 === preg_match(self::SENSITIVE_NAME, $word) || 1 === preg_match('/^(option|meta)_value$/i', $word)));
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
        // Ligne nommée : le nom décide. Ligne d'options ou de métas d'utilisateur lue sans son nom : la valeur décide,
        // et un seul champ suspect masque tous les autres. Sinon le contenu décide, clé par clé (maskContent).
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
            } elseif (isset($texts[$column])) {
                $row[$column] = self::maskContent($value);
            }
        }

        return $row;
    }

    /**
     * Masque, dans une valeur sérialisée ou JSON, ce qui est rangé sous une clé au nom sensible. Le reste est rendu
     * tel quel : une option aux réglages ordinaires reste lisible, sa clé secrète non.
     */
    private static function maskContent(string $text): string
    {
        $serialized = 1 === preg_match('/^a:\d+:\{/', $text);
        $data = $serialized ? @unserialize($text, ['allowed_classes' => false]) : (preg_match('/^\s*[\[{]/', $text) ? json_decode($text, true) : null);
        if (is_array($data)) {
            $data = self::maskTree($data, false);
            if (!$serialized) {
                return (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            }
            $text = serialize($data);
            if (!preg_match('/[;{]O:\d+:"/', $text)) {
                return $text;
            }
        }

        // Mot de passe dans une adresse (smtp://compte:secret@hôte, dépôt Git avec jeton), quelle que soit la clé.
        $text = (string) preg_replace('#(://[^/\s:@"\']+:)[^@/\s"\']+@#', '$1' . self::MASK . '@', $text);

        // Texte non décodé (objet sérialisé, valeur tronquée, attributs d'un bloc dans un contenu) : même règle, à la
        // lecture. Groupe 2 : chaîne (sa longueur en sérialisé), groupe 3 : nombre, ni l'un ni l'autre : tableau ou
        // objet, qui n'a pas de fin repérable, la suite est coupée.
        foreach ([
            '/s:\d+:"([^"]{1,80})";(?:s:(\d+):"|[id]:([^;]+);|[aO]:\d+:)/',
            '/"((?:[^"\\\\]++|\\\\.){1,80})"\s*:\s*(?:"((?:[^"\\\\]++|\\\\.)++)"|(-?\d[\d.eE+-]*)|[\[{])/',
        ] as $index => $pattern) {
            $offset = 0;
            while (preg_match($pattern, $text, $m, PREG_OFFSET_CAPTURE, $offset)) {
                if (!self::sensitiveKey($m[1][0])) {
                    $offset = $m[1][1] + (0 === $index ? 0 : strlen($m[1][0]) + 1); // En sérialisé, la valeur peut être la clé de la paire suivante.
                    continue;
                }
                $value = $m[3] ?? (($m[2][1] ?? -1) >= 0 ? $m[2] : null);
                if (null === $value) {
                    return substr($text, 0, 0 === $index ? $m[1][1] + strlen($m[1][0]) + 2 : $m[0][1] + strlen($m[0][0]) - 1) . self::MASK;
                }
                // Chaîne sérialisée : la valeur suit le guillemet ouvrant, sur la longueur annoncée.
                [$offset, $length] = 0 === $index && !isset($m[3]) ? [$m[0][1] + strlen($m[0][0]), (int) $value[0]] : [$value[1], strlen($value[0])];
                $text = substr($text, 0, $offset) . ($length > 0 ? self::MASK : '') . substr($text, $offset + $length);
            }
        }

        return PREG_NO_ERROR === preg_last_error() ? $text : self::MASK;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param bool                    $all  tableau rangé sous une clé sensible : toutes ses chaînes sont masquées
     *
     * @return array<array-key, mixed>
     */
    private static function maskTree(array $data, bool $all): array
    {
        foreach ($data as $key => $value) {
            $hit = $all || self::sensitiveKey((string) $key);
            if (is_array($value)) {
                $data[$key] = self::maskTree($value, $hit);
            } elseif (is_string($value) && '' !== $value) {
                $data[$key] = $hit ? self::MASK : self::maskContent($value);
            } elseif ($hit && (is_int($value) || is_float($value))) {
                $data[$key] = self::MASK; // Code ou identifiant numérique ; un booléen (droit d'un rôle) reste lisible.
            }
        }

        return $data;
    }

    private static function sensitiveKey(string $key): bool
    {
        return 1 === preg_match(self::SENSITIVE_NAME, $key) || 1 === preg_match(self::SENSITIVE_KEY, $key);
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
