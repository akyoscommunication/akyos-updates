#!/bin/sh
# Mise à jour annuelle WordPress (skill wp-maj) : les étapes déterministes, une étape = un appel, sortie courte.
# Sur le serveur, depuis la racine du site :   cd httpdocs && sh ~/.akyos-maj/maj.sh <étape>
# Étape longue (l'hébergeur coupe à 60 s) :    sh ~/.akyos-maj/maj.sh lance <étape>   puis   sh ~/.akyos-maj/maj.sh suivi
# POSIX sh seulement (pas de bash partout). Contrôle local : sh check.sh
set -u
ICI=$(cd "$(dirname "$0")" && pwd)
SELF=$ICI/$(basename "$0")
D=$HOME/.akyos-maj
mkdir -p "$D" && chmod 700 "$D"   # copies d'extensions, dépôt de travail, pages lues : au seul compte du site
UA='Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36'
# PHP : celui du site quand MAW passe par l'hébergeur (PHP_BIN), sinon le plus haut de Plesk
PHP=${PHP:-${PHP_BIN:-$(ls -d /opt/plesk/php/*/bin/php 2>/dev/null | sort -V | tail -n 1)}}
PHP=${PHP:-php}
if [ -z "${WP:-}" ]; then
  if [ -f /usr/local/bin/wp ]; then WP="$PHP -d memory_limit=512M -d display_errors=0 /usr/local/bin/wp"; else WP=$(command -v wp || echo wp); fi
fi
if [ -f web/wp/wp-load.php ]; then BEDROCK=1; WP="$WP --path=web/wp"; C=web/app; WEB=web; else BEDROCK=0; C=wp-content; WEB=.; fi

w() { $WP --skip-plugins=false --skip-themes=false "$@" 2>/dev/null; }   # WP Toolkit saute extensions et thèmes sans cela
ws() { $WP --skip-plugins --skip-themes "$@" 2>/dev/null; }              # tant que le site n'est pas sûr
dit() { echo "$*"; echo "$*" >> "$D/fait"; }
get() { curl -s -m "${MAJ_TIMEOUT:-40}" -A "$UA" "$@" 2>/dev/null; }
coeur_dispo() { w core check-update --fields=version --format=csv | tail -n +2 | sort -V | tail -n 1; }   # vide = cœur à jour

url() {
  [ -n "${MAJ_URL:-}" ] && echo "$MAJ_URL" > "$D/url"
  [ -s "$D/url" ] || w option get home > "$D/url"
  U=$(sed 's#/*$##' "$D/url" | head -n 1)
  H=$(echo "$U" | sed -E 's#^https?://##; s#/.*##')
  [ -n "$U" ] || { echo "ARRÊT : adresse du site introuvable. Lancer depuis la racine du site ; si WP-CLI ne joint pas la base ici, passer MAJ_URL=https://… ou project_hosting wp-cli."; exit 1; }
}

# Dépôt du site : .git sur place, sinon dépôt nu de Plesk (~/git/*.git, arbre de travail = ici)
# ponytail: premier dépôt trouvé ; abonnement à plusieurs dépôts → MAJ_GIT=<chemin du bon>
depot() {
  [ -n "${GITDIR:-}" ] && return 0
  if [ -d .git ]; then GITDIR=.git; return 0; fi
  for g in ${MAJ_GIT:-} "$HOME"/git/*.git "$HOME"/git/*; do [ -f "$g/HEAD" ] && { GITDIR=$g; return 0; }; done
  return 1
}
suivi_git() { depot && [ -n "$(git --git-dir="$GITDIR" --work-tree=. ls-files -- "$@" 2>/dev/null | head -n 1)" ]; }

# Accueil sans cache : 0 s'il tient. Casse = pas 200, erreur PHP affichée, ou page réduite de moitié.
accueil() {
  A_CODE=$(get -L --max-redirs 3 -o "$D/accueil.html" -w '%{http_code}' "$U/?zz=$(date +%s)")
  A_TAILLE=$(wc -c < "$D/accueil.html" 2>/dev/null | tr -d ' ')
  if [ "${A_CODE:-000}" != 200 ]; then RAISON="accueil en ${A_CODE:-000}"; return 1; fi
  if grep -qiE 'Fatal error|Parse error|critical error on (this|your) website|erreur critique sur (ce|votre) site' "$D/accueil.html"; then RAISON="erreur PHP affichée sur l'accueil"; return 1; fi
  if [ "${REF:-0}" -gt 0 ] && [ "${A_TAILLE:-0}" -lt $((REF / 2)) ]; then RAISON="accueil réduit de moitié ($A_TAILLE octets, $REF avant)"; return 1; fi
  return 0
}

c_lance() {
  [ $# -gt 0 ] || { echo "lance <étape>"; return 1; }
  : > "$D/journal"
  S=$(command -v setsid || true)   # sans setsid, l'hébergeur tue le processus à la fin de l'appel
  ($S nohup sh -c 'sh "$0" "$@"; echo FIN' "$SELF" "$@" > "$D/journal" 2>&1 < /dev/null &)
  echo "lancé : $* — lire par « suivi »"
}

c_suivi() { # attend la fin 45 s au plus, puis montre la fin du journal
  i=0
  while [ $i -lt 9 ] && ! grep -qx FIN "$D/journal" 2>/dev/null; do sleep "${MAJ_PAUSE:-5}"; i=$((i + 1)); done
  tail -n "${1:-50}" "$D/journal"
  grep -qx FIN "$D/journal" || echo "(en cours : relancer suivi)"
}

c_etat() {
  url
  core=$(w core version)
  [ -n "$core" ] || { echo "ARRÊT : WP-CLI ne répond pas ici (racine du site ? base joignable ?) : project_hosting wp-cli."; return 1; }
  w plugin list --fields=name,status,version,update_version --format=csv | tail -n +2 > "$D/plugins.csv"
  w theme list --fields=name,status,version,update_version --format=csv | tail -n +2 > "$D/themes.csv"
  if [ ! -f "$D/depart" ]; then   # photo de départ, une seule fois : sert à « fin » et à « nettoyage »
    echo "$core" > "$D/depart"; cp "$D/plugins.csv" "$D/plugins-depart.csv"
    ls -A "$HOME" . 2>/dev/null | grep -vx '.akyos-maj' > "$D/ls-depart"
  fi
  nc=$(coeur_dispo)
  echo "SITE $U | $([ "$BEDROCK" = 1 ] && echo Bedrock || echo 'WordPress classique') | cœur $core${nc:+ ($nc disponible)}"
  php=$(get -I "$U/" | tr -d '\r' | sed -n 's/^[Xx]-[Pp]owered-[Bb]y: *//p' | head -n 1)
  echo "PHP du site : ${php:-non exposé (project_hosting wp-cli eval 'echo PHP_VERSION;')} | installés : $(ls /opt/plesk/php 2>/dev/null | tr '\n' ' ')| script : $("$PHP" -r 'echo PHP_VERSION;' 2>/dev/null)"
  echo "THÈME actif : $(awk -F, '$2=="active"{print $1" "$3} $2=="parent"{p=" (parent "$1" "$3")"} END{printf "%s", p}' "$D/themes.csv" | tr '\n' ' ')"
  echo "MISES À JOUR : $(awk -F, '$4!=""' "$D/plugins.csv" | wc -l | tr -d ' ') extension(s), $(awk -F, '$4!=""' "$D/themes.csv" | wc -l | tr -d ' ') thème(s)"
  awk -F, '$4!=""{print "  plugin "$1" "$3" -> "$4" ("$2")"}' "$D/plugins.csv"
  awk -F, '$4!=""{print "  theme "$1" "$3" -> "$4" ("$2")"}' "$D/themes.csv"
  pile=''
  for p in wpmu-dev-dashboard wp-defender wp-hummingbird wp-smush-pro akyos-updates; do
    l=$(grep "^$p," "$D/plugins.csv"); pile="$pile$p $(echo "${l:-,absent,}" | awk -F, '{print $2" "$3}') | "
  done
  echo "PILE : $pile"
  r=$(grep -E '^(autoptimize|imsanity|webp-converter-for-media|wordfence|really-simple-ssl|wp-super-cache|w3-total-cache|litespeed-cache|imagify|shortpixel-image-optimiser|ewww-image-optimizer|aky-gdpr),' "$D/plugins.csv" | awk -F, '{printf "%s (%s) ", $1, $2}')
  [ -n "$r" ] && echo "À RETIRER : $r"
  r=$(grep -E '^(wpmu-dev-seo|wpmudev-updates),' "$D/plugins.csv" | awk -F, '{printf "%s (%s) ", $1, $2}')
  [ -n "$r" ] && echo "DOUBLON WPMU (ancien dossier posé à la main) : $r→ ref/pile-wpmu.md"
  if depot; then
    echo "DÉPÔT : $GITDIR$(suivi_git composer.lock && echo ' | composer.lock suivi')$([ -f composer.json ] && echo ' | composer.json présent')"
    t=$(git --git-dir="$GITDIR" --work-tree=. ls-files 2>/dev/null | grep -E '(^|/)(auth\.json|wp-config\.php|\.env)$' | tr '\n' ' ')
    [ -n "$t" ] && echo "SUIVIS À TORT par Git : $t→ ref/depot-git.md"
  else
    echo "DÉPÔT : aucun sur le serveur$([ -f composer.json ] && echo ' | composer.json présent')"
  fi
  s=$(ls -d "$WEB"/auth.json "$WEB"/.env "$WEB"/*.sql "$WEB"/*.zip "$WEB"/*.tar.gz "$C"/themes/*/auth.json "$C"/themes/*/utils/auth.json 2>/dev/null | grep -v maw-backup- | tr '\n' ' ')
  [ -n "$s" ] && echo "FICHIERS SENSIBLES dans la racine web (à sortir tout de suite) : $s"
  if accueil; then echo "HTTP : accueil 200 ($A_TAILLE octets) | connexion $(get -o /dev/null -w '%{http_code}' "$U/wp-login.php") | langue $(grep -oE '<html[^>]*lang="[^"]+"' "$D/accueil.html" | grep -oE '[a-zA-Z-]+"$' | tr -d '"')"
  else echo "HTTP : $RAISON (vu du serveur)"; fi
}

c_piratage() {
  url; n=0
  o=$($WP --skip-plugins --skip-themes core verify-checksums 2>&1 | grep -E "doesn't verify|should not exist" | sed 's/^Warning: //')
  [ -n "$o" ] && { n=$((n + 1)); echo "== Cœur : $(echo "$o" | wc -l | tr -d ' ') fichier(s) modifié(s) ou en trop"; echo "$o" | head -n 12; }
  o=$(ws plugin verify-checksums --all --format=csv | tail -n +2 | grep -viE 'readme\.(txt|md)')
  [ -n "$o" ] && { n=$((n + 1)); echo "== Extensions : $(echo "$o" | wc -l | tr -d ' ') fichier(s) modifié(s) ou en trop"; echo "$o" | head -n 12; }
  o=$(find "$C/uploads" -type f \( -name '*.php*' -o -name '*.phtml' -o -name '*.phar' \) -size +100c 2>/dev/null | head -n 15)
  [ -n "$o" ] && { n=$((n + 1)); echo "== PHP dans les médias"; echo "$o"; }
  P='(eval|assert|create_function)[[:space:]]*\([[:space:]]*(base64_decode|gzinflate|gzuncompress|str_rot13|strrev|\$_(POST|GET|REQUEST|COOKIE)\[)|(base64_decode|gzinflate|str_rot13)[[:space:]]*\([[:space:]]*\$_(POST|GET|REQUEST|COOKIE)|\\x65\\x76\\x61\\x6c'
  o=$(grep -rIlE --include='*.php' "$P" "$C/mu-plugins" "$C/themes" "$C/plugins" "$C/uploads" "$WEB"/*.php 2>/dev/null | head -n 15)
  [ -n "$o" ] && { n=$((n + 1)); echo "== Code obscurci (à lire : des extensions saines en ont)"; echo "$o"; }
  connus='wp-admin|wp-content|wp-includes|wp|app|index\.php|xmlrpc\.php|wp-(activate|blog-header|comments-post|config|config-sample|cron|links-opml|load|login|mail|settings|signup|trackback)\.php|licen[sc]e\.txt|readme\.html|\.htaccess|\.user\.ini|php\.ini|robots\.txt|ads\.txt|favicon\.ico|\.well-known|error_log|\.maintenance|wp-cli\.yml|cgi-bin|\.git.*|composer\.(json|lock)|vendor|google[0-9a-f]+\.html|BingSiteAuth\.xml|maw-backup-.*\.sql'
  o=$(ls -A "$WEB" | grep -vxE "$connus" | tr '\n' ' ')
  [ -n "$o" ] && { n=$((n + 1)); echo "== Racine web, hors WordPress : $o"; }
  if depot; then
    o=$(git --git-dir="$GITDIR" --work-tree=. status --porcelain 2>/dev/null | grep -E '^( M|\?\?)' | grep -vE 'uploads/|/cache/|\.env|/languages/|/upgrade/' | head -n 15)
    [ -n "$o" ] && { n=$((n + 1)); echo "== Écarts avec le dépôt (modifié ou non suivi)"; echo "$o"; }
  fi
  echo "MU-PLUGINS : $(ls "$C/mu-plugins" 2>/dev/null | tr '\n' ' ')| DROP-INS : $(ls "$C"/*.php 2>/dev/null | sed 's#.*/##' | grep -vx 'index.php' | tr '\n' ' ')(sains : advanced-cache.php, object-cache.php)"
  o=$(grep -nHE 'auto_(prepend|append)_file|base64_decode|eval[[:space:]]*\(|gzinflate|RewriteRule[^#]*https?://|RewriteCond.*HTTP_(REFERER|USER_AGENT).*(google|bing|yahoo)|ErrorDocument[[:space:]]+404[[:space:]]+https?://' "$WEB/.htaccess" .htaccess "$WEB/.user.ini" .user.ini "$WEB/index.php" "$WEB/wp-config.php" wp-config.php 2>/dev/null | grep -vF -e '%{HTTP_HOST}' -e "$H" | sed 's#^\./##' | sort -u | cut -c1-200 | head -n 10)
  [ -n "$o" ] && { n=$((n + 1)); echo "== .htaccess, .user.ini, index.php, wp-config.php"; echo "$o"; }
  [ "$(wc -c < "$WEB/index.php" 2>/dev/null | tr -d ' ')" -gt 1000 ] 2>/dev/null && { n=$((n + 1)); echo "== index.php anormalement gros"; }
  echo "PHP modifiés depuis 10 jours, par dossier : $(find "$WEB" -name '*.php' -mtime -10 -not -path '*/uploads/*' -not -path '*/cache/*' 2>/dev/null | awk -F/ '{print $2"/"$3"/"$4}' | sort | uniq -c | sort -rn | head -n 6 | awk '{printf "%s×%s  ", $1, $2}')"
  o=$(ws eval-file "$ICI/outils.php" piratage)
  echo "$o" | grep -v '^!' ; s=$(echo "$o" | grep -c '^!'); [ "$s" -gt 0 ] && { n=$((n + s)); echo "$o" | grep '^!' | sed 's/^!/== /'; }
  # Trois visiteurs, depuis le serveur (jamais depuis le poste : Defender bannit le faux Googlebot 5 min)
  i=$(grep -oE "href=[\"']$U/[^\"'#?[:space:]]+/[\"']" "$D/accueil.html" 2>/dev/null | sed -E "s/^href=.//; s/.\$//" | sort -u | head -n 1)
  for p in "$U/" $i; do
    l=''
    for a in "$UA" 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1' 'Mozilla/5.0 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)'; do
      c=$(curl -s -m 30 -A "$a" -o "$D/v.html" -w '%{http_code} %{redirect_url}' "$p?zz=$(date +%s)" 2>/dev/null)
      l="$l| $c $(wc -c < "$D/v.html" | tr -d ' ') o, $(grep -oE "<script[^>]+src=[\"'](https?:)?//[^/\"']+" "$D/v.html" | sed -E "s#.*//##" | grep -vF "$H" | sort -u | wc -l | tr -d ' ') hôte(s) de script tiers "
    done
    echo "HTTP $p (navigateur | mobile | Googlebot) $l"
  done
  echo "  → mêmes code, taille et hôtes attendus ; Googlebot seul en 403 = détection des faux robots de Defender (blocage du serveur 5 min, « maj » attend)"
  [ "$n" -eq 0 ] && echo "PIRATAGE : aucun signe relevé par le script" || echo "PIRATAGE : $n section(s) « == » à lire avant de conclure"
}

# Une extension ou un thème : copie, mise à jour, accueil, retour arrière si l'accueil casse
un() { # $1 plugin|theme  $2 slug  $3 version de départ  [$4 archive zip à installer à la place de la mise à jour]
  [ -n "$2" ] || return 0
  case $2 in .*|*/*) dit "ARRÊT : nom d'extension ou de thème invalide « $2 »"; return 1;; esac   # il sert à un rm -rf
  dir=$C/${1}s/$2
  if suivi_git "$dir"; then dit "DÉPÔT $1 $2 $3 : suivi par Git, à mettre à jour dans le dépôt"; return 0; fi
  if [ "$1" = theme ] && grep -qiE '^[[:space:]*]*Template:' "$dir/style.css" 2>/dev/null; then dit "LAISSÉ theme $2 : thème enfant, jamais écrasé"; return 0; fi
  rm -rf "$D/avant"; [ -d "$dir" ] && cp -a "$dir" "$D/avant"
  if [ -n "${4:-}" ]; then quoi="install $4 --force"; else quoi="update $2"; fi   # ponytail: chemin d'archive sans espace
  msg=$($WP --skip-plugins=false --skip-themes=false "$1" $quoi 2>&1 | grep -E '^(Error|Warning)' | head -n 1 | cut -c1-160)
  if accueil; then
    new=$(w "$1" get "$2" --field=version)
    if [ "$new" = "$3" ]; then dit "INCHANGÉ $1 $2 $3 : ${msg:-aucune version installée (licence ?)}"; else dit "OK $1 $2 $3 -> $new"; fi
    return 0
  fi
  r=$RAISON
  if [ -d "$D/avant" ]; then rm -rf "$dir" && cp -a "$D/avant" "$dir"; else $WP "$1" install "$2" --version="$3" --force > /dev/null 2>&1; fi
  if accueil; then dit "RETOUR $1 $2 remis en $3 : $r après sa mise à jour"; return 0; fi
  if [ "$1" = plugin ]; then
    $WP plugin deactivate "$2" > /dev/null 2>&1
    if accueil; then dit "DÉSACTIVÉ plugin $2 (remis en $3) : $r, même après retour arrière"; return 0; fi
  fi
  dit "ARRÊT : $RAISON après $1 $2, retour arrière sans effet. À reprendre à la main."
  return 1
}

c_maj() {
  url; n=0
  until accueil; do   # 403 : blocage Defender de 5 min après le contrôle Googlebot, on attend
    n=$((n + 1))
    if [ "$A_CODE" != 403 ] || [ $n -gt 10 ]; then dit "ARRÊT avant toute mise à jour : $RAISON, vu du serveur. Rien n'a été modifié."; return 1; fi
    sleep "${MAJ_PAUSE:-30}"
  done
  REF=$A_TAILLE
  if [ "$BEDROCK" = 1 ]; then
    w plugin list --update=available --fields=name,version,update_version --format=csv | tail -n +2 | awk -F, '{print "DÉPÔT plugin "$1" "$2" -> "$3" : Bedrock, par Composer dans le dépôt"}' | while read -r l; do dit "$l"; done
    w theme list --update=available --fields=name,version,update_version --format=csv | tail -n +2 | awk -F, '{print "DÉPÔT theme "$1" "$2" -> "$3" : Bedrock, dans le dépôt"}' | while read -r l; do dit "$l"; done
  else
    old=$(w core version)
    if [ -n "$(coeur_dispo)" ]; then
      if suivi_git wp-includes/version.php; then dit "DÉPÔT cœur $old : suivi par Git, à mettre à jour dans le dépôt"
      else
        $WP core update > /dev/null 2>&1; w core update-db > /dev/null
        if accueil; then dit "OK cœur $old -> $(w core version)"
        else
          r=$RAISON; $WP core update --version="$old" --force > /dev/null 2>&1
          if accueil; then dit "RETOUR cœur remis en $old : $r après sa mise à jour"; else dit "ARRÊT : $RAISON, cœur remis en $old sans effet. À reprendre à la main."; return 1; fi
        fi
      fi
    fi
    for k in plugin theme; do
      w $k list --update=available --fields=name,version --format=csv | tail -n +2 > "$D/liste.csv"
      while IFS=, read -r s v <&3; do un $k "$s" "$v" || return 1; done 3< "$D/liste.csv"
    done
  fi
  w core update-db > /dev/null
  t=$({ $WP language core update; $WP language plugin update --all; $WP language theme update --all; } 2>&1 | grep -oE 'Updated [0-9]+/' | grep -oE '[0-9]+' | awk '{s += $1} END {print s + 0}')
  dit "TRADUCTIONS $t mise(s) à jour"
  rm -rf "$D/avant"
  if accueil; then echo "ACCUEIL 200 après les mises à jour"; else dit "ARRÊT : $RAISON après les traductions"; return 1; fi
}

adresse() { case $1 in http://*|https://*) return 0;; esac; return 1; }   # tout autre argument serait lu par curl comme une option

c__page() { # code, titre, adresse d'une page lue sans cache
  adresse "$1" || return 0
  f="$D/p.$$"
  case $1 in *\?*) q='&';; *) q='?';; esac
  c=$(get -o "$f" -w '%{http_code}' "$1${q}zz=$$")
  printf '%s\t%s\t%s\n' "${c:-000}" "$(tr '\n' ' ' < "$f" 2>/dev/null | grep -oE '<title[^>]*>[^<]*' | head -n 1 | sed -E 's/<title[^>]*>//' | cut -c1-80)" "$1"
  rm -f "$f"
}

plan() { # adresses du plan du site → $D/plan.txt ; type très nombreux (plus de 300) : une adresse sur 50, sauf pages et articles
  for sm in sitemap.xml wp-sitemap.xml sitemap_index.xml; do
    get -L "$U/$sm" | grep -o '<loc>[^<]*' | sed 's/<loc>//; s/&amp;/\&/g' > "$D/sm.txt"
    [ -s "$D/sm.txt" ] && break
  done
  while read -r l <&3; do
    case $l in
      *.xml|*.xml\?*)
        case $l in "http://$H/"*|"https://$H/"*) ;; *) continue;; esac   # un plan hébergé ailleurs n'est pas lu
        get -L "$l" | grep -o '<loc>[^<]*' | sed 's/<loc>//; s/&amp;/\&/g' > "$D/sub.txt"
        case $l in *page*|*post-sitemap*|*posts-post*) cat "$D/sub.txt";; *) if [ "$(wc -l < "$D/sub.txt")" -gt 300 ]; then awk 'NR % 50 == 1' "$D/sub.txt"; else cat "$D/sub.txt"; fi;; esac;;
      *) echo "$l";;
    esac
  done 3< "$D/sm.txt" > "$D/plan.tmp"
  w eval-file "$ICI/outils.php" archives >> "$D/plan.tmp"   # ce que le plan ne liste pas : archives des types de contenu, recherche, auteur
  # seulement le site lui-même, sans espace ni guillemet : ces adresses viennent du site, elles partent en arguments de curl
  sort -u "$D/plan.tmp" | grep -E "^https?://$H(/[^[:space:]\"'\\\\]*)?\$" > "$D/plan.txt"
  n=$(sort -u "$D/plan.tmp" | grep -c .); m=$(grep -c . "$D/plan.txt"); [ "$n" -eq "$m" ] || echo "PLAN : $((n - m)) adresse(s) hors de $H ou mal formées, non testées"
}

c_pages() { # [avant] : garde la photo ; sans argument : teste, et compare à « avant » s'il existe
  url; plan
  e=${1:-apres}
  [ -s "$D/plan.txt" ] || { echo "KO plan du site introuvable (sitemap.xml, wp-sitemap.xml, sitemap_index.xml)"; return 1; }
  xargs -P 3 -n 1 sh "$SELF" _page < "$D/plan.txt" > "$D/pages-$e.txt"
  ko=$(grep -cvE '^(200|301|302)	' "$D/pages-$e.txt")
  grep -vE '^(200|301|302)	' "$D/pages-$e.txt" | awk -F'\t' '{print "KO "$1" "$3}' | head -n 25
  if [ "$e" != avant ] && [ -f "$D/pages-avant.txt" ]; then
    awk -F'\t' 'NR == FNR {a[$3] = $1 "\t" $2; next} ($3 in a) && a[$3] != $1 "\t" $2 {print "CHANGÉ " $3 " : " a[$3] " → " $1 "\t" $2}' "$D/pages-avant.txt" "$D/pages-$e.txt" | head -n 25
  fi
  echo "PAGES ($e) : $(wc -l < "$D/pages-$e.txt" | tr -d ' ') adresses testées sans cache, $ko en écart"
}

c__asset() { adresse "$1" || return 0; c=$(get -o /dev/null -w '%{http_code} %{content_type}' "$1"); echo "$c $1"; }

c_front() { # étape 2 (wp-load, cache des pages de connexion, Delay JS) et étape 6 sans navigateur (assets, styles, langue)
  url
  if [ "$BEDROCK" = 1 ]; then
    o=$(grep -RInE --include='*.php' "require(_once)?[[:space:]]*\(?[[:space:]]*['\"](\.\./)+wp-load\.php" web/app/themes web/app/plugins 2>/dev/null | grep -v '/wp/wp-load' | cut -c1-160 | head -n 10)
    if [ -n "$o" ]; then echo "KO wp-load en chemin relatif (500 vide sous Bedrock) :"; echo "$o"; else echo "OK wp-load"; fi
  fi
  ok=0
  for p in "$U/wp-login.php" $(w eval-file "$ICI/outils.php" connexion); do
    get -o /dev/null "$p"   # l'en-tête ne sort qu'en GET, à la deuxième requête
    h=$(get -o /dev/null -D - "$p" | tr -d '\r' | grep -iE '^(hummingbird-cache|cache-control):' | tr '\n' ' ')
    case $h in *[Ss]erved*|*max-age=3600*) echo "KO cache $p : $h";; *) ok=$((ok + 1));; esac
  done
  echo "CACHE : $ok page(s) de connexion ou de compte hors cache"
  get "$U/" > "$D/f.html"
  grep -oE "<script[^>]*/themes/[^>]*>" "$D/f.html" | grep 'wphb-delay-type' | grep -oE "src=[\"'][^\"']+" | sed -E "s/src=.//" | while read -r s; do
    [ "$(get "$s" | grep -c 'window.onload=')" -gt 0 ] && echo "KO Delay JS : $s démarre par window.onload et Hummingbird le retient"
  done
  : > "$D/assets.txt"
  for p in "$U/" $(grep -oE "<a [^>]*href=[\"']$U/[^\"'#?[:space:]]+/[\"']" "$D/f.html" | sed -E "s/^.*href=.//; s/.\$//" | grep -v '/feed/' | sort -u | head -n 2); do
    get "$p" > "$D/f.html"
    css=$(grep -oiE '<link[^>]*stylesheet[^>]*>' "$D/f.html" | wc -l | tr -d ' '); vide=$(grep -oiE '<link[^>]*stylesheet[^>]*href=""' "$D/f.html" | wc -l | tr -d ' ')
    { [ "$css" -gt 0 ] && [ "$vide" -eq 0 ]; } || echo "KO styles $p : $css feuille(s) de style, $vide sans adresse"
    grep -oE "(href|src)=[\"'][^\"'[:space:]]+\.(css|js)(\?[^\"'[:space:]]*)?[\"']" "$D/f.html" | sed -E "s/^(href|src)=.//; s/.\$//" | grep -E "^($U)?/[^/]" | sed "s#^/#$U/#" >> "$D/assets.txt"
    echo "$p" | grep -q "^$U/\$" && echo "LANGUE $(grep -oE '<html[^>]*lang="[^"]+"' "$D/f.html" | grep -oE 'lang="[^"]+"')"
  done
  # GET sans suivre les redirections : le type compte autant que le code (une 404 d'akyos-sage répond 301 puis 200 text/html)
  o=$(sort -u "$D/assets.txt" | xargs -P 4 -n 1 sh "$SELF" _asset | grep -vE '^200 (text/css|(application|text)/(x-)?javascript)')
  if [ -n "$o" ]; then echo "KO assets ($(echo "$o" | wc -l | tr -d ' ')) :"; echo "$o" | head -n 15; else echo "ASSETS OK ($(sort -u "$D/assets.txt" | wc -l | tr -d ' ') CSS et JS du site)"; fi
}

T='googletagmanager|gtag\(|google-analytics|GTM-[A-Z0-9]{4,}|G-[A-Z0-9]{8,}|UA-[0-9]{4,}-|fbq\(|connect\.facebook\.net|hotjar|clarity\.ms|snap\.licdn|_linkedin_partner_id|analytics\.tiktok|ads-twitter|bat\.bing|doubleclick|matomo|piwik|plausible|youtube\.com/embed|player\.vimeo|google\.com/maps/embed|maps\.googleapis|calendly|typeform|hs-scripts|crisp\.chat|tawk\.to|axeptio|cookiebot|complianz|onetrust'

c_traceurs() { # [base] : cherche aussi dans la base (long)
  url
  echo "== Dans le code (thèmes, mu-plugins)"
  grep -RIoE --include='*.php' --include='*.js' --include='*.twig' --include='*.html' "$T" "$C/themes" "$C/mu-plugins" 2>/dev/null | grep -vE '/(node_modules|vendor|public|dist|build)/' | sort | uniq -c | sort -rn | head -n 12
  echo "== Extensions actives qui posent un traceur ou un bandeau : $(w plugin list --status=active --field=name | grep -iE 'site-kit|matomo|monsterinsights|gtm4wp|duracelltomi|google-tag|pixelyoursite|koko-analytics|burst|independent-analytics|wp-statistics|jetpack|insert-headers|header-footer|cookiebot|complianz|axeptio|cookie-law|cookie-notice|aky-gdpr' | tr '\n' ' ')"
  [ "${1:-}" = base ] && { echo "== En base"; w eval-file "$ICI/outils.php" traceurs; }
  get "$U/" > "$D/t.html"
  for p in "$U/" $(grep -oE "href=[\"']$U/[^\"'#?[:space:]]+/[\"']" "$D/t.html" | sed -E "s/^href=.//; s/.\$//" | sort -u | head -n 1); do
    Hh=$(get "$p" | tr -d '\n' | sed -E 's/<link[^>]+rel=.(dns-prefetch|preconnect).[^>]*>//g')
    g() { printf '%s' "$Hh" | grep -oE "$1" | sort -u | tr '\n' ' '; }
    ids=$(g 'GTM-[A-Z0-9]{5,}|\bG-[A-Z0-9]{8,}|UA-[0-9]{4,}-[0-9]+|\bGT-[A-Z0-9]{6,}|\bAW-[0-9]{8,}')
    autres=$(g '(matomo|piwik)\.(js|php)|plausible\.io|static\.hotjar\.com|clarity\.ms/tag|fbevents\.js|snap\.licdn\.com|analytics\.tiktok\.com|bat\.bing\.com|usefathom\.com|simpleanalyticscdn\.com|stats\.wp\.com|google-site-kit|koko-analytics|burst-statistics')
    dur=$(g 'googletagmanager\.com/(gtm\.js|gtag/js|ns\.html)|google-analytics\.com/(analytics|ga)\.js')
    push=$(g "push\('[a-z0-9_]+'\)")
    regl=$(g '.(googleConsentMode|softConsentMode|highPrivacy).:(true|false)')
    band=$(g 'akyos-updates/assets/rgpd|aky-gdpr|tarteaucitron|cookiebot|complianz|axeptio|onetrust|cookie-law-info|cookie-notice' | tr 'A-Z' 'a-z')
    echo "== $p"
    echo "identifiants Google : ${ids:-aucun} | autres outils : ${autres:-aucun} | iframes tiers : $(g '<iframe[^>]+src=.(https?:)?//[^/"]+' | sed -E 's#<iframe[^>]+src=.(https?:)?//##g')"
    echo "en dur : ${dur:-rien} | par le bandeau : ${push:-rien} | réglages : ${regl:-aucun} | bandeau : ${band:-AUCUN}"
    for id in $(g 'GTM-[A-Z0-9]{5,}'); do   # Google répond 200 même à un identifiant inventé : seul le contenu du conteneur renseigne
      get "https://www.googletagmanager.com/gtm.js?id=$id" > "$D/gtm.js"
      i=$(grep -oE '.(G-[A-Z0-9]{8,}|UA-[0-9]{4,}-[0-9]+|AW-[0-9]{8,}).' "$D/gtm.js" | tr -d "\"'" | sort -u | tr '\n' ' ')
      b=$(grep -oE '__(googtag|gaawe|gaawc|ua|html|awct|sp|flc|img)\b' "$D/gtm.js" | sort -u | tr '\n' ' ')
      case " $b" in *__googtag*|*__gaawe*) v='GA4 présent : mesure';; *__ua*) v='NE MESURE PLUS RIEN (Universal Analytics arrêté en 2023)';; *__html*) v='balises libres seulement, pas de mesure visible';; *) v='vide : ne fait rien';; esac
      echo "  $id porte : ${i:-aucun identifiant} | balises : ${b:-aucune} → $v"
    done
    case $ids in *UA-*) case $dur in *analytics*|*gtag*) echo "  ÉCHEC : Universal Analytics en dur, ne mesure plus rien : retirer le snippet";; esac;; esac
    [ -n "$dur" ] && echo "  ÉCHEC : traceur Google en dur, il part avant tout bandeau : le reprendre dans le module RGPD puis le retirer"
    case $band in *akyos-updates*)   # ces deux règles ne valent que pour le bandeau akyos-updates
      doux=0; case $regl in *softConsentMode?:true*) doux=1;; esac
      gcm=0; case $regl in *googleConsentMode?:true*) gcm=1;; esac
      case $push in *googletagmanager*|*gtag*|*googleads*) [ $gcm = 1 ] && [ $doux = 0 ] && echo "  ÉCHEC : googleConsentMode sans softConsentMode, le traceur Google part avant le choix du visiteur";; esac
      case $push in *clarity*|*bingads*|*pianoanalytics*|*piwikpro*) [ $doux = 0 ] && echo "  ÉCHEC : softConsentMode absent, le traceur part avant le choix du visiteur";; esac
      case $push in *googletagmanager*) case $push in *gcmanalyticsstorage*) ;; *) [ $gcm = 1 ] && echo "  ÉCHEC : GTM sans signal gcmanalyticsstorage, l'accord du visiteur n'est jamais transmis";; esac;; esac;;
    esac
    [ -z "$ids$autres$dur" ] && echo "  Aucun outil de suivi d'audience sur cette page"
    for l in $(g '"(privacyUrl|readmoreLink)":"[^"]+"' | grep -oE 'https?:[^"]+' | sed 's#\\/#/#g' | sort -u); do   # liens du bandeau : 200, pas un renvoi vers l'accueil
      c=$(get -o /dev/null -w '%{http_code}' "$l"); [ "$c" = 200 ] || echo "  KO lien du bandeau $l : $c (pages légales à recréer, ref/rgpd.md)"
    done
  done
  echo "→ lu dans le HTML : dit si un traceur part avant le choix, ne remplace pas les trois passes au navigateur (ref/traceurs.md)"
}

