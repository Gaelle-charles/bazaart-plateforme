# ADR-0040 — Outil d'organisation des artistes : projets et candidatures

- **Date** : 2026-12-17
- **Statut** : proposé (à valider par Gaëlle avant tout développement)
- **Décidé par** : Gaëlle

## Contexte

La plateforme sert d'abord à trouver des **ressources** : appels à projets, appels à
résidence, aides, subventions, que le pipeline de sources collecte (les
« opportunités », entité `Resource`).

Aujourd'hui, un artiste qui s'intéresse à une opportunité (swipe vers la droite sur
l'accueil, ou cœur sur la fiche) l'ajoute à ses **favoris** (`resource_favorites`). La
page `/resources/favorites` les liste avec un badge de date limite, et c'est tout :
l'artiste ne peut pas noter où il en est, ce qu'il lui reste à faire, ni être prévenu
avant la clôture. Il suit ses candidatures et ses projets ailleurs (tableur, carnet,
mémoire), ou les laisse passer.

Gaëlle veut un **vrai outil d'organisation**, intégré à la plateforme, qui permette à
l'artiste de suivre chaque opportunité retenue sur le site, **mais aussi** ses projets
et candidatures extérieurs à Bazaart (annoncé pendant la refonte de décembre,
`docs/a-voir-ensuite.md`). Ce besoin n'est pas dans le cahier des charges V3 : c'est un
ajout arbitré par Gaëlle.

Choix déjà tranchés par Gaëlle (17/12/2026) :

1. **Un espace dédié**, avec son propre menu, accessible depuis le compte : pas
   seulement quelques pages ajoutées au tableau de bord.
2. **Deux notions reliées** : les **projets** de l'artiste (un album, une exposition,
   une tournée) et ses **candidatures**, qu'elles viennent du catalogue Bazaart ou
   d'ailleurs. Une candidature peut être rattachée à un projet (ex. « Mon album » avec
   trois demandes d'aide).
3. Première version complète : **suivi par étapes**, **checklist de tâches**,
   **rappels avant la date limite**, **notes et documents**.
4. Les **favoris fusionnent** avec ce suivi : un favori devient une candidature à
   l'étape « À étudier ». L'artiste n'a plus qu'une seule liste.
5. Accès : **gratuit pour tous les artistes** (pas de paywall ADR-0022).
6. **Checklist préparée par l'IA dès la V1**, à partir de la fiche de l'opportunité.

À ne pas confondre avec l'**Espace projets** (ADR-0037) : celui-ci est un outil interne
pour les 3 membres de l'équipe, dans l'admin. L'outil décrit ici est côté artiste, pour
une personne seule, avec des besoins plus simples. On reprend des idées et du code
d'interface (glisser-déposer du Kanban, calendrier mensuel), pas le modèle de données.

Nom de travail dans ce document : **« Mon atelier »** (`/atelier`). Le nom définitif
est à choisir par Gaëlle (voir les questions ouvertes).

## Décision proposée

### 1. L'espace et sa navigation

Section `/atelier` (routes `app_atelier_*`, `ROLE_ARTIST`), avec son propre menu :

| Onglet | Contenu |
|---|---|
| **Vue d'ensemble** | prochaines échéances (7 et 30 jours), candidatures en cours par étape, projets en cours, tâches en retard |
| **Candidatures** | Kanban par étape sur ordinateur, liste groupée par étape sur mobile ; filtre par projet et par origine (Bazaart / extérieure) |
| **Projets** | les projets de l'artiste, avec leurs candidatures rattachées et leurs tâches |
| **Calendrier** | vue mensuelle des dates limites de candidatures, des tâches datées et des dates de projets |
| **Documents** | la bibliothèque de documents de l'artiste |

Accès depuis le menu du compte, le menu mobile et le tableau de bord artiste, où la
tuile « Favoris » est remplacée par une tuile vers l'atelier (candidatures en cours et
3 prochaines dates limites).

### 2. Modèle de données

**`ArtistProject`** (table `artist_projects`) : un projet de l'artiste.
`user`, `title`, `description`, `status` (enum `ArtistProjectStatus` : en cours, en
pause, terminé), `startDate` et `endDate` facultatives, `notes`, `createdAt`,
`updatedAt`.

