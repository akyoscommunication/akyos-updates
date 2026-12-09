# Migration d'un WordPress classique vers Bedrock, sur le serveur (skill wp-to-bedrock). Chargé par maj.sh :
#   cd ~/httpdocs && sh ~/.akyos-maj/maj.sh br <étape>          longue : sh ~/.akyos-maj/maj.sh lance br <étape>, puis suivi
# Il reprend les aides de maj.sh (w, get, url, accueil, depot, PHP, D, WEB). POSIX sh. Contrôle local : sh check.sh
# Repris des commandes d'une migration réelle (12/2026) : Bedrock posé dans ~/bedrock à côté du classique, puis remonté.
MIG=$D/mig; mkdir -p "$MIG"
SRC=${BR_SRC:-$HOME/httpdocs}      # WordPress classique en ligne
DEST=${BR_DEST:-$HOME/bedrock}     # Bedrock déployé à côté, avant la remontée
R=${BR_REPO:-$MIG/repo}            # dépôt de travail (clone du dépôt de Plesk)
BP=${BR_PHP:-$(dirname "${MAJ_BR:-$ICI/bedrock.sh}")/bedrock.php}
JOUR=$(date +%Y%m%d)
code() { get -o /dev/null -w '%{http_code}' "$1"; }
wpd() { (cd "$1" && shift && sh "$SELF" wp "$@" 2>/dev/null); }   # WP-CLI dans un autre dossier (classique ou Bedrock)
filtre() { grep -vE 'psr-4|Deprecation|funding|composer fund|^  - (Downloading|Locking|Installing|Syncing)' | cut -c1-160 | tail -n "${1:-12}"; }

pagescles() { # accueil + dernier contenu de chaque type public ; BR_PAGES="/ /contact/" pour les choisir
  if [ -n "${BR_PAGES:-}" ]; then printf '%s\n' $BR_PAGES > "$MIG/pages.txt"; return; fi
  [ -s "$MIG/pages.txt" ] && return
  { echo /; w eval 'foreach (get_post_types(["public" => true]) as $t) { if ($t === "attachment") continue; foreach (get_posts(["post_type" => $t, "numberposts" => 1]) as $p) echo wp_parse_url(get_permalink($p), PHP_URL_PATH), "\n"; }'; } | grep '^/' | sort -u | head -n 6 > "$MIG/pages.txt"
}

ligne() { # une page en ligne, lue sans cache
  f=$MIG/l.html; case $1 in *\?*) q='&';; *) q='?';; esac
  c=$(get -o "$f" -w '%{http_code}' "$1${q}zz=$(date +%s)")
  echo "EN LIGNE ${1#"$U"} code=${c:-000} taille=$(wc -c < "$f" | tr -d ' ') h1h2=$(grep -oE '<h[12]' "$f" | wc -l | tr -d ' ') css=$(grep -oE "rel=['\"]stylesheet" "$f" | wc -l | tr -d ' ') fatal=$(grep -ciE 'fatal error|erreur critique' "$f") form=$(grep -c '<form' "$f") noindex=$(grep -ciE '<meta[^>]+noindex' "$f") titre=$(tr '\n' ' ' < "$f" | grep -oE '<title[^>]*>[^<]*' | head -n 1 | sed -E 's/<title[^>]*> *//' | cut -c1-60)"
}