c_formulaires() { # anti-robot : vu de l'extérieur, puis clés du serveur (jamais affichées)
  url
  CO=$(printf '%s:443' "https://$H" | base64 | tr -d '\n' | tr '=' '.')
  for p in "$U/" "$U/contact/" $(grep -iE 'contact|devis|inscription|candidat|rendez-vous|reservation' "$D/plan.txt" 2>/dev/null | grep -vx "$U/contact/" | head -n 3); do
    Hh=$(get -L "$p" | tr -d '\n')
    g() { printf '%s' "$Hh" | grep -oE "$1" | sort -u | tr '\n' ' '; }
    echo "== $p | formulaires : $(printf '%s' "$Hh" | grep -o '<form' | wc -l | tr -d ' ') | extensions : $(g '/plugins/(contact-form-7|forminator[a-z-]*|wpforms[a-z-]*|gravityforms|ninja-forms|formidable|ultimate-member)/') | anti-robot : $(g 'recaptcha/(api|enterprise)\.js|hcaptcha\.com/1/api\.js|challenges\.cloudflare\.com/turnstile|g-recaptcha|h-captcha|cf-turnstile')"
    for K in $(printf '%s' "$Hh" | grep -oE '(render=|sitekey[^0-9A-Za-z]{1,4})[0-9A-Za-z_-]{30,}' | grep -oE '[0-9A-Za-z_-]{30,}$' | sort -u); do
      V='non vérifiée (pas une clé reCAPTCHA)'
      case $K in 6L*)
        R=$(get "https://www.google.com/recaptcha/api2/anchor?ar=1&k=$K&co=$CO&hl=fr&size=invisible")
        case $R in *recaptcha-token*) V='valide pour ce domaine';; *'Invalid domain'*) V='REFUSÉE : domaine non autorisé pour cette clé';; *'Invalid site key'*) V='REFUSÉE : clé inconnue de Google';; *) V='non vérifiée';; esac;;
      esac
      echo "  clé $(printf '%s' "$K" | cut -c1-8)… : $V"
    done
  done
  echo "== Clés enregistrées sur le serveur"
  w eval-file "$ICI/antirobot.php"
}

