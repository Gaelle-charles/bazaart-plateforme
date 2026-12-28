# ADR-0047 — Droits des fichiers en production : www-data propriétaire, plus de 777

- **Date** : 2026-12-28
- **Statut** : accepté
- **Décidé par** : Gaëlle
- **Numéro** : le 0046 est déjà pris par une autre branche pas encore fusionnée
  (Structures, `claude/affectionate-einstein-2bbspc`), d'où le 0047.

## Contexte

L'étape 7 de `deploy.sh` lançait, dans le conteneur `platform_app` :

```bash
chmod -R 777 var/ public/uploads/ 2>/dev/null || true
```

**Pourquoi elle existait.** PHP-FPM sert le site sous l'utilisateur `www-data` (uid 82
dans l'image `php:8.3-fpm-alpine`, réglé dans `/usr/local/etc/php-fpm.d/www.conf`). Les
étapes 4 à 6 de la mise en ligne (`composer install`, migrations, `cache:clear`) tournent,
elles, en root, l'utilisateur par défaut de `docker compose exec`. Elles laissent dans
`var/cache/` des fichiers au nom de root que www-data ne peut plus modifier. Le volume
`uploads_data`, monté sur `public/uploads/`, appartient lui aussi à root à sa création.
Le 777 rendait tout modifiable par www-data, et par tout le monde.

**Ce que contient `var/`** :

- `var/secure_uploads/creator-docs/` : les pièces d'identité des créateurs pour les
  versements (`CreatorDocumentStorage`, ADR-0027 et ADR-0044) ;
- `var/secure_uploads/association-projects/prod/` : les images et documents des fiches des
  projets de l'association (ADR-0039) ;
- le journal de l'import des fiches, et le cache.

`var/` est un dossier de l'hôte (`./app` est monté sur `/var/www/html`). Avec 777, tout
processus et tout utilisateur du conteneur, et de l'hôte, pouvait lire, modifier ou
supprimer ces fichiers. Vérifié sur une copie de la production : l'utilisateur `nobody` y
lit une pièce d'identité, y ajoute un fichier et en supprime un.

De plus, `2>/dev/null || true` cachait tout échec de cette étape.

## Options envisagées

1. **Garder le 777** : refusé, pour les raisons ci-dessus.
2. **Rendre ces dossiers à www-data (chown) avec des droits stricts**, à la fin de chaque
   mise en ligne.
3. **Lancer les étapes de la mise en ligne sous www-data** (`exec -u www-data`) pour ne
   plus créer de fichiers au nom de root. Ne corrige ni les fichiers déjà en 777 ni le
   volume des envois, et change davantage le bloc de mise en ligne (`composer install`
   écrit dans `vendor/`, qui appartient à root). Pourra compléter l'option 2 plus tard.
4. **Groupe partagé, bit setgid ou ACL** : plus compliqué, `setfacl` n'existe pas dans
   l'image Alpine, et un seul utilisateur, www-data, doit écrire.

## Décision

Option 2. Le script `app/bin/fix-permissions.sh` est lancé en root dans le conteneur par
l'étape 7 de `deploy.sh`, et par le bloc de mise en ligne que Gaëlle colle sur le serveur :

```bash
docker compose --env-file .env.local -f docker-compose.prod.yml exec -T platform_app sh bin/fix-permissions.sh
```

| Dossier | Propriétaire | Dossiers | Fichiers | Pourquoi |
|---|---|---|---|---|
| `var/` (cache, `secure_uploads/`, import, journal) | `www-data:www-data` | 700 | 600 | personne d'autre que PHP-FPM (et root) n'en a besoin |
| `public/uploads/` | `www-data:www-data` | 755 | 644 | images publiques du site : lisibles par tous, modifiables par www-data seul |

- **`chown -R` d'abord, `chmod` ensuite** : www-data ne perd jamais l'accès pendant
  l'opération, le site reste en ligne. `chown -R` ne suit pas les liens symboliques.