b_audit() { # lecture seule : ce que la migration doit reprendre
  cd "$SRC" || return 1
  [ -f wp-config.php ] || { echo "ARRÊT : pas de wp-config.php dans $SRC (BR_SRC=<dossier>)"; return 1; }
  url; pagescles
  echo "== Constantes de wp-config.php hors base et salts (à reporter dans config/local.php)"
  grep -oE "define\(\s*['\"][A-Z_0-9]+['\"]" wp-config.php | grep -oE '[A-Z_0-9]{3,}' | grep -vE '^(DB_(NAME|USER|PASSWORD|HOST|CHARSET|COLLATE)|(AUTH|SECURE_AUTH|LOGGED_IN|NONCE)_(KEY|SALT)|ABSPATH)$' | tr '\n' ' '; echo
  grep -nE 'table_prefix|^[^/#*]*(require|include|ini_set)' wp-config.php | grep -v wp-settings | cut -c1-140
  echo "== composer.json : $([ -f composer.json ] && echo 'présent, ses paquets et ses dépôts sont repris' || echo absent)"
  echo "== .htaccess ($(wc -l < .htaccess 2>/dev/null | tr -d ' ') lignes, recopié sous web/ par « installe »)"
  grep -nE '^# BEGIN|php_value|AddHandler|ErrorDocument|Require|Deny' .htaccess 2>/dev/null | cut -c1-120 | head -n 20
  echo "== Racine hors WordPress (servi par le site ? alors à reprendre sous web/)"
  ls -A | grep -vE '^(wp-.*|index\.php|xmlrpc\.php|license\.txt|readme\.html|vendor|composer\.(json|lock)|\.htaccess|\.git.*)$' | tr '\n' ' '; echo
  echo "== wp-content : $(ls wp-content | tr '\n' ' ')"
  du -sh wp-content/uploads wp-content/languages 2>/dev/null | tr '\n' ' '; echo
  [ -f wp-content/wphb-cache/wphb-cache.php ] && echo "Réglages du cache de pages Hummingbird hors base : wp-content/wphb-cache/wphb-cache.php (recopié par « installe »)"
  echo "== Tâches planifiées de l'abonnement"; crontab -l 2>&1 | grep -v '^#' | head -n 8
  echo "== Chemins en dur dans les thèmes et mu-plugins (wp-content, wp-load, wp-config)"
  grep -rnE "ABSPATH *\. *['\"]/?wp-content|['\"]/wp-content/|wp-load\.php|wp-config\.php" wp-content/themes wp-content/mu-plugins --include='*.php' 2>/dev/null | grep -v '/twenty' | cut -c1-170 | head -n 14
  echo "== Pages d'essai : $(tr '\n' ' ' < "$MIG/pages.txt")"
  ligne "$U/" | tee "$MIG/accueil-avant.txt"
}