c_antibot() { # [ecrire] : adresse de MAW en liste blanche de Defender, seulement si le DNS et le journal du site concordent
  url
  IP=$("$PHP" -r 'echo gethostbyname("maw.akyos.com");' 2>/dev/null)
  case $IP in ''|*[!0-9.]*) echo "ARRÊT : adresse de maw.akyos.com introuvable par le DNS. Ne rien ajouter."; return 1;; esac
  LOG=$(ls ${MAJ_LOG:-} "$HOME/logs/$H/access_ssl_log" "$HOME/logs/access_ssl_log" ../logs/access_ssl_log "/var/www/vhosts/$H/logs/access_ssl_log" 2>/dev/null | head -n 1)
  codes=$(grep -a 'akyos-updates/v1/crm' "${LOG:-/dev/null}" | grep -a "^$IP " | awk '{print $9}' | tail -n 5 | tr '\n' ' ')
  dernier=$(echo "$codes" | awk '{print $NF}')
  echo "MAW $IP (DNS) | ses derniers appels dans ${LOG:-journal introuvable : MAJ_LOG=<chemin>} : ${codes:-aucun}"
  if [ "$dernier" != 403 ]; then
    IPM=$IP ECRIRE=0 w eval-file "$ICI/outils.php" antibot
    echo "→ pas de refus 403 de cette adresse dans le journal : les deux sources ne concordent pas, rien n'est ajouté."
    return 0
  fi
  if [ "${1:-}" = ecrire ]; then IPM=$IP ECRIRE=1 w eval-file "$ICI/outils.php" antibot; echo "→ vérifier : project_diagnostic status doit renvoyer le rapport."
  else IPM=$IP ECRIRE=0 w eval-file "$ICI/outils.php" antibot; echo "→ les deux sources concordent : « antibot ecrire » (runner : le faire ; en interactif : accord de l'utilisateur pour ce site d'abord)."; fi
}

