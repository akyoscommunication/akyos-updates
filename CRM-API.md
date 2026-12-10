# API CRM — liaison MAW & maintenance distante

Routes REST pour lier un site WordPress à MAW, remonter l’état de maintenance et déclencher des actions à distance.

## Configuration

### Option A — Interface admin (recommandée)

1. Ouvrir **Akyos Updates → Réglages → Connexion MAW**
2. Coller la **clé de liaison** fournie par MAW
3. Cliquer **Enregistrer et lier à MAW**

Le plugin génère une **clé API du site** (`akyos_updates_link`) utilisée pour authentifier les appels distants.

### Option B — `wp-config.php` (legacy)

```php
define('AKYOS_UPDATES_MAW_KEY', 'votre-cle-secrete-longue-et-aleatoire');
```

Si cette constante est définie, elle **prime** sur la clé stockée en base.

HTTPS obligatoire en production.

### Durcissement (facultatif, `wp-config.php`)

```php
// Seules ces adresses peuvent appeler crm/* (les autres reçoivent 403). Absente ou vide : pas de restriction.
define('AKYOS_UPDATES_MAW_IPS', '203.0.113.10');
// Hôtes d'où install-theme-package accepte un zip (sous-domaines compris). Défaut : ceux d'Envato. Vide : refus.
define('AKYOS_UPDATES_PACKAGE_HOSTS', 'envatousercontent.com,envato.com');
```

Filtres équivalents : `akyos_updates_maw_ips`, `akyos_updates_package_hosts`. Derrière un proxy (Cloudflare…),
`REMOTE_ADDR` est celle du proxy : rendre l'adresse d'origine par le filtre `akyos_updates_remote_ip`.

La clé entière ne sort jamais du site : ni dans les réponses `crm/*` (seulement `api_key_preview`), ni dans le
HTML des écrans du plugin. Un administrateur la lit par **Réglages → Connexion MAW → Afficher** ou **Copier**.

### Journal des accès

Chaque appel `crm/*` (méthode, route, adresse, code HTTP) et chaque connexion par lien sont écrits dans le journal
d'erreurs PHP, préfixe `[akyos-updates]`. Les accès acceptés sont aussi gardés en base, les 300 derniers :
`wp option get akyos_updates_access_log --format=json`. Ni la clé ni le jeton de connexion n'y figurent.

## Authentification

Envoyer la clé via l’un des headers :

- `X-Akyos-Api-Key: votre-cle`
- `Authorization: Bearer votre-cle`

Sans clé valide : `401`.

## Endpoints

Base : `{site}/wp-json/akyos-updates/v1`

### GET `/crm/site-identity`

Identité légère du site (sans analyse) : URLs, panels, état de liaison.

```bash
curl -sS 'https://example.com/wp-json/akyos-updates/v1/crm/site-identity' \
  -H 'X-Akyos-Api-Key: VOTRE_CLE'
```

### POST `/crm/site-status`

Lance une **analyse complète**, persiste le rapport et renvoie le JSON CRM.

| Paramètre | Description |
|-----------|-------------|
| `force=1` | Ignore le rate-limit analyse (1 / 5 min) |
| `detail=summary` | Réponse allégée |
| `categories[]` | Sous-ensemble de catégories |

### GET `/crm/site-status`

Dernier rapport sans relancer l’analyse. `404` si aucun rapport.

### POST `/crm/fix`

Déclenche une **action corrective** à distance (même contrat que `/fix` admin).

```bash
curl -sS -X POST 'https://example.com/wp-json/akyos-updates/v1/crm/fix' \
  -H 'X-Akyos-Api-Key: VOTRE_CLE' \
  -H 'Content-Type: application/json' \
  -d '{"actionId":"security.defender_enable_security_headers","checkId":"security.defender_security_headers"}'
```

Rate-limit : 1 action / 60 s par clé (sauf `report.validate_check`).

#### Validation manuelle (`report.validate_check`)