**`OpportunityApplication`** (table `opportunity_applications`) : une candidature.
Elle **remplace** `ResourceFavorite`.

| Champ | Rôle |
|---|---|
| `user` | l'artiste (CASCADE à la suppression du compte) |
| `resource` | l'opportunité du catalogue, **facultative** : vide pour une candidature extérieure |
| `externalTitle`, `externalOrganization`, `externalUrl` | renseignés seulement pour une candidature extérieure |
| `project` | le projet auquel la candidature se rattache, facultatif (SET NULL si le projet est supprimé) |
| `stage` | enum `ApplicationStage` (voir ci-dessous) |
| `personalDeadline` | date limite saisie par l'artiste : obligatoire en pratique pour une candidature extérieure, facultative pour une opportunité du catalogue (quand la fiche n'en a pas, ou pour se fixer une échéance plus tôt) |
| `notes` | texte libre, enregistré automatiquement |
| `position` | ordre dans la colonne du Kanban |
| `remindersEnabled` | rappels actifs pour cette candidature (oui par défaut) |
| `submittedAt`, `closedAt` | dates de passage à « Déposée » et à « Acceptée/Refusée/Abandonnée » |
| `createdAt`, `updatedAt` | horodatage |

Règles :
- soit `resource` est renseigné, soit `externalTitle` l'est : jamais les deux vides
  (contrainte vérifiée en PHP et par une contrainte `CHECK` en base) ;
- unicité `(user_id, resource_id)` pour les opportunités du catalogue, comme les favoris
  aujourd'hui (PostgreSQL ne compare pas les valeurs nulles, donc plusieurs candidatures
  extérieures restent possibles).

**Étapes** (`ApplicationStage`) :
À étudier → En préparation → Déposée → Acceptée / Refusée, plus **Abandonnée** (pour
ranger une candidature sans perdre ce qui a été fait, au lieu de la supprimer).

**`ArtistTask`** (table `artist_tasks`) : une ligne de checklist, rattachée **soit** à
une candidature, **soit** à un projet (contrainte `CHECK`, comme ci-dessus).
`label`, `done`, `dueDate` (facultative), `position`, `aiSuggested` (vrai si la ligne
vient de la checklist IA, pour l'afficher comme « suggérée »).

**`ArtistDocument`** (table `artist_documents`) : un document de la **bibliothèque** de
l'artiste (CV, dossier artistique, budget, revue de presse…), rattachable à plusieurs
candidatures et projets (tables de jointure `application_documents` et
`project_documents`). Raison : un artiste réutilise le même CV et le même dossier pour
la plupart de ses candidatures ; il ne doit pas les téléverser à chaque fois.

**Sur `Resource`** : `applicationChecklist` (JSON, liste de libellés) et
`checklistGeneratedAt`. La checklist IA est produite **une fois par opportunité** et
partagée par tous les artistes (voir §6).

### 3. Fusion des favoris

- Migration : chaque ligne de `resource_favorites` devient une candidature à l'étape
  « À étudier », sans projet, avec la même date d'ajout. L'ancienne table est supprimée
  dans une migration séparée, une fois la reprise vérifiée en production.
- Le **cœur** de la fiche et le **swipe droite** de l'accueil gardent la même route et le
  même comportement visible : ils créent (ou retirent) une candidature « À étudier ».
  Le message de confirmation devient « Ajoutée à votre atelier ».
- **Retirer le cœur** d'une candidature qui contient du travail (notes, tâches,
  documents, projet, ou étape au-delà de « À étudier ») demande une confirmation : on ne
  détruit pas en silence le travail d'un artiste.
- Le compteur public « N artistes intéressés » sur la fiche compte les candidatures du
  catalogue, toutes étapes confondues.
- `/resources/favorites` redirige (301) vers l'onglet Candidatures.

### 4. Parcours principaux

- **Depuis le catalogue** : cœur ou swipe → candidature « À étudier ». Sur la fiche
  d'une opportunité déjà retenue, un lien « Voir dans mon atelier » et un choix rapide
  du projet de rattachement.
- **Candidature extérieure** : bouton « Ajouter une candidature » dans l'atelier ;
  titre, organisme, lien, date limite, projet facultatif.
