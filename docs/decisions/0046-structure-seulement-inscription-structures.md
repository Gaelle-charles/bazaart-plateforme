# ADR-0046 : inscription des structures et règle « Structure seulement »

- **Date** : 2026-12-18
- **Statut** : arbitré
- **Décidé par** : Gaëlle (choix par défaut du lead dev signalés « à confirmer »)
- **Révise** : ADR-0029 (double rôle artiste et structure) et ADR-0040 (question 7)
- **Numéro** : écrit d'abord sous le numéro 0044, renuméroté 0046 le 28/12/2026 en
  intégrant main, où 0044 est déjà l'ADR des versements (n°30) et 0045 celui des
  adresses email insensibles aux majuscules (n°31 et n°32).

## Contexte

Constats du 18/12/2026 :

- Le sélecteur « Artiste / Organisation » de `/register` n'était lu par personne : tout
  compte devenait artiste (ADR-0029), même après le choix « Organisation ».
- Une structure validée gardait `ROLE_ARTIST`, donc Mon atelier, le matching et
  l'annuaire des artistes. ADR-0029 avait accepté ce double rôle, « affinable plus tard
  si besoin ».
- Un refus effaçait la date de demande : l'écran « Demande refusée » ne pouvait jamais
  s'afficher, et la structure ne voyait pas que sa demande avait été refusée.
- Aucun email de décision n'était envoyé, alors que la page de demande en promettait un.
- Les textes promettaient un annuaire des structures (prévu par ADR-0022, jamais
  construit), une adresse publique de structure et un email de contact public. Rien de
  cela n'existe : l'email de contact n'est visible que par la structure et par l'équipe.

Gaëlle a demandé (18/12/2026) que le choix artiste ou structure soit proposé dès
l'inscription. Elle attendait déjà, dans ADR-0029, que chaque compte soit clairement
artiste ou structure. Elle a aussi posé deux questions :

1. Un artiste peut-il ajouter des collectifs ?
2. Une structure (association, coopérative) peut-elle ajouter des artistes ?

Les décisions D1 à D13 ont été arbitrées par Gaëlle le 18/12/2026. Le lead dev a complété
les cas qu'elles ne couvraient pas : ces choix sont signalés **[à confirmer]** et repris
dans les questions ouvertes. Ils ne bloquent pas le lot.

## Options envisagées

1. **A. Double rôle** (état actuel) : simple, mais une structure voit des outils
   d'artiste (Mon atelier, matching) et figure dans l'annuaire des artistes.
2. **B. « Structure seulement »** : un compte est soit artiste, soit structure. Une
   personne qui est les deux crée deux comptes, avec deux emails.
3. **C. Comptes à plusieurs profils**, avec un sélecteur de profil : propre, mais il faut
   refaire la sécurité et les voters.
4. **D. Rattachements** : des artistes rattachés à une structure, des collectifs
   rattachés à un artiste. Besoin réel (les deux questions de Gaëlle), mais sans usage
   défini pour l'instant.

## Décision

**Option B**, détaillée par les décisions D1 à D13. L'option D reste possible plus tard :
elle est notée dans les sujets hors périmètre.

### 1. La règle « Structure seulement »

- Une structure validée a `ROLE_STRUCTURE` et **jamais** `ROLE_ARTIST` dans ses rôles
  stockés (colonne `users.roles`).
- Conséquences acceptées par Gaëlle : une structure validée perd Mon atelier et le
  matching. Ses lignes de Mon atelier (`opportunity_applications`) restent en base,
  inaccessibles : rien n'est supprimé. Une personne à la fois artiste et structure a
  besoin de deux comptes, avec deux emails.
- Exception : un admin. `ROLE_ADMIN` hérite de `ROLE_ARTIST` par la hiérarchie de
  `security.yaml`. Un admin garde aussi son `ROLE_ARTIST` stocké tant qu'il est admin
  (validation, migration). Il n'est donc jamais « structure seulement »
  (`STRUCTURE_ONLY`) : même avec une structure validée, il garde l'accueil, la navigation
  et les outils d'un artiste, sans lien vers `/structure/dashboard`. La règle s'applique
  quand il perd `ROLE_ADMIN` : `AdminController::toggleAdmin()` appelle
  `StructureService::demoteAdmin()`, qui fait le calcul sur les rôles stockés (la
  promotion passe par `StructureService::promoteAdmin()`).
- Règle de code : une décision d'accès passe par un voter (`isGranted()`). Une
  modification de rôles se calcule sur les rôles stockés (`User::getStoredRoles()`),
  parce qu'un admin hérite de `ROLE_ARTIST`.
- `User::setRoles()` enregistre toujours une liste JSON. L'ancien code de promotion admin
  pouvait écrire un objet JSON, que les requêtes SQL sur les rôles ne savent pas lire.

### 2. Les quatre états d'un compte

`User::getStructureRequestStatus()` donne l'état de la demande de compte structure :
`null` (aucune demande en cours), `'to_send'` (choix « Structure » à l'inscription,
formulaire pas encore envoyé), `'pending'` (en attente de décision) ou `'rejected'`
(refusée, pas encore renvoyée). Ce n'est pas un rôle : `StructureVoter`
(`STRUCTURE_PENDING`, `STRUCTURE_ONLY`, `STRUCTURE_BECOME_ARTIST`) et `MatchingVoter`
(`MATCHING_FORM`) le combinent avec les rôles.

