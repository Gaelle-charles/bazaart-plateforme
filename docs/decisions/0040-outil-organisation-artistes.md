# ADR-0040 — Outil d'organisation des artistes : projets, candidatures et IA par offre

- **Date** : 2026-12-17 (mis à jour le même jour après validation des maquettes)
- **Statut** : arbitré. Les offres Gratuit / Membre / Pro et la place de l'IA ont été
  validées par Gaëlle sur maquettes. Les questions ouvertes en fin de document restent
  à trancher avant les lots qu'elles concernent.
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

Choix tranchés par Gaëlle (17/12/2026) :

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
5. **L'outil d'organisation est gratuit pour tous les artistes** : candidatures,
   projets, tâches, calendrier, rappels, notes et documents. Ce qui change selon
   l'offre, c'est l'IA personnelle, l'espace de stockage et quelques fonctions
   avancées (décision 7).
6. **L'IA est présente dès la V1**, à commencer par le résumé de l'appel et la
   checklist des pièces, préparés à partir de la fiche de l'opportunité.
7. **Trois offres** (validées sur maquettes) : **Gratuit**, **Membre** (l'abonnement
   actuel) et **Pro** (nouvelle offre, prix à fixer). L'IA qui coûte par artiste
   (actions rapides, rédaction) est réservée aux abonnés, avec un quota mensuel par
   offre. L'IA partagée, qui coûte par opportunité, est pour tout le monde.

Les maquettes du 17/12/2026 (artefact Claude privé de Gaëlle, « Atelier artiste —
maquettes et fonctionnalités ») montrent les 7 écrans, la liste complète des
fonctionnalités par offre, le détail des coûts d'IA et une page Tarifs.

À ne pas confondre avec l'**Espace projets** (ADR-0037) : celui-ci est un outil interne
pour les 3 membres de l'équipe, dans l'admin. L'outil décrit ici est côté artiste, pour
une personne seule, avec des besoins plus simples. On reprend des idées et du code
d'interface (glisser-déposer du Kanban, calendrier mensuel), pas le modèle de données.

Nom de travail dans ce document : **« Mon atelier »** (`/atelier`). Le nom définitif
est à choisir par Gaëlle (voir les questions ouvertes).

## Décision

### 1. L'espace et sa navigation

Section `/atelier` (routes `app_atelier_*`, `ROLE_ARTIST`), avec son propre menu :

| Onglet | Contenu |
|---|---|
| **Vue d'ensemble** | prochaines échéances (7 et 30 jours), candidatures en cours par étape, projets en cours, tâches en retard, montants obtenus dans l'année |
| **Candidatures** | Kanban par étape sur ordinateur, liste groupée par étape sur mobile ; filtres par projet, origine (Bazaart / extérieure), étape et échéance |
| **Projets** | les projets de l'artiste, avec leurs candidatures rattachées, leur plan de financement et leurs tâches |
| **Calendrier** | vue mensuelle et vue liste des dates limites, échéances personnelles, tâches datées et dates de projets |
| **Documents** | la bibliothèque de documents de l'artiste |

Le menu affiche aussi, pour les abonnés, le quota d'IA restant du mois (« Rédactions :
7 / 30 »).

Accès depuis le menu du compte, le menu mobile et le tableau de bord artiste, où la
tuile « Favoris » est remplacée par une tuile vers l'atelier (candidatures en cours et
3 prochaines dates limites).

À la première ouverture, une **visite guidée** de 3 écrans, puis une checklist
« Bien démarrer » cochée au fil des actions (première candidature, premier projet,
premier document). Une **recherche** couvre les titres, organismes, projets et notes.

### 2. Offres et accès

| Fonction | Gratuit | Membre | Pro |
|---|---|---|---|
| Organisation : candidatures, projets, tâches, calendrier, rappels J-7 et J-1, notes, lien vers l'agenda | oui | oui | oui |
| Ajout depuis le catalogue | dans la limite du matching gratuit (ADR-0022 : 3 consultations par jour) | illimité | illimité |
| Candidatures extérieures | sans limite | sans limite | sans limite |
| Opportunités suggérées pour un projet | — | oui | oui |
| Récap des échéances chaque lundi | — | oui | oui |
| Espace de stockage | 20 Mo | 100 Mo | 300 Mo |
| IA partagée : l'essentiel de l'appel et la checklist des pièces | oui | oui | oui |
| IA rapide : remplir depuis un lien, « Suis-je éligible ? », rétroplanning | — | 30 actions par mois | 200 actions par mois |
| Rédaction et relecture : note d'intention, présentation, bio, relecture, budget | — | 3 textes par mois | 30 textes par mois |
| *Plus tard* : dossier en un clic (.zip) | — | oui | oui |
| *Plus tard* : partage d'un projet en lecture, travail à plusieurs | — | — | oui |
| *Plus tard* : plan d'étapes d'un projet par l'IA | — | — | compté dans les 30 textes |