- **Projet** : bouton « Nouveau projet » ; sur la fiche du projet, ses candidatures
  (avec leur étape et leur date limite), ses tâches, ses notes, ses documents, et un
  bouton pour y rattacher une candidature existante ou en ajouter une nouvelle.
- **Fiche de travail d'une candidature** : rappel de l'opportunité (lien vers la fiche
  Bazaart ou vers le lien extérieur), étape, projet, date limite personnelle, checklist,
  notes, documents rattachés.
- **Kanban** : glisser-déposer (même technique « pointer events » que l'Espace projets,
  souris et appui long au doigt). Sur mobile, un sélecteur d'étape sur chaque carte
  remplace le glisser-déposer. Chaque carte affiche le titre, l'organisme, le projet,
  la date limite (rouge si ≤ 7 jours) et l'avancement de la checklist (3/7).
  « Acceptée / Refusée / Abandonnée » sont repliées par défaut.

### 5. Rappels

- Nouvelle commande quotidienne **`app:atelier:rappels`** (cron, 8 h heure de
  Guadeloupe), même modèle que `app:live:send-reminders`.
- Pour chaque candidature à l'étape « À étudier » ou « En préparation », avec une date
  limite connue (personnelle en priorité, sinon celle de la fiche) : rappel à
  **J-7** et à **J-1**. Même chose pour les tâches datées non cochées (rappel à J-1).
- Double canal : notification dans le site (nouveau `NotificationType::AtelierDeadline`)
  et email. L'email regroupe toutes les échéances du jour dans un seul message (pas un
  email par candidature).
- L'artiste peut couper les rappels d'une candidature, ou tous ses rappels depuis ses
  préférences.
- Une candidature sans date limite ne déclenche aucun rappel ; la fiche de travail
  invite l'artiste à en saisir une.

### 6. Checklist préparée par l'IA

- Sur la fiche de travail d'une candidature **du catalogue**, un bouton
  **« Préparer ma checklist »**.
- Si l'opportunité a déjà une checklist (`Resource.applicationChecklist`), elle est
  recopiée immédiatement dans la candidature : **aucun appel à l'IA**.
- Sinon, appel à l'IA (Mistral en principal, Claude en secours, comme le scraping) à
  partir de la rubrique « Comment candidater », de la description et, si besoin, de la
  page officielle déjà utilisée par `OpportunityEnrichmentService`. Le résultat est
  enregistré sur l'opportunité, puis recopié dans la candidature.
- **Coût maîtrisé** : un appel par opportunité retenue au moins une fois, pas par
  artiste. Le coût suit la taille du catalogue, pas le nombre d'artistes inscrits, ce
  qui reste compatible avec un outil gratuit pour tous.
- Mêmes garde-fous contre l'injection de consignes que `OpportunityEnrichmentService`
  (texte tiers entre délimiteurs, dans le message utilisateur, jamais dans le système).
- Appel synchrone avec délai maximal de 20 s (Messenger n'a qu'un transport `sync`) ;
  en cas d'échec, message clair et l'artiste peut remplir sa checklist à la main.
- Les lignes copiées restent modifiables, supprimables, et marquées « suggérée ».
- Un admin peut corriger ou régénérer la checklist d'une opportunité depuis l'admin.
- **Candidatures extérieures : pas d'IA en V1** (checklist manuelle). Plus tard, on
  pourra la préparer depuis le lien fourni par l'artiste, en passant par `SsrfGuard`
  puisque ce lien n'a pas été vérifié par l'équipe.

**Avertissement affiché** sous chaque checklist suggérée : « Liste préparée
automatiquement à partir de la fiche. Vérifiez les pièces demandées sur le site
officiel avant de déposer. » Raison : une IA peut oublier une pièce, et une pièce
manquante peut faire rejeter un dossier. Bazaart ne doit pas donner l'impression de
garantir la liste.

### 7. Documents, confidentialité et RGPD

- Stockage **hors du dossier public**, dans `var/secure_uploads/artist-docs/`, comme
  les pièces d'identité des créateurs (`CreatorDocumentStorage`) ; nom de fichier
  aléatoire ; téléchargement uniquement par le propriétaire, via un contrôleur et un
  voter (`AtelierVoter`).