b_squelette() { # Bedrock adapté au site, dans le dépôt de travail ; le site en ligne n'est pas touché
  [ -f "$SRC/wp-config.php" ] || { echo "ARRÊT : pas de WordPress classique dans $SRC (BR_SRC=<dossier>)"; return 1; }
  cd "$SRC" || return 1
  url
  if [ -z "${BR_REPO:-}" ]; then
    rm -rf "$R"
    if depot; then
      case $GITDIR in /*) ;; *) GITDIR=$SRC/$GITDIR;; esac
      git clone -q --shared "$GITDIR" "$R" || return 1
    else
      mkdir -p "$R" && git -C "$R" init -q
    fi
  fi
  [ "$(cd "$R" && pwd -P)" != "$(pwd -P)" ] || { echo "ARRÊT : le dépôt de travail ne peut pas être le dossier du site"; return 1; }
  wpd "$SRC" plugin list --fields=name,status,version --format=csv | tail -n +2 | while IFS=, read -r s st v; do
    case $st in must-use|dropin) continue;; esac
    o=0; [ "$(code "https://api.wordpress.org/plugins/info/1.0/$s.json")" = 200 ] && o=1   # présente sur wordpress.org ?
    printf '%s\t%s\t%s\n' "$s" "$v" "$o"
  done > "$MIG/plugins.tsv"
  [ -s "$MIG/plugins.tsv" ] || { echo "ARRÊT : liste des extensions vide (WP-CLI ne joint pas le site)"; return 1; }
  cd "$R" || return 1
  echo "dépôt : $(git log -1 --format=%h 2>/dev/null || echo neuf), branche $(git symbolic-ref --short HEAD 2>/dev/null)"
  rm -rf "$MIG/src"
  sh "$SELF" composer create-project roots/bedrock "$MIG/src" --no-install --no-scripts --no-interaction --no-ansi -q 2>&1 | tail -n 2
  [ -f "$MIG/src/config/application.php" ] || { echo "ARRÊT : create-project roots/bedrock a échoué"; return 1; }
  git rm -rq --ignore-unmatch wp-admin wp-includes wp-content index.php xmlrpc.php 'wp-*.php' license.txt readme.html composer.json composer.lock > /dev/null 2>&1
  rm -rf wp-admin wp-includes wp-content
  cp -a "$MIG/src/." . && rm -rf "$MIG/src"
  $PHP "$BP" squelette "$R" "$SRC" "$MIG/plugins.tsv" "$($PHP -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')" "$(echo "$H" | sed 's/^www\.//; s/\..*//')" || return 1
  mkdir -p web/app/themes web/app/plugins web/app/mu-plugins
  for t in "$SRC"/wp-content/themes/*/; do case $(basename "$t") in twenty*|'*') ;; *) cp -a "${t%/}" web/app/themes/;; esac; done   # sans la barre finale : le cp de BSD copierait le contenu
  while read -r s; do [ -d "$SRC/wp-content/plugins/$s" ] && cp -a "$SRC/wp-content/plugins/$s" web/app/plugins/; done < "$MIG/locales.txt"
  for m in "$SRC"/wp-content/mu-plugins/*; do case $(basename "$m") in wp-toolkit*|'*') ;; *) cp -a "$m" web/app/mu-plugins/;; esac; done
  find web/app -mindepth 2 -name .git -prune -exec rm -rf {} +   # un dépôt dans un thème deviendrait un sous-module
  git add -A . > /dev/null 2>&1   # avant que « installe » ne lie les médias : web/app/uploads/.gitkeep reste suivi
  echo "thèmes : $(ls web/app/themes | tr '\n' ' ')| mu-plugins : $(ls web/app/mu-plugins | tr '\n' ' ')"
  echo "reste du classique à la racine du dépôt : $(git ls-files 2>/dev/null | cut -d/ -f1 | sort -u | grep -vE '^(web|config|composer\.json)$' | tr '\n' ' ')"
  echo "Suite : fichiers de la racine servis par le site à placer sous web/, puis « lance br verrou »"
}

b_verrou() { # composer update dans le dépôt de travail : installe et génère le verrou avec le PHP du site
  cd "$R" || return 1
  if [ ! -f auth.json ] && [ -z "${COMPOSER_AUTH:-}" ]; then
    for a in "$SRC/auth.json" "$HOME/.composer/auth.json" "$HOME/auth.json"; do [ -f "$a" ] && { cp -p "$a" auth.json; chmod 600 auth.json; break; }; done
  fi
  sh "$SELF" composer update --no-dev --no-interaction --no-ansi --no-progress 2>&1 | filtre 30
  if [ -f composer.lock ]; then echo "verrou : $(grep -c '"name":' composer.lock) paquets, cœur $(grep -oE "wp_version = '[^']+" web/wp/wp-includes/version.php 2>/dev/null | cut -d"'" -f2), extensions $(ls web/app/plugins | wc -l | tr -d ' ')"; else echo "KO pas de composer.lock"; fi
}

b_installe() { # [racine] : ce que le dépôt ne porte pas (.env, clés, .htaccess, médias liés, langues, cache), puis composer install
  r=${1:-$DEST}
  [ -f "$r/composer.json" ] && [ -d "$r/web" ] || { echo "ARRÊT : pas de Bedrock dans $r (déploiement Git fait ?)"; return 1; }
  [ "$(cd "$r" && pwd -P)" != "$(cd "$SRC" && pwd -P)" ] || { echo "ARRÊT : $r est le site classique en ligne"; return 1; }
  url; cd "$r" || return 1
  for f in wp-admin wp-includes wp-content index.php xmlrpc.php license.txt readme.html wp-*.php; do   # arbre classique laissé par le premier déploiement automatique
    if [ -e "$f" ] && [ -z "$(git -C "$r" ls-files -- "$f" 2>/dev/null | head -n 1)" ]; then rm -rf "./$f"; printf 'retiré %s ; ' "$f"; fi
  done; echo
  if [ ! -f .env ]; then
    [ -f "$SRC/wp-config.php" ] || { echo "ARRÊT : ni .env ni $SRC/wp-config.php"; return 1; }
    $PHP "$BP" env "$SRC/wp-config.php" .env "$U"
  fi
  [ -f auth.json ] || for a in "$R/auth.json" "$SRC/auth.json" "$HOME/.composer/auth.json"; do [ -f "$a" ] && { cp -p "$a" auth.json; break; }; done
  chmod 600 .env auth.json 2>/dev/null
  if [ ! -f web/.htaccess ]; then
    printf '%s\n' '<IfModule mod_rewrite.c>' 'RewriteEngine On' 'RewriteRule ^app/uploads/.*\.php$ - [F,L]' 'RewriteRule ^wp/(readme\.html|license\.txt)$ - [R=404,L]' 'RewriteRule ^wp-content/(.*)$ /app/$1 [L]' '</IfModule>' '' > web/.htaccess
    cat "$SRC/.htaccess" >> web/.htaccess 2>/dev/null
  fi
  [ "$r" = "$R" ] && [ -d vendor ] || sh "$SELF" composer install --no-dev --no-interaction --no-ansi --no-progress 2>&1 | filtre 4
  m=$SRC/wp-content
  if [ ! -L web/app/uploads ] && [ -d "$m/uploads" ]; then
    if [ -z "$(ls -A web/app/uploads 2>/dev/null | grep -v '^\.gitkeep$')" ]; then rm -rf web/app/uploads && ln -s "$m/uploads" web/app/uploads; else echo "KO web/app/uploads contient déjà des fichiers : médias non liés"; fi
  fi
  [ -d web/app/languages ] || cp -a "$m/languages" web/app/languages 2>/dev/null
  mkdir -p web/wp-content; [ -e web/wp-content/uploads ] || ln -s ../app/uploads web/wp-content/uploads
  if [ -f "$m/wphb-cache/wphb-cache.php" ] && [ ! -f web/app/wphb-cache/wphb-cache.php ]; then mkdir -p web/app/wphb-cache && cp -p "$m/wphb-cache/wphb-cache.php" web/app/wphb-cache/ && echo "réglages du cache de pages Hummingbird recopiés"; fi
  for f in wp-defender-secrets.php advanced-cache.php maintenance.php maintenance smush-webp smush-avif; do   # hors dépôt et hors base (vécu 12/2026)
    [ -e "$m/$f" ] && [ ! -e "web/app/$f" ] || continue
    case $f in smush-*) cp -al "$m/$f" web/app/ 2>/dev/null || cp -a "$m/$f" web/app/;; *) cp -a "$m/$f" web/app/;; esac   # images converties : liens physiques, rien de recopié
    printf 'repris %s ; ' "$f"
  done; echo
  echo "wp-content non repris, à lire : $(ls -A "$m" | grep -vxE 'plugins|themes|mu-plugins|uploads|languages|index\.php|wphb-cache|wp-defender-secrets\.php|advanced-cache\.php|maintenance(\.php)?|smush-(webp|avif)|upgrade.*|cache' | tr '\n' ' ')"
  for p in $(wpd "$SRC" plugin list --status=active --field=name); do [ -e "web/app/plugins/$p" ] || [ -e "web/app/mu-plugins/$p" ] || echo "ABSENT extension active $p"; done
  t=$(wpd "$SRC" theme list --status=active --field=name); [ -z "$t" ] || [ -d "web/app/themes/$t" ] || echo "ABSENT thème actif $t"
  ls -ld .env auth.json web/app/uploads 2>/dev/null | awk '{print $1, $NF}' | tr '\n' ' '; echo
  echo "cœur $(grep -oE "wp_version = '[^']+" web/wp/wp-includes/version.php 2>/dev/null | cut -d"'" -f2) | extensions $(ls web/app/plugins 2>/dev/null | wc -l | tr -d ' ') | langues $(ls web/app/languages 2>/dev/null | wc -l | tr -d ' ')"
}

b_essai() { # [racine] : vraies pages rendues par le Bedrock hors serveur web, face à la version en ligne
  r=${1:-$DEST}
  [ -f "$r/web/index.php" ] && [ -f "$r/.env" ] || { echo "ARRÊT : pas de Bedrock installé dans $r (étape installe)"; return 1; }
  url; pagescles
  while read -r p; do
    $PHP -d memory_limit=256M -d display_errors=1 "$BP" essai "$r" "$p" "$H" "$MIG" 2>&1 > /dev/null | grep -aE '^BEDROCK|Fatal|Parse' | cut -c1-330
    ligne "$U$p"
  done < "$MIG/pages.txt"
  [ "$r" != "$DEST" ] || [ -L "$DEST" ] || [ -s "$D/pages-avant.txt" ] || echo "Avant de changer le dossier racine : « lance pages avant » (relevé du plan du site, comparé après)"
}

b_commit() { # [message] : commit du dépôt de travail, refusé si un fichier sensible est suivi
  cd "$R" || return 1
  git add -A . ':!web/app/uploads' ':!web/wp-content' > /dev/null 2>&1
  s=$(git ls-files | grep -E '(^|/)auth\.json$|(^|/)\.env$|^web/\.htaccess$|^config/local\.php$|wp-defender-secrets\.php$' | tr '\n' ' ')
  [ -z "$s" ] || { echo "ARRÊT : fichiers sensibles suivis : $s(git rm --cached, puis recommencer)"; return 1; }
  echo "racine : $(git ls-files | cut -d/ -f1 | sort -u | tr '\n' ' ')"
  echo "web/app : $(git ls-files web/app | cut -d/ -f3-4 | sort -u | tr '\n' ' ' | cut -c1-400)"
  git -c user.name="${GIT_AUTHOR_NAME:-MAW}" -c user.email="${GIT_AUTHOR_EMAIL:-maw@localhost}" commit -q -m "${1:-feat: passage du site en Bedrock}" && git log -1 --format='%h %s'
}

b_colis() { # marque | fin | [fichier…] : transfert vers le poste par un dossier du site réservé à une adresse IP
  url
  case ${1:-} in
    fin) rm -rf "$WEB"/dl-*; rm -f "$MIG/marque"; echo "dossiers de transfert restants : $(ls -d "$WEB"/dl-* 2>/dev/null | wc -l | tr -d ' ')"; return;;
    marque) m=$(head -c 9 /dev/urandom | od -An -tx1 | tr -d ' \n'); echo "$m" > "$MIG/marque"
      echo "Depuis le poste : curl -s -o /dev/null '$U/?akyos-colis=$m'   puis « br colis [fichier…] »"; return;;
  esac
  m=$(cat "$MIG/marque" 2>/dev/null); [ -n "$m" ] || { echo "ARRÊT : d'abord « br colis marque »"; return 1; }
  ip=$(grep -a "akyos-colis=$m" "${MAJ_LOG:-$HOME/logs/access_ssl_log}" 2>/dev/null | tail -n 1 | awk '{print $1}')
  [ -n "$ip" ] || { echo "ARRÊT : appel du poste introuvable dans le journal du site (MAJ_LOG=<journal>)"; return 1; }
  d=$(pwd)/$WEB/dl-$m; mkdir -p "$d"; printf 'Require ip %s\n' "$ip" > "$d/.htaccess"
  if [ $# -eq 0 ]; then   # sans fichier : les commits du dépôt de travail
    b=$(git -C "$R" symbolic-ref --short HEAD)
    if git -C "$R" rev-parse -q --verify "origin/$b" > /dev/null; then g="origin/$b..$b"; else g=$b; fi
    git -C "$R" bundle create "$d/depot.bundle" "$g" 2>&1 | tail -n 1
  else
    cp -p "$@" "$d/"
  fi
  for f in "$d"/*; do   # la restriction se prouve sur les fichiers eux-mêmes : .htaccess répond 403 même sans elle, et nginx peut servir un fichier statique sans la lire
    c=$(code "$U/dl-$m/$(basename "$f")")
    [ "$c" = 403 ] || { rm -rf "$WEB"/dl-*; echo "ARRÊT : $(basename "$f") répond $c depuis le serveur au lieu de 403, la restriction par adresse n'est pas appliquée ici. Dossier de transfert supprimé."; return 1; }
  done
  for f in "$d"/*; do echo "$U/dl-$m/$(basename "$f") sha256=$( (sha256sum "$f" 2>/dev/null || shasum -a 256 "$f") | cut -d' ' -f1) $(wc -c < "$f" | tr -d ' ') octets"; done
  echo "depuis le serveur : 403 sur chaque fichier, adresse autorisée $ip. Après le téléchargement : « br colis fin »"
}

b_apres() { # contrôles HTTP après un changement de dossier racine
  url; pagescles; z=$(date +%s); i=0
  while [ $i -lt 20 ] && [ "$(code "$U/wp/wp-includes/css/dashicons.min.css?zz=$z$i")" != 200 ]; do i=$((i + 1)); sleep "${MAJ_PAUSE:-3}"; done
  if [ $i -lt 20 ]; then echo "Bedrock servi (/wp/wp-includes répond)"; else echo "KO /wp/wp-includes ne répond pas : Bedrock n'est pas servi"; fi
  while read -r p; do ligne "$U$p"; done < "$MIG/pages.txt"
  [ -s "$MIG/accueil-avant.txt" ] && sed 's/^EN LIGNE/AVANT   /' "$MIG/accueil-avant.txt"
  echo "REST $(get "$U/?rest_route=/&zz=$z" | grep -c '"namespaces"') | wp-login $(code "$U/wp/wp-login.php") | plan du site $(code "$U/sitemap.xml") $(code "$U/wp-sitemap.xml") | robots $(code "$U/robots.txt")"
  for u in "$HOME/httpdocs/web/app/uploads" "$DEST/web/app/uploads" "$SRC/wp-content/uploads"; do [ -d "$u" ] && break; done
  img=$(cd "$u" 2>/dev/null && find -L . -type f \( -name '*.jpg' -o -name '*.png' \) 2>/dev/null | head -n 1 | sed 's#^\./##')
  [ -n "$img" ] && echo "image /app/uploads $(code "$U/app/uploads/$img") | /wp-content/uploads $(code "$U/wp-content/uploads/$img")"
  for f in readme.html license.txt; do [ "$(code "$U/wp/$f")" = 200 ] && echo "KO /wp/$f répond 200 : à fermer dans web/.htaccess"; done
  echo "erreurs PHP de l'heure : $(tail -n 400 "${MAJ_ERRLOG:-$HOME/logs/error_log}" 2>/dev/null | grep "$(date '+%b %d %H')" | grep -ci fatal)"
  if [ -s "$D/pages-avant.txt" ]; then echo "Suite : « lance pages », comparé au relevé d'avant ($(wc -l < "$D/pages-avant.txt" | tr -d ' ') adresses)"; else echo "Pas de relevé « pages avant » : la comparaison s'arrête aux pages d'essai"; fi
}

b_remontee() { # [ecrire | fin] : le Bedrock de ~/bedrock monte dans ~/httpdocs par liens physiques, le classique part en httpdocs_legacy_<date>
  n=$HOME/httpdocs; l=$HOME/httpdocs_legacy_$JOUR
  if [ "${1:-}" = fin ]; then   # après : dossier racine httpdocs/web, « br apres », git-path /httpdocs
    [ -d "$n/web/wp" ] && [ -d "$DEST" ] && [ ! -L "$DEST" ] || { echo "ARRÊT : rien à finir"; return 1; }
    mv "$DEST" "${DEST}_old_$JOUR" && ln -s "$n" "$DEST" && echo "$DEST est un lien vers $n (PHP garde l'ancien chemin 2 min). À supprimer au nettoyage : le lien et ${DEST}_old_$JOUR"
    return
  fi
  [ -f "$n/wp-config.php" ] && [ -d "$DEST/web/wp/wp-includes" ] && [ -L "$DEST/web/app/uploads" ] || { echo "ARRÊT : il faut le classique dans $n et le Bedrock installé dans $DEST, médias liés"; return 1; }
  [ ! -e "$l" ] || { echo "ARRÊT : $l existe déjà"; return 1; }
  if [ "${1:-}" != ecrire ]; then
    echo "Prévu : médias ($(du -sh "$n/wp-content/uploads" | cut -f1)) déplacés dans web/app/uploads ; $n devient $l ; $DEST recopié en liens physiques dans $n."
    echo "Avant : project_db_backup, et le dossier racine du site doit être $(basename "$DEST")/web. Puis : br remontee ecrire"
    echo "Retour arrière : dossier racine $(basename "$DEST")/web ; mv $n ${n}_rate ; mv $l $n ; médias remis dans $n/wp-content/uploads"
    return
  fi
  url   # .env et auth.json vont entrer dans httpdocs : il ne doit plus être le dossier servi
  [ "$(code "$U/wp/wp-includes/css/dashicons.min.css?zz=$(date +%s)")" = 200 ] || { echo "ARRÊT : le site ne sert pas $(basename "$DEST")/web (/wp/wp-includes ne répond pas). Changer d'abord le dossier racine, sinon .env et auth.json seraient servis."; return 1; }
  cd "$HOME" &&
    rm "$DEST/web/app/uploads" && mv "$n/wp-content/uploads" "$DEST/web/app/uploads" &&
    ln -s "$DEST/web/app/uploads" "$n/wp-content/uploads" &&
    mv "$n" "$l" && mkdir -m 755 "$n" && cp -al "$DEST/." "$n/" &&
    rm -rf "$n/web/app/uploads" && mv "$DEST/web/app/uploads" "$n/web/app/uploads" &&
    ln -s "$n/web/app/uploads" "$DEST/web/app/uploads" && ln -sfn "$n/web/app/uploads" "$l/wp-content/uploads" ||
    { echo "ARRÊT : remontée interrompue, lire l'état : ls -la $HOME $n $DEST/web/app"; return 1; }
  echo "médias : $(find "$n/web/app/uploads" -type f | wc -l | tr -d ' ') fichiers dans $n/web/app/uploads"
  ls -ld "$n" "$n/.env" "$n/web/app/uploads" "$n/web/wp-content/uploads" "$l/wp-content/uploads" 2>&1 | awk '{print $1, $3, $4, $9, $10, $11}'
  b_essai "$n"
  echo "Suite : dossier racine httpdocs/web, « br apres », git-path /httpdocs, « br remontee fin », puis « br medias » depuis $n"
}

b_medias() { # [ecrire] : adresses et chemins des médias, wp-content -> app, dans le bon ordre ; sans argument, essai à blanc
  [ "$BEDROCK" = 1 ] || { echo "ARRÊT : à lancer depuis la racine du Bedrock en ligne"; return 1; }
  url; dry=--dry-run; [ "${1:-}" = ecrire ] && dry=
  p=$(w db prefix); a=$(pwd -P)
  s="--all-tables --precise --report-changed-only --skip-tables=${p}defender_lockout_log $dry"
  rr() { echo "== $1 : $(w search-replace "$1" "$2" $s | grep -vE '^(Table|Success)' | tr '\t' ':' | tr '\n' ' ')"; }
  rr "$a/wp-content/" "$a/web/app/"                     # chemin absolu d'abord, sinon il devient <racine>/app/uploads/
  rr '/wp-content/uploads/' '/app/uploads/'
  rr '\/wp-content\/uploads\/' '\/app\/uploads\/'
  rr 'wp-content%2Fuploads%2F' 'app%2Fuploads%2F'
  rr 'wpmudev.com/app/uploads/' 'wpmudev.com/wp-content/uploads/'   # adresses de WPMU DEV prises par la règle générale : remises
  if [ -z "$dry" ]; then
    w db query "UPDATE ${p}options SET option_value = '$U/wp' WHERE option_name = 'siteurl'" > /dev/null   # par SQL : « option update » n'écrit rien quand WP_SITEURL est défini
    w rewrite flush > /dev/null   # les règles gardées en base (Smush) portent encore l'ancien chemin
    w cache flush > /dev/null; w eval 'do_action("wphb_clear_page_cache");'
  else
    echo "(essai à blanc : rien d'écrit, la dernière règle ne compte qu'après les autres. Écrire : br medias ecrire)"
  fi
  b=$(basename "$a")
  w db query "SELECT CONCAT('siteurl en base : ', option_value) FROM ${p}options WHERE option_name = 'siteurl'; SELECT CONCAT('guid restants : ', COUNT(*)) FROM ${p}posts WHERE guid LIKE '%/wp-content/uploads/%'; SELECT CONCAT('contenus publiés restants : ', COUNT(*)) FROM ${p}posts WHERE post_status = 'publish' AND post_content LIKE '%wp-content/uploads%'; SELECT CONCAT('chemins faux restants : ', COUNT(*)) FROM ${p}postmeta WHERE meta_value LIKE '%$b/app/%' OR meta_value LIKE '%$b/wp-content/%'" --skip-column-names | tr '\n' ' '; echo
}

case ${1:-} in
  audit|squelette|verrou|installe|essai|commit|colis|apres|remontee|medias) c=$1; shift; "b_$c" "$@";;
  *) echo "Étapes br : audit | squelette | verrou | installe [racine] | essai [racine] | commit [message] | colis marque|fin|[fichier…] | apres | remontee [ecrire|fin] | medias [ecrire]"; exit 1;;
esac