c_zip() { # plugin|theme <slug> <archive.zip> : une extension livrée hors dépôt, avec le même retour arrière que « maj »
  [ $# -eq 3 ] && [ -f "$3" ] || { echo "zip plugin|theme <slug> <archive.zip>"; return 1; }
  url; accueil || { echo "ARRÊT : $RAISON avant toute écriture"; return 1; }
  REF=$A_TAILLE
  un "$1" "$2" "$(w "$1" get "$2" --field=version)" "$3"
}

c_accueil() { url; accueil && echo "OK accueil 200 ($A_TAILLE octets)" || echo "KO $RAISON"; }   # après une écriture faite à la main
c_smush() { w eval-file "$ICI/outils.php" smush; }   # reste à compresser ; chiffre figé entre deux appels : relancer smush-bulk

c_analyse() { # [arguments d'analyze] : catégories, puis chaque fail et warn (id, titre, fix). En JSON : le tableau de la commande ne sort pas (1.4.10) et les avertissements PHP d'un thème noient le reste
  $WP --skip-plugins=false --skip-themes=false akyos-updates analyze "$@" --format=json > "$D/analyse.json" 2>&1
  $PHP "$ICI/outils.php" analyse "$D/analyse.json"
}

c_fin() { # case 7 et relevés du compte rendu
  url
  echo "== Analyse complète akyos-updates (les 8 catégories)"
  c_analyse
  w plugin is-installed aky-gdpr && echo "KO aky-gdpr encore installé (ref/rgpd.md)"
  [ -f composer.json ] && [ "$(cat composer.json composer.lock 2>/dev/null | grep -c aky-gdpr)" -gt 0 ] && echo "KO aky-gdpr encore dans composer.json ou le verrou"
  echo "== Relevés pour le compte rendu"
  echo "WordPress : $(cat "$D/depart" 2>/dev/null) → $(w core version)"
  w plugin list --fields=name,status,version,update_version --format=csv | tail -n +2 > "$D/plugins.csv"
  if [ -f "$D/plugins-depart.csv" ]; then
    awk -F, 'NR == FNR {a[$1] = $3; next} {if (!($1 in a)) aj = aj " " $1; else if (a[$1] != $3) maj = maj " " $1; delete a[$1]} END {for (k in a) ret = ret " " k; print "Extensions mises à jour :" maj; print "Extensions retirées :" ret " | ajoutées :" aj}' "$D/plugins-depart.csv" "$D/plugins.csv"
  fi
  echo "Encore en attente : $(awk -F, '$4 != "" {printf "%s ", $1}' "$D/plugins.csv")"
  grep -E '^(RETOUR|DÉSACTIVÉ|INCHANGÉ|DÉPÔT|LAISSÉ|ARRÊT|TRADUCTIONS)' "$D/fait" 2>/dev/null | sort -u
  c_smush
  accueil && echo "HTTP : accueil 200 ($A_TAILLE octets)" || echo "KO $RAISON"
  c_nouveaux
}

c_nouveaux() {
  [ -f "$D/ls-depart" ] || { echo "FICHIERS : pas de photo de départ (« etat » n'a pas été lancé avant la première écriture)"; return 0; }
  ls -A "$HOME" . 2>/dev/null | grep -vx '.akyos-maj' > "$D/ls-fin"
  o=$(ls -d "$WEB"/dl-* 2>/dev/null | tr '\n' ' '); [ -n "$o" ] && echo "KO dossier de transfert encore dans la racine web : $o(« br colis fin »)"
  o=$(grep -vxFf "$D/ls-depart" "$D/ls-fin" | grep -vE '^maw-backup-.*\.sql$' | tr '\n' ' ')
  [ -n "$o" ] && echo "FICHIERS apparus depuis le départ (home et racine du site), à supprimer s'ils viennent de l'intervention : $o" || echo "FICHIERS : rien de nouveau dans le home ni à la racine du site"
}

c_nettoyage() { # dernière étape : dit ce qui reste, puis supprime le script et son dossier de travail
  c_nouveaux
  case $D in "$HOME"|/|'') echo "ARRÊT : dossier de travail invalide"; return 1;; esac
  rm -rf "$D"
  echo "Dossier de travail et script supprimés ($D)"
}