Prix : Gratuit 0 € ; Membre au prix actuel (9,90 €/mois ou 79 €/an, à confirmer) ; Pro
à fixer. Le coût d'IA ne doit pas fixer le prix (voir §6.6) : le prix du Pro se
justifie par le temps gagné sur les dossiers.

Règles :

- **Niveaux dans le code** : nouvel enum `SubscriptionTier` (`free`, `member`, `pro`)
  et nouvelle colonne `tier` sur `Subscription` (valeur `member` pour les abonnements
  existants). La colonne `plan` garde son rôle actuel (mensuel ou annuel). Nouvelle
  méthode `SubscriptionChecker::getTier(User)` : admin → Pro (pour tester), essai en
  cours (`trialEndsAt`, ADR-0028) → Membre, abonnement actif → son niveau, sinon
  Gratuit. `isSubscribed()` reste vraie pour Membre et Pro : rien ne change pour les
  verrous existants (catalogue, alertes, annuaires, messagerie).
- **Essai d'un mois** (ADR-0028) : niveau Membre, qui contient déjà 3 textes pour
  essayer la rédaction (à confirmer, voir les questions ouvertes).
- **Passage à une offre inférieure** (fin d'abonnement, Pro → Membre) : rien n'est
  supprimé. Les textes déjà rédigés restent. Si l'artiste dépasse son nouvel espace de
  stockage, ses fichiers restent téléchargeables, mais il ne peut plus en ajouter tant
  qu'il est au-dessus de la limite. Les quotas d'IA s'appliquent dès l'action suivante.
- **Ancien abonné et catalogue** : la fiche de travail d'une candidature du catalogue
  affiche l'essentiel de l'appel, la date limite et le lien officiel. Un artiste qui
  n'a plus accès au catalogue complet peut donc continuer à travailler sur ses
  candidatures en cours.

### 3. Modèle de données

**`ArtistProject`** (table `artist_projects`) : un projet de l'artiste.
`user`, `title`, `description`, `status` (enum `ArtistProjectStatus` : en cours, en
pause, terminé), `startDate` et `endDate` facultatives, `budgetInCents` facultatif,
`notes`, `createdAt`, `updatedAt`. `disciplines` (ManyToMany vers `Discipline`, table
`artist_project_disciplines`) : sert aux opportunités suggérées pour ce projet.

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
| `amountRequestedInCents`, `amountObtainedInCents` | montants demandé et obtenu, facultatifs (même convention en centimes que `Course::priceInCents`) |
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
vient de l'IA, pour l'afficher comme « suggérée »).

**`ArtistDocument`** (table `artist_documents`) : un document de la **bibliothèque** de
l'artiste (CV, dossier artistique, budget, revue de presse…), avec une catégorie et
une taille, rattachable à plusieurs candidatures et projets (tables de jointure
`application_documents` et `project_documents`). Raison : un artiste réutilise le même
CV et le même dossier pour la plupart de ses candidatures ; il ne doit pas les
téléverser à chaque fois.

**`ArtistText`** (table `artist_texts`) : un texte produit avec l'aide de l'IA de
rédaction. Rattaché à une candidature ou à un projet ; `kind` (note d'intention,
présentation, bio, relecture, budget), `answers` (JSON : les réponses de l'artiste aux
questions de départ), `content` (le texte, modifiable), `createdAt`, `updatedAt`.

**`AiUsage`** (table `ai_usages`) : le journal des appels à l'IA. `user` (vide pour
l'IA partagée), `feature`, `family` (enum `AiFamily` : partagée, rapide, rédaction),
`provider`, `model`, `inputTokens`, `outputTokens`, `estimatedCostEur` (numérique),
`createdAt`. Il sert à compter les quotas, à appliquer le plafond global et à suivre
les dépenses.