| État | Rôles stockés | Demande | Accueil | Après connexion | Page admin Utilisateurs |
|---|---|---|---|---|---|
| **A. Artiste** | `ROLE_ARTIST` (plus, le cas échéant, `ROLE_MODERATOR`, `ROLE_PROJECT`, `ROLE_ADMIN`) | `null` | matching ou cartes de swipe | page demandée, sinon `/dashboard` | « Artiste » |
| **B. Structure en attente** (choix « Structure » à l'inscription) | ni `ROLE_ARTIST` ni `ROLE_STRUCTURE` | `'to_send'`, `'pending'` ou `'rejected'` | bloc structure (statut et lien) | `'to_send'` : `/structure/register` ; sinon page demandée, sinon `/dashboard` (tuile de statut) | « Structure en attente » (ou « Structure refusée ») |
| **C. Artiste qui demande à devenir structure** | `ROLE_ARTIST`, gardé jusqu'à la validation | `'pending'` ou `'rejected'` | matching ou cartes (reste artiste) | comme A | « Artiste » et « Structure en attente » (ou « Structure refusée ») |
| **D. Structure validée** | `ROLE_STRUCTURE` (plus `ROLE_ADMIN`, `ROLE_MODERATOR` ou `ROLE_PROJECT` s'ils existaient), jamais `ROLE_ARTIST` (sauf un admin, tant qu'il est admin) | `null` | « Publier une offre » et « Mon espace structure » | page demandée, sinon `/structure/dashboard` | « Structure » |

« Page demandée » veut dire une page de ce site, mémorisée avant la connexion. Une page
refusée au compte reste refusée après la connexion. Dans la colonne « Après connexion »,
un admin arrive sur le tableau de bord admin, et un membre de l'Espace projets
(`ROLE_PROJECT`) sur la vue de ses projets, à la place de `/dashboard` ou de
`/structure/dashboard` (règles antérieures, gardées ; ordre complet dans
`PostLoginRedirectResolver`).

Transitions :

```
B(to_send) --envoi du formulaire--> B(pending) --validation--> D
                                    B(pending) --refus-------> B(rejected) --renvoi--> B(pending)
B(to_send) ou B(rejected) --« Je suis finalement artiste »--> A
A --envoi du formulaire (case cochée)--> C(pending) --validation--> D (perd ROLE_ARTIST)
                                         C(pending) --refus-------> C(rejected) --renvoi--> C(pending)
```

Cas résiduels : un membre sans rôle et sans demande (compte ancien ou rétrogradé) garde le
comportement actuel. Le formulaire de matching lui donne `ROLE_ARTIST` (ADR-0026,
ADR-0029). Même chose pour un compte qui n'a que `ROLE_PROJECT` (Espace projets,
ADR-0037). La migration donne `ROLE_ARTIST` aux membres sans étiquette, sauf
`ROLE_PROJECT` (point 12).

### 3. Le choix à l'inscription, avec Google (D1 et D2)

- `/register` propose deux choix : « Artiste » (par défaut) et « Structure ».
  `/register?profil=organisation` présélectionne « Structure ».
- « Artiste » : `ROLE_ARTIST` dès l'inscription, comme le prévoit ADR-0029. Une valeur
  absente ou inconnue donne « Artiste » (liste blanche).
- « Structure » : aucun rôle stocké, et la date du choix est enregistrée
  (`users.structure_requested_at`). Le nom d'artiste n'est pas demandé. Ce marqueur est
  en base, pas en session : un lien de confirmation ouvert dans un autre navigateur mène
  quand même au bon formulaire.
- Après la confirmation de l'email (au premier comme au second clic), puis à chaque
  connexion tant que la demande n'est pas envoyée, la personne arrive sur
  `/structure/register`. Une page demandée avant la connexion est alors oubliée. Une fois
  la demande envoyée, plus aucune redirection forcée. Depuis le 29/12/2026, le second
  clic mène d'abord à la page de connexion, et un lien ouvert dans un autre navigateur
  demande le mot de passe de l'inscription (ADR-0043, complément du 29/12/2026).
- Si la limite de débit bloque l'inscription, le retour vers `/register` garde le choix
  « Structure ».
- **Google** : sur `/register`, le bouton Google porte le choix
  (`/connect/google?profil=organisation`). Le choix est gardé en session pendant
  l'aller-retour chez Google (`SignupProfileSessionService`). Il ne sert qu'à la création
  d'un compte, qui arrive alors sur `/structure/register`.
- Un compte Google existant garde ses rôles. Il est retrouvé quelle que soit la casse de
  l'adresse (ADR-0045) : « Alice@… » inscrite par le formulaire et « alice@… » donnée par
  Google sont le même compte. S'il n'a ni demande, ni structure validée, ni
  `ROLE_ADMIN`, la personne est prévenue (« Un compte existe déjà avec cette adresse. Pour
  en faire un compte structure, envoyez la demande ci-dessous. ») et arrive sur
  `/structure/register`.
- Le bouton Google de `/login` ne porte jamais de choix : le défaut reste « Artiste ».

### 4. Le libellé « Structure »

- Sur la page d'inscription, le choix s'appelle « Structure », et non « Organisation »
  comme dans l'ancien sélecteur. Raison : c'est le vocabulaire de Gaëlle (« artiste ou
  structure ») et celui de tout le parcours qui suit (formulaire structure, espace
  structure, emails). Le cahier des charges appelait déjà le profil d'organisation
  « Structure » dans l'interface (§5.1).
- Ce choix a été fait après la relecture de la spécification : la question ouverte
  « Organisation ou Structure » est tranchée. Gaëlle l'a confirmé le 19/12/2026.
- Les pages qu'une structure voit suivent ce libellé : « Ma structure », « Modifier ma
  structure » et « Nom de la structure » sur le profil de la structure, « Profil de
  structure requis » sur la page de publication d'une offre, « Demandes de compte
  structure » dans l'administration.
- Les valeurs techniques restent `organisation` : champ caché `profile_type`, adresse
  `?profil=organisation`, `SignupProfileType::Organisation`. L'entité reste
  `OrganizationProfile`. Changer un libellé ne touche ni aux adresses ni aux données.

### 5. Ce que voit un compte structure (D3 et D6)

- **Accueil** : jamais le formulaire de matching pour les états B et D, mais un bloc
  structure. En attente : le statut de la demande et un lien. Validée : « Publier une
  offre » et « Mon espace structure ».
- **Pas d'outils d'artiste** pour les états B et D : ni Mon atelier (`AtelierVoter`
  inchangé, `ROLE_ARTIST` seulement), ni formulaire de matching, ni onboarding artiste
  (étapes 1 à 4), ni liens « Profil public » et « Paramètres » artiste dans la
  navigation. Ces écrans ne donnent jamais `ROLE_ARTIST` à ces comptes
  (`MatchingVoter::MATCHING_FORM`, et une garde dans `OnboardingService::saveStep2()`).
- **Tableau de bord** d'un compte en attente : pastille « Structure en attente » (ou
  « Demande structure refusée ») et tuile de statut, avec un lien vers
  `/structure/register`.
- **Catalogue** : mêmes règles que pour tout compte connecté (`FreemiumVoter` inchangé).
- **Annuaire des artistes** : seulement les comptes qui ont `ROLE_ARTIST` stocké et ne
  sont pas anonymisés. Une structure qui avait un profil artiste n'y figure plus.
