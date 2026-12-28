#!/bin/sh
# ═════════════════════════════════════════════════════════════════════════════
# bin/fix-permissions.sh — Propriétaire et droits des dossiers où le site écrit
# ═════════════════════════════════════════════════════════════════════════════
#
# QUAND ?
#   À la fin de chaque mise en ligne (deploy.sh, étape 7), DANS le conteneur de la
#   plateforme et en root (l'utilisateur par défaut de « docker compose exec ») :
#
#     cd /root/bazaart-plateforme && docker compose --env-file .env.local \
#       -f docker-compose.prod.yml exec -T platform_app sh bin/fix-permissions.sh
#
#   Dernière ligne attendue : « DROITS OK ».
#
# POURQUOI ? (décision complète : docs/decisions/0047-droits-des-fichiers-www-data-sans-777.md)
#   - Le site est servi par PHP-FPM sous l'utilisateur www-data (uid 82 dans l'image
#     php:8.3-fpm-alpine, cf. /usr/local/etc/php-fpm.d/www.conf). C'est lui qui écrit
#     le cache (var/cache/), les pièces d'identité des créateurs et les images des
#     projets de l'association (var/secure_uploads/), et les envois (public/uploads/).
#   - Les étapes de la mise en ligne (composer install, migrations, cache:clear)
#     tournent en root : elles laissent dans var/ des fichiers au nom de root, que
#     www-data ne peut plus modifier.
#   - Jusqu'ici, on corrigeait avec « chmod -R 777 » : n'importe quel processus ou
#     utilisateur du conteneur pouvait lire, modifier ou supprimer ces fichiers,
#     pièces d'identité comprises, et sur l'hôte aussi (app/ y est un dossier monté).
#   - Désormais, tout appartient à www-data, et lui seul peut écrire :
#       var/             privé    dossiers 700 (rwx------)  fichiers 600 (rw-------)
#       public/uploads/  public   dossiers 755 (rwxr-xr-x)  fichiers 644 (rw-r--r--)
#     public/uploads/ reste lisible par tous : ce sont les images publiques du site.
#     root garde tous les droits : c'est l'administrateur du conteneur.
#
# SANS RISQUE POUR LES FICHIERS
#   chown et chmod changent le propriétaire et les droits, jamais le contenu : aucun
#   fichier n'est supprimé ni déplacé. Le script compte les fichiers avant et après.
#   On peut le relancer autant de fois qu'on veut : le résultat est le même.
# ═════════════════════════════════════════════════════════════════════════════

# -e : s'arrêter à la première erreur. « DROITS OK » ne s'affiche alors pas, et
#      deploy.sh s'arrête aussi : un échec se voit, au lieu d'être caché.
# -u : une variable mal orthographiée est une erreur, pas une chaîne vide.
set -eu

# Tout ce que ce script crée (le dossier de l'étape 1) naît privé. Ce n'est pas
# superflu : les commandes lancées par « docker exec » peuvent hériter d'un masque
# 0000 (constaté avec Docker 29), et leurs fichiers naître alors en 666 ou 777.
umask 077

# Utilisateur (et groupe) de PHP-FPM dans l'image.
FPM_USER=www-data

# Dossier de l'application dans le conteneur (WORKDIR du Dockerfile, où est monté app/).
cd /var/www/html

# Seul root peut donner un fichier à un autre utilisateur (chown).
if [ "$(id -u)" -ne 0 ]; then
    echo "ERREUR : ce script doit tourner en root (docker compose exec, sans -u)." >&2
    exit 1
fi

# Garde-fou : l'utilisateur de PHP-FPM doit exister (sinon id échoue et set -e arrête tout).
id "$FPM_USER" > /dev/null

# Nombre de fichiers d'un dossier, pour le contrôle « aucun fichier perdu ».
# $(( … )) retire les espaces que wc peut mettre autour du nombre.
count_files() {
    echo $(( $(find "$1" -type f | wc -l) ))
}

# ── 1. Le dossier des pièces d'identité existe ──────────────────────────────
# S'il n'existait pas encore, PHP le créerait au premier envoi avec des droits plus
# larges (750 ou 755 selon le code), jusqu'à la mise en ligne suivante. On le crée
# donc ici, vide, pour qu'il soit privé dès maintenant.
mkdir -p var/secure_uploads

private_before=$(count_files var/secure_uploads)
public_before=$(count_files public/uploads)

# ── 2. Propriétaire : www-data, partout ─────────────────────────────────────
# chown AVANT chmod : www-data devient propriétaire tant que les droits sont encore
# larges, puis on les resserre. Il ne perd donc jamais l'accès : le site reste en ligne.
# -R ne suit pas les liens symboliques : seul le lien change, jamais sa cible.
chown -R "$FPM_USER:$FPM_USER" var public/uploads

# ── 3. var/ : privé (cache, pièces d'identité, images des projets, journal d'import) ─
# « -type d » ne prend que les dossiers, « -type f » que les fichiers. Un seul
# « chmod -R » ne sait pas les distinguer, et les fichiers ne doivent pas garder le
# droit d'exécution (x) que le 777 leur avait donné.
# « {} + » donne beaucoup de fichiers à chaque chmod : rapide, même avec un gros cache.
find var -type d -exec chmod 700 {} +
find var -type f -exec chmod 600 {} +

# ── 4. public/uploads/ : lisible par tous, modifiable par www-data seul ─────
find public/uploads -type d -exec chmod 755 {} +
find public/uploads -type f -exec chmod 644 {} +

# ── 5. Contrôles ────────────────────────────────────────────────────────────
# On contrôle les trois dossiers principaux un par un, pas chaque fichier : le site
# tourne pendant le script et crée de nouveaux fichiers de cache, en 644 (masque
# 0022 de PHP-FPM), qui restent privés puisque var/ est en 700.
check_dir() {
    actual=$(stat -c '%U %a' "$1")
    if [ "$actual" != "$FPM_USER $2" ]; then
        echo "ERREUR : $1/ est « $actual », attendu « $FPM_USER $2 »." >&2
        exit 1
    fi
    printf '  %-20s %s\n' "$1/" "$actual"
}

echo "Proprietaire et droits :"
check_dir var 700
check_dir var/secure_uploads 700
check_dir public/uploads 755

# Plus aucun fichier ni dossier modifiable par tous (reste de l'ancien 777) là où
# sont les fichiers des personnes. Le reste de var/ n'est pas contrôlé ici : une
# tâche cron lancée au même moment par « docker exec » peut y créer des fichiers de
# cache en 666, sans risque derrière var/ en 700, mais l'alerte serait fausse.
# Les liens symboliques sont exclus : ils affichent toujours 777, sans effet.
leftover=$(find var/secure_uploads public/uploads -perm -002 ! -type l | head -n 3)
if [ -n "$leftover" ]; then
    echo "ERREUR : encore modifiables par tous, par exemple : $leftover" >&2
    exit 1
fi

# Aucun fichier perdu : pour chaque dossier, les deux nombres doivent être égaux.
echo "Nombre de fichiers (avant -> apres) :"
echo "  var/secure_uploads/  $private_before -> $(count_files var/secure_uploads)"
echo "  public/uploads/      $public_before -> $(count_files public/uploads)"

echo "DROITS OK"