**Sur `Resource`** : `applicationSummary` (texte : l'essentiel de l'appel),
`applicationChecklist` (JSON, liste de libellés) et `applicationGuideGeneratedAt`.
Produits **une fois par opportunité** et partagés par tous les artistes (voir §6.3).

**Sur `User`** : `atelierCalendarToken`, le jeton secret du lien vers l'agenda.

### 4. Fusion des favoris

- Migration : chaque ligne de `resource_favorites` devient une candidature à l'étape
  « À étudier », sans projet, avec la même date d'ajout. L'ancienne table est supprimée
  dans une migration séparée, une fois la reprise vérifiée en production.
- Le **cœur** de la fiche et le **swipe droite** de l'accueil gardent la même route et le
  même comportement visible : ils créent (ou retirent) une candidature « À étudier ».
  Le message de confirmation devient « Ajoutée à ton atelier ».
- **Retirer le cœur** d'une candidature qui contient du travail (notes, tâches,
  documents, projet, montants, ou étape au-delà de « À étudier ») demande une
  confirmation : on ne détruit pas en silence le travail d'un artiste.
- Le compteur public « N artistes intéressés » sur la fiche compte les candidatures du
  catalogue, toutes étapes confondues.
- `/resources/favorites` redirige (301) vers l'onglet Candidatures.

### 5. Parcours principaux

- **Depuis le catalogue** : cœur ou swipe → candidature « À étudier ». Sur la fiche
  d'une opportunité déjà retenue, un lien « Voir dans mon atelier » et un choix rapide
  du projet de rattachement.
- **Candidature extérieure** : bouton « Candidature extérieure » dans l'atelier ;
  titre, organisme, lien, date limite, montant, projet facultatif. Les abonnés peuvent
  pré-remplir le formulaire depuis le lien (IA rapide).