- **État C** : l'artiste qui demande à devenir structure garde `ROLE_ARTIST`, Mon atelier
  et le matching jusqu'à la validation.

### 6. Validation par l'équipe (D4)

- Possible seulement pour une demande en attente. Sinon : « Cette demande a déjà été
  traitée. », et rien ne change. La demande d'un compte supprimé ne peut plus être
  traitée.
- Rôles stockés : ajout de `ROLE_STRUCTURE`, retrait de `ROLE_ARTIST`. `ROLE_ADMIN`,
  `ROLE_MODERATOR` et `ROLE_PROJECT` sont gardés. Un admin garde `ROLE_ARTIST` (point 1).
- Quand `ROLE_ARTIST` est retiré, l'alerte email des nouvelles opportunités est coupée
  (`resource_alerts.notify_on_new_resource = false`), sans rien supprimer. Un abonnement
  en cours n'est pas résilié. **[à confirmer, question 1]**
- Même coupure à la rétrogradation d'un admin qui finit sans `ROLE_ARTIST` stocké
  (structure validée, demande de compte structure, compte supprimé) : il perd le
  matching en perdant `ROLE_ADMIN` (`StructureService::demoteAdmin()`). Le message
  affiché à l'admin qui rétrograde le dit (« Son alerte email sur les nouvelles
  opportunités est coupée : ce compte n'a plus accès au matching. »). Sans cette règle,
  l'alerte d'un admin qui a une demande resterait active pour toujours : la validation
  ne la coupe que lorsqu'elle retire un `ROLE_ARTIST` stocké. **[à confirmer,
  question 1]**
- Profil : `is_structure_partner = true`, date et auteur de la validation enregistrés.
  `users.structure_requested_at` est remis à vide. La date de demande est gardée
  (historique).
- Un email part à l'adresse de connexion du compte, avec l'objet « [Bazaart] Votre
  structure est validée ». Le message affiché à l'admin donne cette adresse, ou le
  prévient si l'envoi a échoué.
- Dans la liste des demandes, la puce « Compte artiste » prévient l'admin : la
  validation retirera Mon atelier et le matching à ce compte.

### 7. Refus et « Je suis finalement artiste » (D5)

- Refus : la date du refus est enregistrée (`organization_profiles.structure_rejected_at`).
  La date de demande est gardée et les rôles ne changent pas.
- Un email part à l'adresse de connexion, avec l'objet « [Bazaart] Votre demande de compte
  structure ». Il ne donne pas de motif. **[à confirmer]**
- La demande sort de la liste « Structures en attente » et du badge du menu admin.
- `/structure/register` affiche l'écran « Demande refusée », le bouton « Corriger et
  renvoyer ma demande » et le formulaire prérempli. Un renvoi repasse la demande en
  attente, en fin de file (date de refus effacée, date de demande remise à maintenant).
- « Je suis finalement artiste » est proposé à un compte qui n'a ni `ROLE_ARTIST` ni
  `ROLE_STRUCTURE` (donc jamais à un admin), quand sa demande est refusée. Il l'est aussi
  quand la demande n'est pas encore envoyée **[à confirmer]** : sinon, une personne qui a
  choisi « Structure » par erreur serait renvoyée vers le formulaire à chaque connexion.
  Il est refusé pendant l'examen d'une demande.
- Ce bouton (formulaire POST avec jeton CSRF) donne `ROLE_ARTIST`, efface le marqueur et
  les dates de demande, et garde la session ouverte (`Security::login()`). La personne
  arrive ensuite à l'étape 2 de l'onboarding, ou sur `/dashboard` si l'onboarding est
  déjà fait. Le profil d'organisation non validé reste en base.

### 8. Un artiste qui demande à devenir structure (D7)

- `/structure/register` reste ouvert aux artistes, avec un avertissement et une case
  obligatoire. Sans la case : message d'erreur (code 422), et rien n'est enregistré. Un
  admin n'a ni avertissement ni case : il garde ses rôles stockés.
- Si le compte a un abonnement Stripe en cours, l'avertissement le dit et donne le lien
  de gestion de l'abonnement : la validation ne résilie rien. **[à confirmer, question 1]**
- Tableau de bord artiste : un lien discret « Vous représentez une structure ? », ou une
  ligne de statut si une demande existe.

### 9. Type de structure et formulaire (D8)

- Liste déroulante obligatoire de 10 valeurs (`StructureType`) : association,
  coopérative, collectif ou compagnie, galerie, lieu de diffusion, festival, centre de
  résidence, organisme de formation, institution publique, autre.
- Le type est stocké sur le profil (`organization_profiles.structure_type`). La colonne
  accepte le vide, pour les profils existants : une structure validée avant ce lot
  choisit son type la prochaine fois qu'elle modifie son profil (champ obligatoire). Le
  type est visible dans la liste admin des demandes et sur la page Utilisateurs.
- La demande et la page de profil d'une structure validée passent par la même validation
  (`StructureApplicationData`). Les longueurs suivent les colonnes, la description est
  limitée à 5 000 caractères **[à confirmer]**, et le site web doit être une adresse
  `http` ou `https`. En cas d'erreur, la saisie est gardée (code 422).
- Le texte saisi doit être de l'UTF-8 valide, sans octet nul. Sinon, un seul message
  (« Le formulaire contient des caractères non reconnus. Merci de corriger votre
  saisie. ») et rien n'est enregistré : avant ce contrôle, une telle saisie donnait une
  erreur 500 à l'enregistrement.
- Si l'enregistrement du profil échoue après l'envoi d'un nouveau logo,
  `OrganizationProfileService::saveProfile()` efface ce nouveau fichier ; l'ancien logo
  est gardé.

### 10. Emails de décision

- Deux emails, envoyés par `StructureNotifier` après l'enregistrement de la décision :
  validation et refus. Expéditeur : `noreply@bazaart.fr`. Destinataire : l'adresse de
  connexion du compte, et non l'email de contact de la structure. Textes en « vous ».
- Un échec d'envoi n'annule pas la décision : il est écrit dans le journal, et le message
  affiché à l'admin le dit.
- Aucun email à l'envoi de la demande : le message affiché et l'écran « Demande envoyée »
  suffisent. Aucun email à l'équipe à l'arrivée d'une demande (hors périmètre) : le badge
  du menu admin reste le seul signal.