Certains checks dépendent du projet et n’ont pas de verdict automatique : `seo.indexability`, `backoffice.branda_smtp`, `plugins.composer_audit`, `rgpd.analytics_tracking`. Leur statut vaut `warn` tant que la configuration n’est pas validée, `ok` une fois validée. La validation porte sur une empreinte de la configuration : si elle change, le check repasse en `warn` avec `stale: true`.

```bash
curl -sS -X POST 'https://example.com/wp-json/akyos-updates/v1/crm/fix' \
  -H 'X-Akyos-Api-Key: VOTRE_CLE' \
  -H 'Content-Type: application/json' \
  -d '{"actionId":"report.validate_check","checkId":"seo.indexability","payload":{"validated":true}}'
```

`validated: false` retire la validation. Erreur `akyos_updates_not_validatable` si le check n’est pas concerné (ou absent du site, ex. SMTP sans Branda).

### POST `/crm/login-link`

Génère un **lien de connexion unique** (5 min, usage unique) vers le back-office.

```bash
curl -sS -X POST 'https://example.com/wp-json/akyos-updates/v1/crm/login-link' \
  -H 'X-Akyos-Api-Key: VOTRE_CLE' \
  -H 'Content-Type: application/json' \
  -d '{"redirect":"https://example.com/wp-admin/admin.php?page=akyos-updates"}'
```

Réponse :

```json
{
  "url": "https://example.com/mon-login/?akyos_maw_login=…",
  "expiresIn": 300,
  "expiresAt": "2026-06-19T12:00:00+00:00"
}
```

Le lien utilise l’URL de connexion réelle (Defender Mask Login si actif). Connexion en tant que premier administrateur du site.

### Diagnostic en lecture seule (1.3.0)

Utilisés par le diagnostic de la fiche projet MAW (et son MCP). Jamais d’écriture.