- **Projet** : bouton « Nouveau projet » ; sur la fiche du projet, ses candidatures
  (avec leur étape et leur date limite), son **plan de financement** (budget, obtenu,
  en attente, reste à trouver, calculés à partir des montants des candidatures : rien
  à recopier), ses tâches, ses notes, ses documents, et pour les abonnés les
  opportunités du catalogue qui lui correspondent (moteur de matching d'ADR-0021, à
  partir des disciplines du projet : aucun coût d'IA).
- **Fiche de travail d'une candidature** : étape, projet, date limite officielle et
  personnelle, montant, l'essentiel de l'appel, checklist, notes, documents rattachés,
  rappels, et le panneau de l'assistant IA (§6).
- **Kanban** : glisser-déposer (même technique « pointer events » que l'Espace projets,
  souris et appui long au doigt). Sur mobile, un sélecteur d'étape sur chaque carte
  remplace le glisser-déposer. Chaque carte affiche le titre, l'organisme, l'origine,
  le projet, la date limite (rouge si ≤ 7 jours) et l'avancement de la checklist
  (3/7). « Acceptée / Refusée / Abandonnée » sont repliées dans une colonne
  « Résultats ».
- **Lien vers mon agenda** : un flux iCal privé (URL avec `atelierCalendarToken`,
  régénérable si le lien a fuité) que l'artiste ajoute à Google Agenda ou au
  calendrier de son téléphone. Il contient les dates limites et les tâches datées, et
  se met à jour seul.

### 6. L'IA dans l'atelier

#### 6.1 Principes

- **Rien de personnel n'est envoyé à l'IA sans un clic de l'artiste.** L'IA partagée
  n'envoie que le texte public de l'opportunité, jamais de données d'artiste.
- **L'IA aide, elle n'écrit pas à la place de l'artiste.** La rédaction part des
  réponses de l'artiste à quelques questions, garde ses mots, et le texte reste
  entièrement modifiable. Raison : les jurys repèrent les textes génériques, et Bazaart
  ne doit pas porter la responsabilité d'un dossier refusé.
- Les suggestions (checklist, tâches du rétroplanning, champs pré-remplis) sont
  marquées « suggérée » et l'artiste les accepte ou les corrige.
- Mêmes garde-fous contre l'injection de consignes que `OpportunityEnrichmentService` :
  texte tiers entre délimiteurs, dans le message utilisateur, jamais dans le système.
- En cas d'échec de l'IA : message clair, l'artiste peut faire la même chose à la main,
  et l'action ne compte pas dans son quota.

#### 6.2 Trois familles d'IA

| Famille | Fonctions | Modèle | Qui | Coût |
|---|---|---|---|---|
| **IA partagée** | l'essentiel de l'appel, checklist des pièces | Mistral Small, Claude Haiku en secours (comme le scraping) | tout le monde | ≈ 0,002 € par opportunité, une seule fois |
| **IA rapide** | remplir une candidature depuis un lien, « Suis-je éligible ? », rétroplanning | Mistral Small, Claude Haiku en secours | Membre (30 par mois), Pro (200 par mois) | ≈ 0,001 à 0,002 € par action |
| **Rédaction** | note d'intention, présentation du projet, bio adaptée à l'appel, relecture avec la grille de l'appel, aide au budget prévisionnel | Claude Sonnet (ou Opus, voir les questions ouvertes) | Membre (3 par mois), Pro (30 par mois) | ≈ 0,06 € par texte avec Sonnet, ≈ 0,11 € avec Opus |

#### 6.3 IA partagée : l'essentiel de l'appel et la checklist

- Préparés **une fois par opportunité**, la première fois qu'un artiste ouvre la fiche
  de travail d'une candidature du catalogue, puis enregistrés sur la `Resource` et
  réutilisés pour tous. Le coût suit la taille du catalogue, pas le nombre d'artistes.
- Source : la rubrique « Comment candidater », la description et, si besoin, la page
  officielle déjà utilisée par `OpportunityEnrichmentService`.
- Affichage dans un **Turbo Frame chargé en différé** (`loading="lazy"`) : la page
  s'affiche tout de suite et le résumé arrive quand il est prêt. Délai maximal de
  20 s (Messenger n'a qu'un transport `sync`).
- L'essentiel de l'appel : 5 lignes (pour qui, combien, quand, quelles pièces).
- La checklist est recopiée dans la candidature si elle n'a encore aucune tâche ; les
  lignes restent modifiables et supprimables.
- Un admin peut corriger ou régénérer ces deux textes depuis l'admin.

**Avertissement affiché** sous chaque checklist suggérée : « Liste préparée
automatiquement à partir de la fiche. Vérifie les pièces demandées sur le site
officiel avant de déposer. » Raison : une IA peut oublier une pièce, et une pièce
manquante peut faire rejeter un dossier. Bazaart ne doit pas donner l'impression de
garantir la liste.

#### 6.4 IA rapide

- **Remplir depuis un lien** : la page donnée par l'artiste est lue en passant par
  `SsrfGuard` (le lien n'a pas été vérifié par l'équipe), puis l'IA propose titre,
  organisme, date limite, montant et checklist. L'artiste valide le formulaire.
- **« Suis-je éligible ? »** : envoie les critères de l'opportunité et le strict
  nécessaire du profil (disciplines, statut juridique, territoire ; jamais le nom,
  l'email ni les coordonnées). Réponse « probablement oui / probablement non / à
  vérifier », avec les points à vérifier. Jamais un verdict.
- **Rétroplanning** : à partir de la date limite et de la checklist, propose des tâches
  datées que l'artiste accepte en un clic.

#### 6.5 Rédaction et relecture

- L'artiste répond à 5 questions courtes (son projet, ce qui le rend unique, ce qu'il
  attend de l'aide…). L'IA en tire un premier jet dans sa voix, enregistré comme
  `ArtistText` et modifiable. La relecture compare un texte de l'artiste à la grille de
  l'appel et propose des améliorations, sans réécrire le texte à sa place.
- Chaque génération ou relecture compte pour un texte.
- Un texte long met de 30 à 90 secondes à s'écrire : trop pour un appel synchrone
  classique. **Proposition** : afficher le texte au fur et à mesure qu'il s'écrit
  (réponse en flux, `StreamedResponse`), ce qui évite de faire tourner un worker
  Messenger en plus. Solution de repli : un transport Messenger asynchrone sur Redis,
  déjà présent dans la stack. À trancher au début du lot 6.

#### 6.6 Quotas, coûts et plafond

- Les quotas se comptent par **mois civil** dans `ai_usages`. Un quota non utilisé
  n'est pas reporté. Quand il est atteint : message clair et lien vers l'offre
  supérieure ; pas d'achat à l'unité en V1.
- Coût maximal d'un abonné qui utilise tout son quota (tarifs relevés le 17/12/2026,
  1 $ compté pour 1 € pour arrondir au-dessus) : **Membre ≈ 0,25 € par mois**
  (0,40 € avec Opus), **Pro ≈ 2,20 € par mois** (3,70 € avec Opus). Hypothèses :
  Mistral Small 0,20 $ / 0,60 $ par million de tokens lus / écrits (haut de la
  fourchette publiée), Claude Sonnet 2 $ / 10 $, Claude Opus 4 $ / 20 $ ; une note
  d'intention ≈ 8 000 tokens lus et 4 000 écrits.
- **Plafond global mensuel**, en plus des quotas : un montant dans les réglages de
  l'application (`SettingService`). Quand la somme du mois dans `ai_usages` l'atteint,
  l'IA rapide et la rédaction sont suspendues pour tous jusqu'au mois suivant, avec un
  message, et l'équipe est prévenue. Les plafonds de dépense des comptes Mistral et
  Anthropic sont réglés aussi, en dernier rempart. Raison : un bug ou un abus qui ferait
  partir les appels en boucle ne doit pas coûter cher.

#### 6.7 Données personnelles

- La politique de confidentialité liste les fournisseurs d'IA : Mistral (hébergé en
  Europe) pour l'IA partagée et rapide, Anthropic (États-Unis) pour la rédaction et en
  secours.