### 11. Textes honnêtes (D9)

- Plus de promesse d'annuaire des structures ni d'adresse publique de structure. Les
  lignes « URL publique » de l'espace structure et « Profil public : bazaart.fr/… » du
  tableau de bord disparaissent : ces adresses n'existent pas.
- L'email de contact n'est plus présenté comme public : il n'est visible que par la
  structure et par l'équipe Bazaart.
- La promesse d'email reste, puisque les emails partent désormais.
- Le délai « 48 h ouvrées » n'apparaît plus qu'une fois, sur l'écran « Demande envoyée ».
  Ailleurs : « vous recevrez un email dès qu'une décision sera prise ».
- « Vous » pour les structures, « tu » pour les artistes, « Bazaart » dans tout texte
  modifié, aucun tiret long dans les nouveaux libellés (sauf, pour l'instant, le titre
  des onglets, « Titre — Bazaart » : question 9). Les pages et messages destinés
  aux structures disent « opportunités recommandées », jamais « matching ».
- **Confirmation de l'adresse** (décision de Gaëlle du 19/12/2026, question 6) :
  - l'email de confirmation, sujet compris (« [Bazaart] Confirmez votre adresse
    email »), vouvoie un compte structure ou une demande de compte structure
    (`User::isAddressedAsStructure()` : `ROLE_STRUCTURE` stocké ou demande en cours,
    sans `ROLE_ARTIST` ni `ROLE_ADMIN` stockés). Il part à l'adresse du compte
    lui-même : le pronom peut donc suivre le compte. Les artistes restent tutoyés ;
  - la page « Vérifiez votre boîte mail » vouvoie juste après une inscription
    « Structure » faite dans ce navigateur, et tutoie après une inscription « Artiste » :
    `PendingVerificationSessionService` garde en session l'adresse et le choix fait à
    l'inscription ;
  - sans ce souvenir (autre navigateur, session expirée, adresse saisie à la main pour
    recevoir un nouveau lien), la page et ses messages passent au neutre (« Confirmation
    de l'adresse email », tournures sans « tu » ni « vous »). Le pronom n'est jamais
    choisi d'après le compte de l'adresse saisie : il révélerait qu'une adresse
    appartient à une structure (même règle d'anti-énumération qu'ADR-0043). Le refus de
    connexion d'une adresse pas encore confirmée (`UserChecker`) et le lien invalide ou
    expiré passent au neutre pour la même raison. Une adresse qui ne diffère de celle
    de l'inscription que par les majuscules est la même adresse (ADR-0045) : elle garde
    le pronom (`PendingVerificationSessionService::voice()`) ;
  - ces textes neutres valent pour tout le monde : les artistes y perdent aussi le « tu »
    qu'ils avaient avant ce lot (« Vérifie ta boîte mail », « Connecte-toi pour
    continuer »). C'est un écart voulu à « les artistes restent tutoyés », à faire
    confirmer par Gaëlle **[à confirmer, question 6]** ; détail dans ADR-0043
    (complément du 28/12/2026).

### 12. Migration des données au déploiement (D10)

Migration `Version20261218100000`, en une seule transaction : si une étape échoue, rien
n'est appliqué.

- Schéma : `users.structure_requested_at`, `organization_profiles.structure_type` et
  `organization_profiles.structure_rejected_at`, toutes nullables.
- Étape a : les rôles stockés en objet JSON (`{"0":"ROLE_ARTIST","2":"ROLE_ADMIN"}`) sont
  remis en liste JSON. Sans elle, les étapes suivantes rateraient ces comptes.
- Étape b, D10 (a) : `ROLE_ARTIST` pour les comptes sans étiquette : non anonymisés, ni
  `ROLE_ADMIN`, ni `ROLE_PROJECT`, ni `ROLE_STRUCTURE`, sans choix « Structure » à
  l'inscription, sans demande en attente ni structure validée (filet de sécurité
  d'ADR-0029). Une demande refusée ne protège pas le compte, qui devient artiste. Au
  déploiement, les anciens refus ont de toute façon perdu leur date de demande.
- Étape c : l'alerte email des structures qui vont perdre `ROLE_ARTIST` est coupée (même
  règle qu'à la validation, question 1).
- Étape d, D10 (b) : `ROLE_ARTIST` est retiré à tout compte `ROLE_STRUCTURE`, sauf un
  admin.
- Les comptes `ROLE_STRUCTURE` sans profil partenaire sont listés et corrigés à la main
  avant le déploiement (requête 4 de la section « Mise en service »). Sinon, ils
  perdraient `ROLE_ARTIST` sans avoir accès à l'espace structure.
- `down()` remet `ROLE_ARTIST` aux comptes `ROLE_STRUCTURE`, remet les demandes refusées
  dans l'ancien état (date de demande effacée), puis supprime les trois colonnes. Il ne
  sait pas qui avait `ROLE_ARTIST` avant : il le donne aussi aux structures qui ne l'ont
  jamais eu. Il n'annule pas l'étape b et ne rallume pas les alertes coupées. Les comptes
  « Structure » dont la demande n'est pas envoyée perdent leur marqueur et redeviennent de
  simples membres : l'ancien code leur montre le formulaire de matching. Le type de
  structure déclaré est perdu. Ces limites sont acceptées.

### 13. Choix faits pendant la relecture

- **Alerte email coupée** quand `ROLE_ARTIST` est retiré (validation et migration) et
  quand un admin rétrogradé finit sans `ROLE_ARTIST` stocké (point 6).
  Raison : l'alerte sert le matching artiste, et sa page de réglage est réservée aux
  abonnés après l'essai gratuit. Une structure sans abonnement ne pourrait plus
  l'arrêter. **[à confirmer, question 1]**
- **`/dashboard` gardé pour les structures.** C'est la seule page qui donne le lien visio,
  l'adresse exacte et l'annulation des inscriptions aux événements et formations, ainsi
  que la tuile d'abonnement. Il s'adapte à une structure validée : nom de la structure,
  pastille « Structure », tuile « Mon espace structure » à la place du profil artiste,
  pas de liste de complétude artiste. L'arrivée sur `/structure/dashboard` ne se fait
  qu'après la connexion : `/dashboard` n'est jamais redirigé.
