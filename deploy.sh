#!/bin/bash
# deploy.sh — Script de déploiement Bazaart → app.bazaart.fr
#
# Usage depuis ta machine locale :
#   ./deploy.sh
#
# Ce script se connecte en SSH au droplet DigitalOcean et exécute
# les opérations de mise à jour en remote (git pull + migrations + cache)

set -e  # Arrêter immédiatement si une commande échoue

# ── Configuration ────────────────────────────────────────────────────────────
SERVER="root@206.189.3.112"
APP_DIR="/root/bazaart-plateforme"   # Dossier du repo cloné sur le serveur

# Raccourci : toutes les commandes docker compose de la plateforme.
# --env-file .env.local est OBLIGATOIRE (compose ne lit pas .env.local tout seul).
DC="docker compose --env-file .env.local -f docker-compose.prod.yml"

echo "🚀 Déploiement vers app.bazaart.fr"
echo "   Serveur : $SERVER"
echo "   Dossier : $APP_DIR"
echo ""

# ── Étape 1 : Pull du dernier code depuis GitHub ─────────────────────────────
echo "📦 Récupération du code depuis GitHub..."
ssh "$SERVER" "cd $APP_DIR && git pull origin main"

# ── Étape 2 : Rebuild du container PHP si le Dockerfile a changé ─────────────
# ⚠️  Le service s'appelle "platform_app" (pas "app") — voir docker-compose.prod.yml,
#     le nom "app" créait une collision d'alias DNS avec le site bazaart.fr.
echo "🐳 Rebuild des containers Docker si nécessaire..."
ssh "$SERVER" "cd $APP_DIR && $DC build platform_app"

# ── Étape 3 : Redémarrer les containers ──────────────────────────────────────
echo "🔄 Redémarrage des containers..."
ssh "$SERVER" "cd $APP_DIR && $DC up -d"

# ── Étape 4 : Installer/mettre à jour les dépendances Composer ───────────────
echo "📚 Installation des dépendances Composer (prod, sans dev)..."
ssh "$SERVER" "cd $APP_DIR && $DC exec -T platform_app composer install --no-dev --optimize-autoloader --no-interaction"

# ── Étape 5 : Appliquer les migrations Doctrine ──────────────────────────────
echo "🗃️  Application des migrations base de données..."
ssh "$SERVER" "cd $APP_DIR && $DC exec -T platform_app php bin/console doctrine:migrations:migrate --no-interaction"

# ── Étape 6 : Vider et regénérer le cache Symfony ────────────────────────────
echo "🧹 Vidage du cache Symfony..."
ssh "$SERVER" "cd $APP_DIR && $DC exec -T platform_app php bin/console cache:clear --env=prod"

# ── Étape 7 : Rendre var/ et public/uploads/ à www-data, avec des droits stricts ──
# PHP-FPM sert le site sous l'utilisateur www-data. Les étapes 4 à 6 tournent en root
# et laissent dans var/ des fichiers au nom de root, que www-data ne peut plus modifier.
# bin/fix-permissions.sh (dans app/) les lui rend : var/ privé (700/600, pièces
# d'identité comprises), public/uploads/ lisible par tous (755/644), écriture pour
# www-data seul. Il remplace l'ancien « chmod -R 777 », qui permettait à n'importe quel
# utilisateur de lire, modifier ou supprimer ces fichiers (ADR-0047).
# Plus de « 2>/dev/null || true » : si les droits ne sont pas corrigés, le script
# s'arrête ici avec une erreur, au lieu d'annoncer un déploiement réussi.
echo "🔒 Correction des propriétaires et des droits..."
ssh "$SERVER" "cd $APP_DIR && $DC exec -T platform_app sh bin/fix-permissions.sh"

echo ""
echo "✅ Déploiement terminé ! Le site est à jour sur https://app.bazaart.fr"