- Avant le lot 6, vérifier les conditions de chaque fournisseur sur la conservation des
  données et leur usage pour l'entraînement, et choisir les options les plus
  protectrices.

### 7. Documents, confidentialité et RGPD

- Stockage **hors du dossier public**, dans `var/secure_uploads/artist-docs/`, comme
  les pièces d'identité des créateurs (`CreatorDocumentStorage`) ; nom de fichier
  aléatoire ; téléchargement uniquement par le propriétaire, via un contrôleur et un
  voter (`AtelierVoter`).
- Formats : PDF, JPG, PNG. **5 Mo par fichier** ; espace par artiste selon l'offre :
  **20 Mo** (Gratuit), **100 Mo** (Membre), **300 Mo** (Pro). Raison : le serveur est
  une seule machine, et le stockage est un coût qui grandit avec chaque artiste.
- **Tout l'atelier est privé** : projets, candidatures, notes, tâches, textes et
  documents ne sont visibles par personne d'autre que l'artiste, admins compris (pas
  d'écran admin pour les consulter). Seul le compteur anonyme « N artistes
  intéressés » sort de l'atelier.
- **RGPD** : projets, candidatures, tâches, notes, textes et liste des documents inclus
  dans l'export de données (`RgpdService::exportUserData`) ; fichiers physiquement
  supprimés à l'anonymisation du compte ; lignes d'`ai_usages` détachées de l'artiste
  (user mis à vide) pour garder les totaux de dépense.

### 8. Rappels

- Nouvelle commande quotidienne **`app:atelier:rappels`** (cron, 8 h heure de
  Guadeloupe), même modèle que `app:live:send-reminders`.
- Pour chaque candidature à l'étape « À étudier » ou « En préparation », avec une date
  limite connue (personnelle en priorité, sinon celle de la fiche) : rappel à
  **J-7** et à **J-1**. Même chose pour les tâches datées non cochées (rappel à J-1).
- Double canal : notification dans le site (nouveau `NotificationType::AtelierDeadline`)
  et email. L'email regroupe toutes les échéances du jour dans un seul message (pas un
  email par candidature).
- Le lundi, la même commande envoie aux abonnés le **récap de la semaine** (toutes les
  échéances des 7 jours à venir).
- L'artiste peut couper les rappels d'une candidature, ou tous ses rappels depuis ses
  préférences.
- Une candidature sans date limite ne déclenche aucun rappel ; la fiche de travail
  invite l'artiste à en saisir une.

### 9. Découpage en lots

Chaque lot est livrable et utile seul, et relu par `bazaart-reviewer` (PHPStan
niveau 6 + tests) avant le suivant.

1. **Socle de l'atelier et candidatures** : menu de l'espace, vue d'ensemble simple,
   visite guidée, candidatures du catalogue et extérieures, fusion des favoris
   (migration, cœur, swipe), Kanban et liste mobile, fiche de travail (étape, date
   limite, notes), tuile du tableau de bord.
2. **Projets et financement** : création, fiche projet, rattachement des candidatures,
   montants et plan de financement, notes de projet, filtre par projet, opportunités
   suggérées pour un projet.
