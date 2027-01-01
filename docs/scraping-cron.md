# Configuration du cron pour le scraping automatique

## Vue d'ensemble : deux pipelines, deux cadences

Depuis le chantier WS3 (juin 2026), le scraping est divisé en **deux commandes distinctes**
avec des cadences adaptées à leur coût et leur nature :

| Commande | Sources traitées | Cadence | Coût | Fichier de log |
|---|---|---|---|---|
| `app:read-feeds` | Flux RSS uniquement | **Toutes les 6h** | Léger (HTTP + XML) | `bazaart-feeds.log` |
| `app:scrape-opportunities` | HTML+LLM et HTML+CSS | **3x/semaine** (lun/mer/ven 7h) | Coûteux (clé API LLM) | `bazaart-scraping.log` |
| `app:discover-sources` | Agrégateurs (LLM) | **1x/semaine** (dimanche 6h UTC) | Coûteux (clé API LLM) | `bazaart-discover.log` |
| `app:detect-feeds` | Sources non-RSS (HtmlLlm/HtmlCss) | **1x/mois** (1er du mois, 6h30 UTC) | Léger (HTTP seul, pas de LLM) | `bazaart-detect-feeds.log` |

### Pourquoi deux cadences ?

- **RSS (léger, fréquent)** : lire un flux RSS se résume à un téléchargement HTTP + parsing XML.
  Pas de clé API, pas de LLM, exécution < 5s par source. On peut se permettre une fréquence
  élevée (6h) pour rester réactif aux nouvelles opportunités publiées.

- **Scrape HTML+LLM (coûteux, espacé)** : chaque source envoie un HTML volumineux à un LLM
  (Anthropic/Mistral) via API payante. Le coût en tokens et en latence impose une cadence raisonnable
  (3x/semaine). Certaines sources ont aussi des pages qui changent lentement.

### Note sur la migration future

> **Hors scope actuel (V1)** : l'orchestration est assurée par cron car Supervisor n'est pas
> opérationnel sur la droplet au moment du développement V1. Une migration vers
> **Symfony Scheduler + worker Messenger** est prévue post-lancement pour bénéficier
> d'un suivi des jobs, de retries automatiques et d'une interface de monitoring.

---

## Objectif

Lancer automatiquement les deux commandes de scraping selon leurs cadences respectives
sur le serveur DigitalOcean de production.

---

## Prérequis

1. **Clé API Anthropic configurée** dans l'admin : `/admin/settings` → champ `anthropic_api_key`
   Sans cette clé, les scrapers HTML+LLM (On The Move, Resartis, Culture Moves Europe) retourneront [] silencieusement.
   Les flux RSS (`app:read-feeds`) ne nécessitent **pas** de clé API.

2. **Containers Docker lancés** au moment du cron :
   ```bash
   docker compose ps   # Vérifier que le container "app" est Up
   ```

3. **Répertoire de déploiement connu** : `/home/bazaart` (ou adapter selon la configuration du serveur).

---

## Configuration crontab sur le serveur

Se connecter au serveur DigitalOcean et éditer la crontab root :

```bash
ssh root@206.189.3.112
sudo crontab -e
```

Ajouter les lignes suivantes :