- Formats : PDF, JPG, PNG. **5 Mo par fichier, 50 Mo par artiste** (le serveur est une
  seule machine, et le service est gratuit pour tous).
- **Tout l'atelier est privé** : projets, candidatures, notes, tâches et documents ne
  sont visibles par personne d'autre que l'artiste, admins compris (pas d'écran admin
  pour les consulter). Seul le compteur anonyme « N artistes intéressés » sort de
  l'atelier.
- **RGPD** : projets, candidatures, tâches, notes et liste des documents inclus dans
  l'export de données (`RgpdService::exportUserData`) ; fichiers physiquement supprimés
  à l'anonymisation du compte.

### 8. Découpage en lots

Chaque lot est livrable et utile seul, et relu par `bazaart-reviewer` (PHPStan
niveau 6 + tests) avant le suivant.

1. **Socle de l'atelier et candidatures** : menu de l'espace, vue d'ensemble simple,
   candidatures du catalogue et extérieures, fusion des favoris (migration, cœur, swipe),
   Kanban et liste mobile, fiche de travail (étape, date limite, notes), tuile du
   tableau de bord.
2. **Projets** : création, fiche projet, rattachement des candidatures, notes de projet,
   filtre par projet.
3. **Tâches et calendrier** : checklists des candidatures et des projets, vue
   calendrier.
4. **Rappels** : commande quotidienne, notification et email, préférences.
5. **Documents** : bibliothèque, rattachement, RGPD.
6. **Checklist IA** : génération par opportunité, recopie, écran admin de correction.

## Options écartées

- **Ajouter des colonnes à `resource_favorites`** : moins de migration, mais le nom
  « favori » ne décrit plus ce que la table contient, et la table ne peut pas accueillir
  de candidatures extérieures.
- **Garder favoris et candidatures séparés** : deux listes à tenir pour l'artiste ;
  écarté par Gaëlle.
- **Quelques pages dans le tableau de bord artiste** plutôt qu'un espace dédié :
  écarté par Gaëlle, qui veut un outil à part entière.
- **Réutiliser les entités de l'Espace projets** (`Project`, `ProjectTask`…) : pensées
  pour une équipe (assignations, étiquettes, journal, Drive), trop lourdes pour un
  artiste seul, et mélanger données internes et données d'artistes compliquerait les
  droits d'accès.
- **Générer la checklist IA pour toutes les opportunités pendant l'enrichissement** :
  coûterait un appel pour chaque opportunité, même celles qu'aucun artiste ne retient.
  La génération à la demande, puis partagée, coûte moins cher.
- **Une checklist IA propre à chaque artiste** (selon son profil) : plus personnalisée,
  mais un appel par artiste et par opportunité, donc un coût qui grandit avec le nombre
  d'artistes inscrits, alors que l'outil est gratuit.

## Conséquences

- 6 nouvelles tables (`artist_projects`, `opportunity_applications`, `artist_tasks`,
  `artist_documents`, `application_documents`, `project_documents`), 2 colonnes sur
  `resources`, puis suppression de `resource_favorites` dans un second temps.
- Un cron de plus (`app:atelier:rappels`), à ajouter à `docs/scraping-cron.md`.
- Un nouveau dossier de stockage à sauvegarder (`var/secure_uploads/artist-docs/`) et
  à prévoir dans le volume Docker de production.
- `CLAUDE.md` et le cahier des charges ne sont pas modifiés : à mettre à jour si
  Gaëlle valide cet ADR.

## Questions ouvertes (à trancher par Gaëlle)

1. **Nom de l'espace** : « Mon atelier » est un nom de travail. Préfères-tu autre chose
   (« Mon bureau », « Mon suivi », « Mes projets »…) ?
2. **Formats de documents** : PDF, JPG et PNG suffisent-ils, ou faut-il aussi accepter
   les fichiers Word ?
3. **Quota** : 50 Mo par artiste te convient-il ?
4. **Candidatures extérieures et catalogue** : quand un artiste ajoute une opportunité
   trouvée ailleurs, veux-tu (plus tard) que l'équipe en soit informée pour l'ajouter
   au catalogue si elle peut servir à d'autres ?