- **Renvoi depuis Mon atelier** : un compte structure (états B et D) qui ouvre une page
  de Mon atelier (favori du navigateur, ancien lien `/resources/favorites`, page
  mémorisée avant la connexion) est renvoyé vers son espace avec un message, au lieu
  d'une page 403 (`AtelierAccessDeniedHandler`).
- **Pages de profil réservées** : les pages du profil artiste (`/profile/artist`,
  `/profile/artist/edit`) sont refusées aux états B et D, et aucun profil artiste n'est
  créé pour eux. Les pages du profil d'organisation (`/profile/organization`,
  `/profile/organization/edit`) sont réservées aux structures validées : avant la
  validation, le profil se complète et se corrige dans le formulaire de demande.
- **Paramètres du compte et droit de rectification** : le lien « Paramètres » de la
  barre latérale mène au profil artiste pour un artiste et au profil de la structure
  pour une structure validée ; une demande de compte structure a « Ma demande
  structure » (`/structure/register`) à la place. Les liens du droit de rectification
  de « Mes données » (`/profil/rgpd`) et de la politique de confidentialité
  (`/confidentialite`) suivent la même règle ; un visiteur va vers le profil artiste,
  comme avant (la page demande la connexion).
- **Contrôle du logo** : le type est lu dans le contenu du fichier (JPEG, PNG ou WebP),
  5 Mo au plus, sans SVG. Le nom et l'extension du fichier enregistré sont choisis par
  le serveur. Raison de sécurité : seul un fichier image doit pouvoir être enregistré
  comme logo.
- **RGPD** : l'export de données contient le profil d'organisation et le marqueur de
  demande. L'anonymisation efface en place le profil d'organisation (nom remplacé par
  « Compte supprimé », comme pour tout compte supprimé, ADR-0041 ; SIRET, email de
  contact, description, site, localisation et logo effacés ; dates d'une demande pas
  encore validée effacées) et le marqueur. Raison : ce lot ouvre l'inscription
  « Structure » au public, et crée donc ces données pour de nouveaux comptes.
  L'effacement passe par `AccountErasureService` (ADR-0041), qui appelle
  `OrganizationProfileService::anonymizeProfile()`.

## Conséquences

- **Déconnexion, une fois** : Symfony compare, à chaque requête, les rôles de la session
  à ceux de la base. Une validation déconnecte donc la personne une fois, si elle est
  connectée à ce moment-là ; l'email de validation le dit. « Je suis finalement
  artiste » la reconnecte aussitôt (`Security::login()`). La migration déconnecte aussi,
  une fois, chaque compte dont elle change les rôles.
- **Mon atelier d'une structure** : ses lignes restent en base, cachées, et comptent
  encore dans « N artistes intéressés » (question 5).
- **Deux comptes** pour une personne à la fois artiste et structure, avec deux emails.
- **Structures existantes** : la migration leur retire `ROLE_ARTIST`, donc Mon atelier et
  le matching, et coupe leur alerte email. Gaëlle prévient les personnes concernées avant
  le déploiement, à partir de la requête de contrôle 2. Un abonnement en cours n'est pas
  résilié.
- **Demandes d'artistes déjà en attente** au déploiement : elles ont été envoyées sans
  l'avertissement de conversion. Les valider retire `ROLE_ARTIST` sans accord explicite :
  contacter ces personnes avant de valider. La puce « Compte artiste » les signale.
- **Redirections après connexion** réunies dans `PostLoginRedirectResolver` (formulaire,
  Google, lien de confirmation). « Je suis finalement artiste » choisit sa propre suite
  (point 7). Changement assumé : la connexion Google suit désormais la page demandée
  avant connexion, comme le formulaire.
- **Comptes sans étiquette** restants : ils deviennent artistes (filet de sécurité
  d'ADR-0029).
- **Code** : 3 colonnes nullables et la migration `Version20261218100000` ; deux
  énumérations (`StructureType`, `SignupProfileType`) ; `StructureApplicationData`,
  `StructureDecisionResult`, `StructureNotifier`, `SignupProfileSessionService`,
  `PostLoginRedirectResolver`, `AtelierAccessDeniedHandler` et
  `PendingVerificationSessionService` (nouveaux) ; `StructureVoter` et `MatchingVoter`
  étendus ; `StructureService::promoteAdmin()` et `demoteAdmin()` ; quatre gabarits
  d'email, et une variante en « vous » de l'email de confirmation de l'adresse.
- **Documentation** : ADR-0029 (statut et mise à jour), ADR-0040 (question 7), ADR-0043
  (variante en « vous » de la confirmation de l'adresse), cahier des charges (publics,
  Ressourcerie, rôles, §5.8, planning), conventions du dépôt (`claude.md` : rôles et
  entité `User`) et `docs/a-voir-ensuite.md`.
- **À vérifier en recette** : un compte connecté dont les rôles changent n'arrive pas sur
  une page d'erreur ; l'admin voit un avertissement quand l'email de décision ne part pas
  (aucun test automatique ne couvre ce cas).

## Hors périmètre

Repris dans `docs/a-voir-ensuite.md`, à discuter plus tard :

- email à l'équipe à chaque nouvelle demande de compte structure ;
- annuaire ou page publique des structures ;
- plusieurs connexions pour une même structure ;
- collectifs rattachés à un artiste (première question de Gaëlle) ;
- artistes rattachés à une structure, association ou coopérative (seconde question de
  Gaëlle) ;
- purge des profils artistes des comptes supprimés (réglé depuis sur main : ADR-0041,
  effacement en place par `AccountErasureService`).

Également hors périmètre, repérés pendant l'étude :

- le formulaire admin « Créer un utilisateur », déjà cassé (réparé depuis sur main :
  `AuthService::createByAdmin()`, qui crée toujours un compte artiste) ;
- la page 404 sur l'ancienne page artiste d'un compte devenu structure (question 2) ;
- le durcissement du service des fichiers envoyés (ticket séparé) ;
- le lien de désinscription des emails d'alerte, qui mène à une page payante pour un
  compte gratuit ;
- le nom d'auteur dans le forum et le fil, qui reprend la partie locale de l'email quand
  il n'y a pas de profil artiste (corrigé depuis sur main : `User::getPublicName()`, qui
  n'affiche jamais l'email).

## Questions ouvertes (à trancher par Gaëlle)