```cron
# ── Flux RSS : toutes les 6h (léger, pas de LLM) ─────────────────────────────────
# Minute 20 et non 0 : le scraping HTML+LLM démarre à l'heure pile ; on évite que les
# deux commandes écrivent en base au même moment.
# ⚠️ Cette ligne manquait sur le serveur jusqu'en janvier 2027 : aucun flux RSS n'était lu.
20 */6 * * * /usr/bin/docker exec bazaart_platform_app php bin/console app:read-feeds --env=prod >> /var/log/bazaart-feeds.log 2>&1

# ── Scraping HTML+LLM : 3x/semaine lun/mer/ven à 7h00 UTC (coûteux, clé API) ─────
0 7 * * 1,3,5 /usr/bin/docker exec bazaart_platform_app php bin/console app:scrape-opportunities >> /var/log/bazaart-scraping.log 2>&1

# ── Enrichissement IA : quotidien 7h30, après le scraping ────────────────────────
30 7 * * * /usr/bin/docker exec bazaart_platform_app php bin/console app:enrich-opportunities --limit=30 >> /var/log/bazaart-enrich.log 2>&1

# ── Alertes Ressourcerie : quotidien 8h UTC ───────────────────────────────────────
0 8 * * * /usr/bin/docker exec bazaart_platform_app php bin/console app:send-resource-alerts >> /var/log/bazaart-resource-alerts.log 2>&1

# ── Rappels lives : toutes les heures (idempotent) ───────────────────────────────
0 * * * * /usr/bin/docker exec bazaart_platform_app php bin/console app:live:send-reminders >> /var/log/bazaart-live-reminders.log 2>&1

# ── Découverte de nouvelles sources : hebdo dimanche 6h UTC (LLM, suggestions admin)
0 6 * * 0 /usr/bin/docker exec bazaart_platform_app php bin/console app:discover-sources --env=prod >> /var/log/bazaart-discover.log 2>&1

# ── Détection de flux RSS sur les sources non-RSS : mensuel, 1er du mois 6h30 UTC ─
# Commande LECTURE SEULE (n'écrit rien en BDD) : elle affiche juste un tableau de
# candidats RSS/Atom trouvés pour les sources HtmlLlm/HtmlCss. Cadence mensuelle
# car les sites changent rarement de structure — un log à consulter à froid par
# l'admin, pas une action automatique (cf. workflow manuel dans DetectFeedsCommand).
30 6 1 * * /usr/bin/docker exec bazaart_platform_app php bin/console app:detect-feeds --env=prod >> /var/log/bazaart-detect-feeds.log 2>&1

# ── Espace projets : récap quotidien des tâches par email (ADR-0037) ─────────────
# 11h UTC = 7h en Guadeloupe, du lundi au vendredi. Chaque membre ne reçoit un email
# que si elle a des tâches en retard / du jour / des 3 prochains jours.
0 11 * * 1-5 /usr/bin/docker exec bazaart_platform_app php bin/console app:projets:rappels --env=prod >> /var/log/bazaart-projets.log 2>&1

# ── RGPD : durées de conservation, chaque jour à 12h UTC = 8h en Guadeloupe (ADR-0042, ADR-0044)
# Supprime les comptes prévenus il y a 30 jours sans reconnexion, prévient par e-mail
# les comptes sans connexion depuis 3 ans (50 par nuit au plus), efface les paiements
# de plus de 10 ans des comptes supprimés. Rien avant fin 2029 (comptes) et 2037
# (paiements). Efface aussi les dossiers de versement 6 mois après le dernier
# versement noté dans /admin/versements, et prévient l'artiste par e-mail.
# Le journal ne contient que des numéros de compte.
0 12 * * * /usr/bin/docker exec bazaart_platform_app php bin/console app:rgpd:durees-de-conservation --env=prod >> /var/log/bazaart-rgpd.log 2>&1
```

### Explication de l'expression cron RSS (`0 */6 * * *`)

| Partie | Valeur | Signification |
|--------|--------|---------------|
| `0` | Minute | À la minute 0 |
| `*/6` | Heure | Toutes les 6 heures : 0h, 6h, 12h, 18h UTC |
| `* * *` | Jour/mois/jour-semaine | Tous les jours, tous les mois |

Exemples d'exécution : 0h00, 6h00, 12h00, 18h00 UTC = 2h/8h/14h/20h heure de Paris (été, CEST UTC+2).

### Explication de l'expression cron scrape (`0 7 * * 1,3,5`)