3. **Tâches et calendrier** : checklists des candidatures et des projets, vue
   calendrier, lien vers l'agenda, recherche.
4. **Rappels** : commande quotidienne, notification et email, récap du lundi,
   préférences.
5. **Offres et documents** : niveaux d'offre dans le code (`SubscriptionTier`,
   `getTier()`), bibliothèque, rattachement, quotas de stockage par offre, RGPD. La
   vente de l'offre Pro (prix Stripe, page `/tarifs` à trois colonnes, CGV) ouvre
   quand son prix est fixé.
6. **IA** : IA partagée, IA rapide, rédaction et relecture, journal `ai_usages`,
   quotas, plafond global, écran admin de correction, politique de confidentialité.

**Plus tard**, après une première saison d'usage : proposer au catalogue une
opportunité extérieure utile à d'autres (l'équipe la vérifie avant de l'ajouter),
dossier en un clic (.zip), partage d'un projet en lecture, travail à plusieurs, plan
d'étapes d'un projet par l'IA.

### 10. Avancement

**Lot 1 livré le 17/12/2026** (relu par `bazaart-reviewer`). Choix d'implémentation à
connaître pour les lots suivants :

- **Migration** `Version20261217205550` : crée `opportunity_applications` avec les
  seuls champs du lot 1. `project` arrivera au lot 2, les montants au lot 2,
  `remindersEnabled` au lot 4, chacun avec sa migration. Elle ajoute aussi
  `users.atelier_tour_seen_at` et `users.atelier_checklist_hidden_at` (visite guidée
  vue, checklist « Bien démarrer » masquée).
- **Reprise des favoris** : chaque favori devient une candidature « À étudier » avec sa
  date d'ajout. `resource_favorites` reste en place, gelée, comme sauvegarde ; l'entité
  `ResourceFavorite` est marquée dépréciée. Sa suppression fera l'objet d'une migration
  séparée, une fois la reprise vérifiée en production.
- **Clé vers `resources`** en `RESTRICT` : une opportunité du catalogue n'est jamais
  supprimée par le code (elle est archivée), et une suppression ne doit pas effacer en
  silence le travail des artistes.
- **Accès** : `AtelierVoter` (`ATELIER_ACCESS`) réserve l'atelier aux comptes artistes.
  Le cœur n'apparaît que pour eux. Le swipe envoie `mode=add` : il ajoute, il ne
  retire jamais.
- **Ordre des cartes** : une carte ajoutée, déplacée ou changée d'étape passe en tête
  de sa colonne. La colonne « Résultats » contient trois zones de dépôt (acceptée,
  refusée, abandonnée).
- **Pastilles d'échéance** : même code couleur que le catalogue (`.pill-deadline` du
  kit : Piment à J-1 ou le jour même, Moutarde sous 10 jours), plutôt que « rouge sous
  7 jours », pour qu'une date se lise de la même façon partout sur le site.
- **Tableau de bord** : la tuile « Mon atelier » (candidatures en cours et 3 prochaines
  échéances) ; le raccourci « Favoris » devient « Atelier ».
- **Matching gratuit** : la limite de consultations n'est pas appliquée au cœur (un
  artiste qui voit la fiche l'a déjà consultée).