- **Dossiers et fichiers traités à part** (`find -type d`, puis `find -type f`) : un seul
  `chmod -R` ne sait pas les distinguer, et les fichiers perdent ainsi le droit
  d'exécution que le 777 leur avait donné.
- **`var/secure_uploads/` est créé s'il n'existe pas encore**, pour être privé dès le
  premier envoi.
- **Contrôles** : propriétaire et droits de `var/`, `var/secure_uploads/` et
  `public/uploads/` ; plus rien de modifiable par tous dans `var/secure_uploads/` et
  `public/uploads/` ; nombre de fichiers avant et après. La dernière ligne est
  `DROITS OK`.
- **Plus de `|| true`** : en cas d'erreur, le script s'arrête, `deploy.sh` aussi, avant
  d'annoncer la réussite, et le bloc de mise en ligne n'affiche pas son message final.
- **root** (étapes de la mise en ligne, tâches cron) garde l'accès à tout : c'est
  l'administrateur du conteneur.

## Conséquences

- **Les fichiers déjà en production** (en 777) sont corrigés à la prochaine mise en ligne.
  `chown` et `chmod` ne changent que le propriétaire et les droits, jamais le contenu, et
  ne suppriment rien.
- **Vérifié le 28/12/2026 sur une copie de la production** : image construite depuis
  `docker/php/Dockerfile`, `docker-compose.prod.yml` avec Postgres et Redis, nginx réglé
  comme `docker/nginx/app.bazaart.fr.conf`. L'état actuel a d'abord été reproduit
  (mise en ligne avec l'ancien 777), puis le nouveau bloc a été lancé :
  - les empreintes (sha256) des fichiers des personnes sont identiques avant et après,
    y compris un nom de fichier avec espaces et accents ;
  - dans `var/`, tout appartient à www-data, dossiers en 700 et fichiers en 600 ;
  - `nobody` ne peut plus ni lister, ni lire, ni ajouter, ni supprimer dans `var/` ;
  - sous www-data, avec le code de l'application, l'envoi et la lecture d'une pièce
    d'identité, l'image d'une fiche projet, un avatar, un nouveau dossier du forum, le
    cache sur disque, la recompilation des gabarits Twig et le journal d'import
    fonctionnent ;
  - les pages servies par nginx et PHP-FPM répondent 200, sans erreur dans les journaux ;
  - une seconde mise en ligne donne le même résultat ; `deploy.sh` va jusqu'au bout ;
    lancé sous www-data, le script refuse et le message final ne s'affiche pas.
- **Fichiers créés entre deux mises en ligne** : PHP-FPM a le masque 0022, donc ses
  nouveaux fichiers naissent en 644 et ses dossiers en 755, ou avec les droits que le code
  demande (0750 pour les pièces d'identité). Ils restent privés, puisque `var/` est en 700.
  Les tâches cron (`docker exec`, en root) peuvent créer des fichiers de cache au nom de
  root, et même en 666 ou 777 si `docker exec` hérite d'un masque 0000 (constaté avec
  Docker 29 sur la copie) : toujours derrière `var/` en 700, et rendus à www-data à la mise
  en ligne suivante. C'était déjà le cas avec le 777.
- **Sur l'hôte**, `/root/bazaart-plateforme/app/var/` appartient désormais à l'uid 82,
  qui n'a pas de nom sur l'hôte, et seul root peut y entrer.
- **L'import des fiches** (`docs/projets-association.md`) ne change pas : root copie les
  fichiers dans `app/var/import/` et les ouvre en lecture (`chmod -R a+rX`), puis l'import
  tourne sous www-data, qui reste propriétaire de `var/`.
- **Si PHP-FPM tourne un jour sous un autre utilisateur**, changer `FPM_USER` dans le
  script.
- **Développement** (`docker-compose.yml`) : non concerné, le script n'est lancé qu'en
  production.