case ${1:-} in
  etat|piratage|maj|zip|accueil|analyse|pages|front|traceurs|formulaires|antibot|smush|fin|nettoyage|lance|suivi|_page|_asset) c=$1; shift; "c_$c" "$@";;
  br) shift; . "${MAJ_BR:-$ICI/bedrock.sh}";;   # migration Bedrock (skill wp-to-bedrock), mêmes aides
  wp) shift; $WP --skip-plugins=false --skip-themes=false "$@";;   # une commande WP-CLI avec le bon PHP et le bon chemin
  composer) shift; CP=/opt/psa/var/modules/composer/composer.phar   # phar de Plesk avec le PHP du site (/usr/local/bin/composer y est un script shell)
    if [ -f "$CP" ]; then $PHP "$CP" "$@"; else composer "$@"; fi;;
  version) echo "maj.sh 1 | PHP $PHP | $([ "$BEDROCK" = 1 ] && echo Bedrock || echo classique) | $(pwd)";;
  *) echo "Étapes : etat | piratage | maj | front | pages [avant] | traceurs [base] | formulaires | antibot [ecrire] | smush | fin | nettoyage | accueil | zip plugin|theme <slug> <archive> | wp <commande> | composer <arguments> | br <étape Bedrock> ; longues : lance <étape> puis suivi"; exit 1;;
esac