- **Double clic** : l'ajout depuis le catalogue verrouille la ligne de l'artiste le
  temps de la transaction, pour qu'un cœur et un swipe simultanés ne créent pas de
  doublon (ni d'erreur 500).
- **Table de sauvegarde et RGPD** : `resource_favorites`, gelée, n'est pas effacée par
  l'anonymisation d'un compte. Raison de plus pour la supprimer dès la reprise vérifiée.
  Mise à jour à l'intégration de main : la suppression d'un compte (`AccountErasureService`,
  ADR-0041) efface désormais ses favoris de cette table, et ses candidatures. Les comptes
  supprimés avant gardent des lignes, recopiées en candidatures par la migration : la
  commande `app:rgpd:effacer-comptes-supprimes` les efface.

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
- **Générer l'essentiel et la checklist pour toutes les opportunités pendant
  l'enrichissement** : coûterait un appel pour chaque opportunité, même celles
  qu'aucun artiste ne retient. La génération à la demande, puis partagée, coûte moins
  cher.
- **Une checklist IA propre à chaque artiste** (selon son profil) : plus personnalisée,
  mais un appel par artiste et par opportunité, et la checklist est la même pour tous
  les candidats d'un appel.
- **Toute l'IA réservée à l'offre la plus chère** : l'artiste gratuit ne verrait jamais
  ce que l'IA apporte, alors que l'IA partagée coûte presque rien et reste la meilleure
  vitrine.
- **IA illimitée pour le Pro** : un bug ou un abus pourrait coûter cher ; les quotas
  protègent sans gêner un usage normal.
- **Crédits d'IA achetés à l'unité** : facturation plus complexe, et les artistes ne
  raisonnent pas en tokens. À reconsidérer si des Pro épuisent régulièrement leur
  quota.
- **Une IA qui rédige le dossier complet** : textes génériques que les jurys repèrent,
  et Bazaart porterait la responsabilité des refus.

## Conséquences

- 9 nouvelles tables (`artist_projects`, `artist_project_disciplines`,
  `opportunity_applications`, `artist_tasks`, `artist_documents`,
  `application_documents`, `project_documents`, `artist_texts`, `ai_usages`),
  3 colonnes sur `resources`, 1 sur `subscriptions` (`tier`), 1 sur `users`
  (`atelierCalendarToken`), puis suppression de `resource_favorites` dans un second
  temps.
- `SubscriptionChecker` connaît désormais trois niveaux ; tout ce qui dépend de l'offre
  passe par `getTier()`, comme les verrous actuels passent par `isSubscribed()`.
- Un cron de plus (`app:atelier:rappels`), à ajouter à `docs/scraping-cron.md`.
- Un nouveau dossier de stockage à sauvegarder (`var/secure_uploads/artist-docs/`) et
  à prévoir dans le volume Docker de production.
- Stripe : deux nouveaux prix (Pro mensuel et annuel) ; page `/tarifs`, CGV et
  politique de confidentialité à mettre à jour.
- Un réglage de plus dans `app_settings` : le plafond mensuel de dépense d'IA.
- `CLAUDE.md` et le cahier des charges sont à mettre à jour au fil des lots.

## Questions ouvertes (à trancher par Gaëlle)

1. **Prix des offres** : garde-t-on 9,90 €/mois et 79 €/an pour Membre ? Quel prix pour
   Pro, au mois et à l'année ? (Avant l'ouverture de la vente du Pro, lot 5.)
2. **Modèle de rédaction** : Claude Sonnet, ou Claude Opus qui écrit mieux mais coûte
   presque deux fois plus par texte (≈ 0,11 € au lieu de 0,06 €) ? (Avant le lot 6.)
3. **Essai d'un mois** : niveau Membre (proposé, avec 3 textes pour essayer) ou niveau
   Pro, pour faire découvrir toute l'IA ? (Avant le lot 5.)
4. **Plafond global d'IA** : quel montant par mois au départ ? (Avant le lot 6.)
5. **Nom de l'espace** : ~~« Mon atelier » est un nom de travail~~. Tranché le
   17/12/2026 : « Mon atelier » est gardé pour le lot 1. Il reste modifiable plus tard
   (libellés des gabarits et du menu).
6. **Formats de documents** : PDF, JPG et PNG suffisent-ils, ou faut-il aussi accepter
   les fichiers Word ? (Avant le lot 5.)
7. **Favoris des comptes non artistes** : ~~la migration recopie les favoris de tous les
   comptes, mais l'atelier est réservé aux artistes. Un compte structure ne voit donc plus
   ses anciens favoris, et ils comptent toujours dans « N artistes intéressés ». Faut-il
   ouvrir une liste simple aux structures, retirer ces lignes du compteur, ou laisser
   ainsi ?~~ Tranché le 18/12/2026 (ADR-0044) :
   - une structure validée n'a pas d'atelier. Ses anciens favoris et candidatures restent
     en base, cachés. Aucune liste n'est ouverte aux structures ;
   - une personne inscrite avec le choix « Structure » n'a pas d'atelier non plus, même
     avant la validation ;
   - un artiste qui demande à devenir structure garde son atelier jusqu'à la validation ;
   - le compteur « N artistes intéressés » compte encore ces lignes pour l'instant (à
     confirmer par Gaëlle, question 5 d'ADR-0044) ;
   - correction de la première version de cette question : un artiste qui n'a pas fini
     son inscription (profil incomplet) a `ROLE_ARTIST` depuis ADR-0029, et voit donc son
     atelier.