Les questions 1, 2 et 9 demandent l'avis de Gaëlle. Pour chacune, le choix par défaut est
déjà appliqué : le lot est livré sans attendre la réponse, et une autre réponse ne change
qu'une petite partie du lot. Les questions 3 à 8 sont des choix du lead dev, signalés
**[à confirmer]** plus haut. Elles ne bloquent pas le lot non plus. La question 6 a été
tranchée par Gaëlle le 19/12/2026, sauf un écart à lui faire confirmer (textes neutres,
artistes compris).

1. **Abonnement et alerte email d'un artiste qui devient structure.** Une artiste peut
   payer un abonnement Stripe ou recevoir l'alerte email des nouvelles opportunités. Une
   fois structure, elle n'a plus le matching, et la page de réglage des alertes est
   réservée aux abonnés après l'essai gratuit.
   - Choix par défaut appliqué : aucun abonnement n'est résilié automatiquement.
     L'avertissement de conversion le dit, avec le lien de gestion de l'abonnement.
     L'alerte email est coupée à la validation, à la rétrogradation d'un admin qui finit
     sans `ROLE_ARTIST` stocké (point 6), et par la migration pour les structures
     existantes, sans rien supprimer. L'email de validation et le message affiché à
     l'admin qui rétrograde le disent. Les comptes abonnés touchés par la migration sont
     listés pour Gaëlle avant le déploiement (requête 2).
   - Reste à décider avec l'étude du prix : l'abonnement vise-t-il aussi les structures ?
     La tuile « Abonnement » de `/dashboard` leur parle en « vous », mais la page
     `/tarifs` est écrite pour les artistes.
   - Autre réponse possible : résilier l'abonnement à la validation. Cela demande un
     appel à Stripe et, peut-être, un remboursement : ticket séparé.
2. **Identité publique d'une ancienne artiste devenue structure.** Son profil artiste
   reste en base. Sa page `/profile/artist/{id}` reste ouverte à qui connaît l'adresse, et
   son nom d'artiste reste affiché sur ses messages du forum et du fil, avant le nom de la
   structure.
   - Choix par défaut appliqué : rien ne change dans ce lot. L'annuaire des artistes la
     cache.
   - Autre réponse possible : afficher le nom de la structure dans le forum et le fil, et
     renvoyer une page 404 sur l'ancienne page artiste d'un compte sans `ROLE_ARTIST`
     stocké.
3. **« Je suis finalement artiste » avant l'envoi de la demande.** Choix appliqué : le
   bouton est aussi proposé quand la demande n'est pas encore envoyée (choix « Structure »
   par erreur), en plus de la demande refusée prévue par D5.
4. **Motif dans l'email de refus.** Choix appliqué : pas de motif, car la décision admin
   n'a pas de champ « motif ». Pour toute question, la structure écrit à l'adresse de
   contact de Bazaart. Autre réponse possible : un champ « motif » dans la décision
   admin, repris dans l'email.
5. **Lignes de Mon atelier des structures dans le compteur « N artistes intéressés »**
   (ADR-0040, §4). Choix appliqué : elles comptent encore. Autre réponse possible : ne
   compter que les comptes artistes.
6. **Confirmation d'email après le choix « Structure ».** Tranchée par Gaëlle le
   19/12/2026 : « vous » pour les structures aussi dans la confirmation de l'adresse
   (page et email, sujet compris), « tu » pour les artistes. Appliqué comme décrit au
   point 11 : l'email suit le compte, la page suit l'inscription faite dans ce
   navigateur, et elle est neutre quand rien ne permet de savoir qui la lit. Reste à
   confirmer un écart voulu (anti-énumération) : ces textes neutres, comme le refus de
   connexion et le lien invalide ou expiré, valent aussi pour les artistes, tutoyés là
   avant ce lot. Autres réponses possibles : « tu » ou « vous » pour tout le monde dans
   ces textes ; un pronom choisi d'après le compte est exclu.
7. **Longueur de la description d'une structure.** Choix appliqué : 5 000 caractères au
   plus, assez pour examiner une demande. La colonne, elle, n'a pas de limite.
8. **Adresse du profil public sur le tableau de bord.** La ligne « Profil public :
   bazaart.fr/… » disparaît, car cette adresse n'existe pas. Choix appliqué : rien ne la
   remplace pour l'instant. Autre réponse possible : afficher plus tard la vraie adresse
   (`/profile/artist/{id}`) aux artistes.
9. **Tiret long dans le titre des onglets** (question ajoutée à la relecture du
   28/12/2026). Le point 11 interdit le tiret long dans les nouveaux libellés. Pourtant,
   les titres d'onglet (`<title>`) ajoutés ou réécrits par ce lot et par Mon atelier
   suivent la convention du site, « Titre — Bazaart » : 8 titres, dont « Demandes de
   compte structure — Admin Bazaart » et « Recevoir un nouveau lien — Bazaart », et 9
   assertions de test les figent. Sur main, 60 titres suivent cette convention et 20
   autres utilisent « · ».
   - Choix par défaut appliqué : la convention du site est gardée pour les titres
     d'onglet, vus comme une exception à la règle.
   - Autres réponses possibles : écrire cette exception dans les règles du dépôt ; ou
     changer le séparateur sur tout le site (par exemple « Titre · Bazaart »), dans un
     lot à part, tests compris. Changer les seuls titres de ce lot rendrait le site
     incohérent.

Questions tranchées après la relecture de la spécification : le choix d'inscription
s'appelle « Structure », et non « Organisation » (Décision, point 4, confirmé par Gaëlle
le 19/12/2026) ; la confirmation de l'adresse vouvoie les structures (question 6, décision
de Gaëlle du 19/12/2026).

## Mise en service

Une fois cette branche fusionnée, toute mise en ligne lance les deux migrations
(Version20261217205550 et Version20261218100000), quelle que soit la demande mise en ligne.
Les étapes 1 à 3 passent donc avant la prochaine mise à jour du serveur. Les deux numéros
sont plus anciens que des migrations déjà passées en production : Doctrine les exécute avec
les autres migrations en attente, dans l'ordre des numéros, sans avertissement. Elles ne
dépendent ni de Version20261221200000 ni de Version20261228120000 : elles touchent parfois
la même table (`users`), jamais les mêmes colonnes. `deploy.sh` lance aussi ces
migrations, mais sans les vérifications de l'étape 4 ni `--all-or-nothing` : pour cette
mise en ligne, n'utiliser que le bloc de mise à jour de l'étape 4.

Dans l'ordre :