| Partie | Valeur | Signification |
|--------|--------|---------------|
| `0 7 * * 1,3,5` | Expression cron | 7h00 UTC, lundi (1), mercredi (3), vendredi (5) |
| `cd /home/bazaart` | Changement de répertoire | **OBLIGATOIRE** — `docker compose` doit être lancé depuis le répertoire contenant `docker-compose.yml` |
| `&&` | Opérateur conditionnel | N'exécute la suite que si le `cd` réussit |
| `docker compose exec -T` | Commande Docker | `-T` est **obligatoire en cron** (expliqué ci-dessous) |
| `app` | Nom du container | Doit correspondre au nom dans `docker-compose.yml` |
| `--env=prod` | Environnement Symfony | Force l'utilisation de la config production |
| `2>&1` | Redirection stderr | Redirige les erreurs dans le même flux que stdout |
| `>> /var/log/bazaart-*.log` | Redirection sortie | Ajoute les logs à la suite du fichier (pas d'écrasement) |

---

---

## Pourquoi `-T` est obligatoire en cron

La commande `docker compose exec` alloue par défaut un TTY (terminal interactif), ce qui nécessite une session terminal interactive.

Un processus cron **n'a pas de TTY** — il tourne en arrière-plan sans terminal.

Sans `-T`, Docker affiche une erreur et la commande échoue :
```
the input device is not a TTY
```

Avec `-T` (disable pseudo-TTY allocation), Docker n'essaie pas d'allouer un TTY et la commande fonctionne en mode non-interactif.

---

---

## Gestion des logs

Les fichiers `/var/log/bazaart-feeds.log` et `/var/log/bazaart-scraping.log` grossissent à chaque exécution.
Pour éviter qu'ils prennent trop de place :

### Option 1 : logrotate (recommandée pour la production)

Créer le fichier `/etc/logrotate.d/bazaart-scraping` :

```
/var/log/bazaart-feeds.log
/var/log/bazaart-scraping.log {
    daily
    rotate 30
    compress
    delaycompress
    missingok
    notifempty
}
```

### Option 2 : nettoyage manuel mensuel

```bash
# Sur le serveur, supprimer les logs de plus de 30 jours
find /var/log/ -name "bazaart-feeds.log" -mtime +30 -delete
find /var/log/ -name "bazaart-scraping.log" -mtime +30 -delete
```

### Option 3 : limiter la taille dans le cron (approche simple)

```cron
# Limite à 10MB pour les feeds RSS
0 */6 * * * cd /home/bazaart && docker compose exec -T app php bin/console app:read-feeds --env=prod 2>&1 | tail -c 10485760 > /var/log/bazaart-feeds.log

# Limite à 10MB pour le scrape LLM
0 7 * * 1,3,5 cd /home/bazaart && docker compose exec -T app php bin/console app:scrape-opportunities --env=prod 2>&1 | tail -c 10485760 > /var/log/bazaart-scraping.log
```

---

---

## Vérification

Après avoir configuré le cron, vérifier :

```bash
# Voir la crontab configurée
sudo crontab -l

# Tester manuellement les deux commandes (hors cron, mode dry-run)
cd /home/bazaart && docker compose exec -T app php bin/console app:read-feeds --env=prod --dry-run
cd /home/bazaart && docker compose exec -T app php bin/console app:scrape-opportunities --env=prod --dry-run

# Vérifier les logs après les premiers crons automatiques
tail -f /var/log/bazaart-feeds.log
tail -f /var/log/bazaart-scraping.log
```

---

## Ajustement du fuseau horaire

La crontab s'exécute en **UTC**. Le serveur DigitalOcean est configuré en UTC.

7h00 UTC = 9h00 heure de Paris en été (CEST, UTC+2) = 8h00 en hiver (CET, UTC+1).

Pour lancer à 9h00 heure de Paris été/hiver de façon invariante, remplacer `0 7` par `0 8` (UTC+1 hiver) ou `0 7` (UTC+2 été) — ou utiliser deux entrées cron selon la saison. La solution la plus simple reste UTC.

---

---

## Lancer un seul pipeline en debug (option --source)

Les deux commandes acceptent l'option `--source="Nom exact"` pour cibler une seule source.

```bash
# Déboguer un seul flux RSS
docker compose exec app php bin/console app:read-feeds --source="CNM - Centre National de la Musique" --dry-run

# Déboguer un seul scraper HTML+LLM
docker compose exec app php bin/console app:scrape-opportunities --source="on-the-move.org" --dry-run
```

### Sources RSS connues
Ces sources sont désormais traitées par `app:read-feeds` (plus par `app:scrape-opportunities`) :
- `cnm.fr`, `cnap.fr`, et toute source avec `type = RSS` dans la BDD
  (visible depuis `/admin/scraping-sources` → colonne "Type")

### Sources HTML+LLM / HTML+CSS
Ces sources restent traitées par `app:scrape-opportunities` :
- `on-the-move.org`, `resartis.org`, `culturemoveseurope.eu`, `prohelvetia.ch`, `saif.fr`,
  `musiquesactuelles.fr`, `adagp.fr`, `culture.gouv.fr`, `cnap.fr` (si type HtmlCss)