- `GET /crm/logs?lines=100` — fin de `debug.log` / `error_log` (500 lignes max).
- `GET /crm/file?path=web/app/themes/…` — fichier relatif à la racine du site (Bedrock ou WordPress), 64 Ko max. Refusés (403) : tout nom commençant par `wp-config`, `.env*`, le dossier `.git`, `config/local.php`, `auth.json`, `wp-defender-secrets.php`, clés et certificats, exports SQL, archives et copies (`.zip`, `.gz`, `.bak`, `.old`…) et, depuis la 1.5.1, les journaux (`*.log`, `*.log.1`, et ceux sans extension : `error_log`, `access_log`, leurs rotations) : ils se lisent par `crm/logs`, par leur fin seulement.
- `POST /crm/query` `{"sql":"SELECT …"}` — une seule instruction SELECT / SHOW / DESCRIBE / EXPLAIN, `LIMIT 200` ajouté. Refusés (400) : les commentaires SQL, tout `INTO`, et les requêtes qui nomment `user_pass`, `user_activation_key`, `session_tokens` ou `akyos_updates_link`. Masqués (`•••`) : colonnes, options et métas sensibles (pass, token, secret, licence…), empreintes de mot de passe et secrets du site où qu'ils sortent. Une ligne de `wp_options` ou `wp_usermeta` lue sans `option_name` / `meta_key` est masquée d'après sa valeur : **sélectionner aussi le nom** pour lire une option ordinaire.
  - **Tables sensibles (1.5.1)** : dès que la requête touche une table d'utilisateurs, de métas d'utilisateur ou de réseau, ou d'options (`*users`, `*options`, `*meta`, quel que soit le préfixe), seule une forme simple passe. Refusés (400) : `UNION`, sous-requête, `HAVING` ; toute fonction autre que `COUNT`, `SUM`, `MIN`, `MAX`, `LENGTH`, `CHAR_LENGTH`, `NOW` (donc `SUBSTRING`, `HEX`, `CONCAT`, `CAST`…) ; une colonne rendue avec un alias ou une expression ; `option_value` / `meta_value` sans `option_name` / `meta_key` dans les colonnes (ou `SELECT *`) ; `option_value` / `meta_value` dans un `WHERE`, un `ORDER BY`, un `GROUP BY` ou une fonction (seul `LENGTH()` est permis) ; un tri par numéro de colonne ; deux tables d'options ou de métas dans la même requête. Le message d'erreur dit laquelle de ces règles a joué.
  - **Contenu, métas et colonnes sensibles (1.5.2)** :
    - le masquage regarde aussi le contenu : dans une valeur sérialisée ou JSON, ce qui est rangé sous une clé au nom sensible (`secret_key`, `pass`, `access_token`, `apiKey`, un tableau `recaptcha`…) est remplacé par `•••` (chaîne ou nombre), le reste de l'option reste lisible ; un mot de passe dans une adresse (`smtp://compte:•••@hôte`) aussi ;
    - noms sensibles en plus : `totp`, `otp`, `2fa`, `two_factor` et tout nom finissant par `_key` (sauf `meta_key`) ;
    - la forme simple s'applique à **toute table de métas** (`wp_postmeta`, `wp_termmeta`, `wp_commentmeta`, métas de commande…) et à toute requête qui nomme une **colonne au nom sensible**, quelle que soit la table : la colonne se lit seule dans les colonnes (`SELECT key_id, consumer_secret FROM …`, rendue masquée), jamais avec un alias, une fonction, un filtre ou un tri ;
    - sur ces requêtes, les chaînes s'écrivent entre apostrophes : guillemet double et `\'` refusés (doubler l'apostrophe) ;
    - refusés partout : `UNION`, `INTERSECT`, `EXCEPT`, `WITH`, `TABLE`, et `*` dans une sous-requête.
  - Passent toujours : `SELECT option_name, option_value FROM wp_options WHERE option_name IN (…)`, `SELECT * FROM wp_options WHERE option_name LIKE '…'`, `SELECT option_name, LENGTH(option_value) FROM wp_options ORDER BY LENGTH(option_value) DESC`, `SELECT COUNT(*) FROM wp_users`, `SELECT u.user_login, m.meta_key, m.meta_value FROM wp_users u JOIN wp_usermeta m ON … WHERE m.meta_key = '…'`. `SELECT meta_key, meta_value FROM wp_postmeta WHERE post_id = …`. Les autres tables (articles, tables d'extensions sans colonne au nom sensible) gardent le régime libre.

### Mise à jour pilotée (1.4.1)

`POST /crm/maintenance` `{"command": "…", "args": {…}}` — utilisé par l'agent de maintenance de MAW (via `POST /api/tickets/{id}/wp`), sans shell. Liste fermée :

| Commande | args | Effet |
|----------|------|-------|
| `updates` | — | cœur, extensions, thèmes (version → disponible), traductions en attente |
| `backup` | — | export SQL gzip de la base, 3 gardés. Bedrock : `akyos-backups/` à la racine du projet, au-dessus de `web/` ; sinon `wp-content/akyos-backups/` (fermé au web) |
| `update-core` | — | dernière version, puis base par `upgrade.php?step=1` (requête neuve) ; pas de retour arrière |
| `update-plugin` / `update-theme` | `slug` | un élément, **retour arrière automatique** si l'accueil casse (500 / erreur PHP) |
| `install-theme-package` | `slug`, `url` (https, hôte autorisé : voir Durcissement) | zip (thème premium Envato) par-dessus le thème installé, même garde-fou |
| `update-translations` | — | traductions en attente |
| `activate` / `deactivate` | `slug` | jamais akyos-updates |
| `delete-redundant` | `slug` | doublons de la stack WPMU seulement (skill wp-maj) |
| `cache-clear` | — | cache objet + Page Cache Hummingbird |
| `login-pages` | — | pages de connexion / compte (contrôle du cache) |
| `health` | — | accueil appelé en interne |

Garde-fou : copie du dossier de l'élément, mise à jour, appel interne de l'accueil (hors cache) ; si le site répondait avant et casse après, l'ancien dossier est remis (opcache invalidé) et la réponse porte `rolledBack: true`. Loopback impossible → `ok: null`, aucun retour arrière décidé. Réponse : `success`, `message`, `from` / `to`, `healthAfter`. akyos-updates ne se met pas à jour par cette route (mise à jour GitHub).

## Réponse site-status (extrait)

```json
{
  "site": {
    "installationType": "bedrock",
    "wordpressVersion": "6.7.1",
    "homeUrl": "https://example.com/",
    "siteName": "Mon site",
    "adminUrl": "https://example.com/wp-admin/",
    "loginUrl": "https://example.com/secret-login/",
    "loginMasked": true,
    "reportUrl": "https://example.com/wp-admin/admin.php?page=akyos-updates",
    "panels": {
      "maintenance": "https://example.com/wp-admin/admin.php?page=akyos-updates",
      "rgpd": "https://example.com/wp-admin/admin.php?page=akyos-updates#rgpd"
    }
  },
  "link": {
    "linked": true,
    "linked_at": "2026-06-19T10:00:00+00:00",
    "pairing_key": "…",
    "api_key_preview": "abcd••••wxyz"
  },
  "summary": { "total": 32, "ok": 24, "warn": 6, "fail": 2 },
  "health": { "status": "critical", "score": 75 },
  "validations": [
    {
      "checkId": "seo.indexability",
      "title": "Paramétrage indexation — post types et taxonomies",
      "status": "ok",
      "validated": true,
      "stale": false,
      "validatedAt": "2026-10-20T09:00:00+00:00",
      "validatedBy": "MAW",
      "autoStatus": "info",
      "autoMessage": "Aperçu des réglages d’indexation des archives : …"
    }
  ]
}
```

Chaque check validable porte aussi un objet `validation` dans `checks[]` (détail complet).

## Liaison site → MAW (côté plugin)

Lors de **Enregistrer et lier**, le plugin appelle :

`POST {URL_MAW}/api/akyos-updates/link`

Configuration de l’URL MAW (par ordre de priorité) :

1. Constante `AKYOS_UPDATES_MAW_URL` dans `wp-config.php` (URL de base)
2. Filtre `akyos_updates_maw_url` (URL de base)
3. Valeur par défaut : `https://maw.akyos.com` (`MawRegistrationService::DEFAULT_URL`, seule adresse écrite dans le plugin ; le widget forfait en part aussi)

Filtres WordPress :

- `akyos_updates_maw_url` — URL **de base** de MAW (recommandé)
- `akyos_updates_maw_register_url` — surcharge de l’URL **complète** d’enregistrement (compat)
- `akyos_updates_maw_maintenance_url` — URL du widget forfait maintenance

Corps envoyé : `pairingKey`, `apiKey`, `homeUrl`, `loginUrl`, `adminUrl`, `siteName`, versions.

En ligne de commande (même liaison, sans passer par l’admin) — commande affichée sur le tableau de bord du site dans MAW :

```bash
wp akyos-updates link <clé-de-liaison> --maw-url=https://maw.akyos.com
```

## Stratégie client MAW

1. Créer une clé de liaison dans MAW → la donner au client
2. Client lie le site dans l’admin WordPress
3. MAW stocke `homeUrl` + `apiKey` + panels
4. Cron MAW : `GET /crm/site-status` (dashboard) ou `POST` (refresh)
5. Intervention : `POST /crm/fix` ou `POST /crm/login-link` → ouvrir l’URL retournée

## Codes d’erreur

| Code | HTTP | Cause |
|------|------|--------|
| `akyos_updates_unauthorized` | 401 | Clé absente ou invalide |
| `akyos_updates_forbidden_ip` | 403 | Adresse hors de `AKYOS_UPDATES_MAW_IPS` |
| `akyos_updates_forbidden` | 400 / 403 | Diagnostic : requête refusée (commentaire SQL, `INTO`, colonne ou option secrète, forme non permise sur une table sensible) ou fichier de secrets ou journal |
| `akyos_updates_rate_limited` | 429 | Trop d’appels récents |
| `akyos_updates_no_report` | 404 | GET sans rapport stocké |