1. **Avant la migration**, lancer les requêtes de contrôle ci-dessous (lecture seule, en
   production). Donner à Gaëlle la liste des structures qui perdront `ROLE_ARTIST`
   (requête 2, avec leur nombre de favoris, leur alerte et leur abonnement).
2. **Corriger à la main** les lignes de la requête 4 : elle doit renvoyer 0. Puis relancer
   les requêtes : la liste à donner à Gaëlle est celle de la requête 2 de ce second
   passage, car une correction peut en retirer une structure.
3. **Vérifier les fichiers déjà envoyés** : les logos et les avatars enregistrés doivent
   être des images (commande ci-dessous). Tout autre fichier est signalé à Gaëlle avant
   d'être retiré à la main.
4. **Mettre à jour le serveur.** Le bloc de mise à jour donné à Gaëlle vérifie d'abord que
   la requête 4 renvoie 0 et qu'une sauvegarde complète du jour existe ; sinon il s'arrête
   sans rien changer. Il lance ensuite
   `php bin/console doctrine:migrations:migrate --no-interaction --all-or-nothing` : toutes
   les migrations en attente passent dans une seule transaction, donc si l'une échoue,
   aucune n'est appliquée. Sans `--all-or-nothing`, chaque migration a sa propre
   transaction, et un échec dans Version20261218100000 laisserait Version20261217205550
   appliquée. En cas d'échec, le bloc affiche une ligne « ECHEC », et l'erreur juste
   au-dessus nomme l'étape :
   - `git pull` : rien n'a changé ;
   - construction de l'image, `up -d`, `composer install` ou migration : la base est dans
     son état d'avant (`--all-or-nothing`), mais le code du dépôt est déjà le nouveau
     (`app/` est monté dans le conteneur) et le site peut afficher des erreurs : l'erreur
     se traite tout de suite ;
   - `cache:clear` ou `fix-permissions.sh` : les migrations sont déjà appliquées. Ne pas
     les relancer : lancer les contrôles de fin, puis traiter l'erreur.
5. **Après la migration**, lancer les contrôles de fin : ils doivent tous renvoyer 0.
6. **Avant de valider une demande déjà en attente**, regarder la puce « Compte artiste »
   de la liste des demandes. Ces artistes n'ont pas vu l'avertissement de conversion :
   les contacter avant de valider.

Requêtes de contrôle, avant la migration. Les requêtes 2 à 4 lisent les rôles comme
l'étape a les remettra (colonne `r` de `ur`) : un compte dont les rôles sont un objet JSON
y figure comme les autres.

```sql
BEGIN TRANSACTION READ ONLY;

-- 1. Rôles stockés en objet JSON (pour information : l'étape a les remet en liste, et les
--    requêtes 2 à 4 les comptent déjà)
SELECT id, email, roles FROM users WHERE json_typeof(roles) = 'object';

-- 2. Structures qui perdront ROLE_ARTIST (étape d) : favoris (recopiés dans Mon atelier par
--    Version20261217205550, qu'elles ne verront plus), état du profil, alerte email (coupée
--    par l'étape c) et abonnement en cours (non résilié)
WITH ur AS (SELECT u.id, u.email, u.roles, u.anonymized_at,
       CASE json_typeof(u.roles) WHEN 'object' THEN (SELECT COALESCE(jsonb_agg(e.value), '[]'::jsonb) FROM json_each_text(u.roles) AS e)
            ELSE CAST(u.roles AS jsonb) END AS r
     FROM users u WHERE json_typeof(u.roles) IN ('array', 'object'))
SELECT ur.id, ur.email, op.name, op.is_structure_partner, op.structure_application_at,
       (SELECT COUNT(*) FROM resource_favorites f WHERE f.user_id = ur.id) AS favoris,
       (SELECT ra.notify_on_new_resource FROM resource_alerts ra WHERE ra.user_id = ur.id) AS alerte_active,
       (SELECT COUNT(*) FROM subscriptions s WHERE s.user_id = ur.id
          AND s.status IN ('active', 'trialing') AND s.current_period_end > LOCALTIMESTAMP(0)) AS abonnements_actifs
FROM ur
LEFT JOIN organization_profiles op ON op.user_id = ur.id
WHERE ur.r @> '["ROLE_STRUCTURE"]'::jsonb
  AND ur.r @> '["ROLE_ARTIST"]'::jsonb
  AND NOT (ur.r @> '["ROLE_ADMIN"]'::jsonb);

-- 3. Comptes sans étiquette qui recevront ROLE_ARTIST (étape b)
WITH ur AS (SELECT u.id, u.email, u.roles, u.anonymized_at,
       CASE json_typeof(u.roles) WHEN 'object' THEN (SELECT COALESCE(jsonb_agg(e.value), '[]'::jsonb) FROM json_each_text(u.roles) AS e)
            ELSE CAST(u.roles AS jsonb) END AS r
     FROM users u WHERE json_typeof(u.roles) IN ('array', 'object'))
SELECT ur.id, ur.email, ur.roles FROM ur
WHERE ur.anonymized_at IS NULL
  AND NOT (ur.r @> '["ROLE_ARTIST"]'::jsonb)
  AND NOT (ur.r @> '["ROLE_ADMIN"]'::jsonb)
  AND NOT (ur.r @> '["ROLE_PROJECT"]'::jsonb)
  AND NOT (ur.r @> '["ROLE_STRUCTURE"]'::jsonb)
  AND NOT EXISTS (SELECT 1 FROM organization_profiles op WHERE op.user_id = ur.id
                  AND (op.is_structure_partner = true OR op.structure_application_at IS NOT NULL));

-- 4. ROLE_STRUCTURE stocké sans profil partenaire (doit renvoyer 0 avant de migrer)
WITH ur AS (SELECT u.id, u.email, u.roles, u.anonymized_at,
       CASE json_typeof(u.roles) WHEN 'object' THEN (SELECT COALESCE(jsonb_agg(e.value), '[]'::jsonb) FROM json_each_text(u.roles) AS e)
            ELSE CAST(u.roles AS jsonb) END AS r
     FROM users u WHERE json_typeof(u.roles) IN ('array', 'object'))
SELECT ur.id, ur.email, ur.roles, op.id AS profil_id, op.name,
       op.is_structure_partner, op.structure_application_at
FROM ur
LEFT JOIN organization_profiles op ON op.user_id = ur.id
WHERE ur.r @> '["ROLE_STRUCTURE"]'::jsonb
  AND NOT (ur.r @> '["ROLE_ADMIN"]'::jsonb)
  AND (op.id IS NULL OR op.is_structure_partner = false);

ROLLBACK;
```

- La colonne `users.roles` est de type `json`, pas `jsonb` : chaque test passe par
  `CAST(roles AS jsonb)`. `ur` ne garde que les rôles en liste ou en objet, les seuls que
  la migration traite. L'application n'écrit jamais d'autre forme (`User::$roles` est un
  tableau PHP) ; une autre valeur, écrite à la main, ne serait touchée par aucune étape.
- psql est lancé avec `-v ON_ERROR_STOP=1`. Sans cette option, une requête en échec annule
  la transaction, les suivantes sont refusées une à une, et la fin du bloc s'affiche quand
  même.
- Requête 2 : avant la mise à jour, la table `opportunity_applications` n'existe pas
  encore. La requête compte donc les favoris (`resource_favorites`), que la migration de
  Mon atelier recopie un par un en candidatures « À étudier ».
- Requête 3 : avant la migration, `users.structure_requested_at` et
  `organization_profiles.structure_rejected_at` n'existent pas encore. La migration les
  ajoute vides : l'étape b voit donc les mêmes comptes que la requête 3, et l'aperçu est
  exact.
- Requête 4 : l'ancien code produisait ce cas (un refus après une validation remettait
  `is_structure_partner` à faux sans retirer `ROLE_STRUCTURE`). Pour chaque ligne, Gaëlle
  choisit :
  - la structure est légitime : la revalider
    (`UPDATE organization_profiles SET is_structure_partner = true WHERE id = <profil_id> AND user_id = <id> AND is_structure_partner = false`).
    Attendu : `UPDATE 1`. `UPDATE 0` veut dire que les deux numéros ne vont pas ensemble
    (par exemple `id` et `profil_id` inversés) : rien n'a changé, reprendre la ligne. Sans
    profil (`profil_id` vide), seul le retrait est possible ;
  - sinon : retirer `ROLE_STRUCTURE`
    (`UPDATE users SET roles = CAST(CAST(roles AS jsonb) - 'ROLE_STRUCTURE' AS json) WHERE id = <id> AND json_typeof(roles) = 'array' AND CAST(roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb`).
    Attendu : `UPDATE 1`. Le compte garde ses autres rôles, et l'étape d ne le touche plus.
    `UPDATE 0` : mauvais numéro, ou rôles en objet (la colonne `roles` de la ligne commence
    par `{`). Sur un objet, l'opérateur `-` retire une clé et non une valeur : d'où la
    garde `json_typeof(roles) = 'array'`. Remettre alors le compte en liste avec la
    requête de l'étape a, limitée à lui (attendu : `UPDATE 1`), puis relancer le retrait :
    `UPDATE users SET roles = COALESCE((SELECT json_agg(r.role_value ORDER BY r.ord) FROM json_each_text(users.roles) WITH ORDINALITY AS r(role_key, role_value, ord)), '[]'::json) WHERE id = <id> AND json_typeof(roles) = 'object'`.

Fichiers déjà envoyés (lecture seule, sur le serveur). Les envois sont dans le volume
Docker `uploads_data`, monté sur `public/uploads` dans le conteneur : le dossier
`app/public/uploads` de l'hôte ne les voit pas, et l'image `php:8.3-fpm-alpine` n'a pas la
commande `file`. La vérification passe donc par PHP, dans le conteneur. Seuls les fichiers
nommés par l'application (`logo_…`, `avatar_…`) sont lus :

```bash
docker exec bazaart_platform_app php -r '$n = 0; $k = 0; foreach (array_merge(glob("public/uploads/logos/logo_*") ?: [], glob("public/uploads/avatars/avatar_*") ?: []) as $f) { $n++; $m = mime_content_type($f); if (!in_array($m, ["image/jpeg", "image/png", "image/webp", "image/gif"], true)) { $k++; echo "A REGARDER : ", $m, "  ", $f, PHP_EOL; } } echo "FICHIERS VERIFIES : ", $n, ", A REGARDER : ", $k, PHP_EOL;'
```

La commande finit par « FICHIERS VERIFIES : <nombre>, A REGARDER : <nombre> ». Si cette
ligne manque, la vérification n'a pas tourné : ne pas continuer. `mime_content_type` vient
de l'extension fileinfo, que l'application utilise déjà pour vérifier les images du forum
et les pièces d'identité (`getMimeType()`). Chaque ligne « A REGARDER » est un fichier qui
n'est pas une image JPEG, PNG, WebP ou GIF : elle est transmise à Gaëlle. Le fichier est
ensuite retiré dans le conteneur
(`docker exec bazaart_platform_app rm public/uploads/logos/<fichier>`, ou `avatars/`), et
son chemin mis à `NULL` en base. La base garde le chemin sans le préfixe `public/` :
`UPDATE organization_profiles SET logo_path = NULL WHERE logo_path = 'uploads/logos/<fichier>'`
ou `UPDATE artist_profiles SET avatar_path = NULL WHERE avatar_path = 'uploads/avatars/<fichier>'`
(attendu : `UPDATE 1`).

Contrôles après la migration. Chaque requête doit renvoyer 0 ; le bloc donné à Gaëlle les
affiche sous la forme « controle 1 : 0 » à « controle 3 : 0 ». Le contrôle 1 compte les
rôles restés en objet (étape a), le 2 les structures qui gardent `ROLE_ARTIST` (étape d),
le 3 les `ROLE_STRUCTURE` sans profil partenaire (requête 4).

```sql
SELECT COUNT(*) FROM users WHERE json_typeof(roles) = 'object';
SELECT COUNT(*) FROM users
WHERE CAST(roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb
  AND CAST(roles AS jsonb) @> '["ROLE_ARTIST"]'::jsonb
  AND NOT (CAST(roles AS jsonb) @> '["ROLE_ADMIN"]'::jsonb);
SELECT COUNT(*) FROM users u
LEFT JOIN organization_profiles op ON op.user_id = u.id
WHERE json_typeof(u.roles) = 'array'
  AND CAST(u.roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb
  AND NOT (CAST(u.roles AS jsonb) @> '["ROLE_ADMIN"]'::jsonb)
  AND (op.id IS NULL OR op.is_structure_partner = false);
```
