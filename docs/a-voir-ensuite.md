# À voir ensuite — notes prises pendant la refonte design (décembre 2026)

Liste des sujets que Gaëlle a demandé de noter pour plus tard. Rien ici n'est
commencé : ce sont des points à discuter pendant l'étape « architecture ».

## En attente d'une information de Gaëlle

- **Newsletter** : l'entrée « Newsletter » existe dans le pied de page
  (`app/templates/_footer.html.twig`) mais sans lien. Gaëlle fournira l'URL.
- **Tarifs des formations** : chaque formation aura son prix, et les adhérents
  de l'association auront un tarif préférentiel. Aucune mention de tarif
  adhérent n'est affichée tant que les prix ne sont pas fixés. Le modèle
  `Course` n'a aujourd'hui qu'un seul prix (`priceInCents`).
- **Accompagnement** : le texte de présentation est un premier jet, à relire.

## Événements : deux sujets distincts

1. **Inscription à un événement.** Elle fonctionne, mais passe en coulisses
   par les adresses des formations (`/formations/{slug}/enroll`), parce qu'un
   événement est stocké comme un `Course` de type `EVENEMENT`. La fiche, elle,
   est déjà sous `/evenements/{slug}`.
2. **Création d'un événement par un artiste ou une structure.** Aujourd'hui la
   tuile « Proposer un événement » mène au formulaire de contact, puis l'équipe
   saisit l'événement dans l'admin. À concevoir : un vrai parcours de
   proposition (fiche remplie par l'artiste, validation par un admin).

Question d'architecture sous-jacente : garder l'événement comme un type de
formation, ou lui donner sa propre entité.

## Lives

En pause. Tout est masqué côté public par le paramètre `app.lives_enabled`
(`app/config/services.yaml`). Le repasser à `true` réaffiche le menu, le pied
de page, la tuile du forum, les lives dans l'agenda, ceux de la page Tarifs
(les deux cartes, le tableau et sa note, depuis le 29/12/2026) et la ligne
« Lives » des CGU (article 1, liste des services, depuis le 01/01/2027).

## Page Confidentialité et cookies (29/12/2026)

La page décrit ce que le site fait vraiment. À garder vrai, et à voir avec l'avocat
qui relira ces textes en 2027 :

- **Vidéos de formation** : quand une vraie formation avec vidéo sera publiée, ajouter
  l'hébergeur (YouTube, Vimeo ou Bunny.net) aux prestataires de la section 5.
- **Durée de conservation chez Google Analytics** : c'est un réglage du compte Google,
  invisible dans le code. La page ne donne que la durée des cookies.
- **Durée du choix** : `cookie_consent` garde la réponse 1 an. La CNIL cite 6 mois comme
  bonne pratique, pas comme une obligation.
- **Pages mesurées** : pour qui a accepté, Google Analytics reçoit l'adresse et le titre
  des pages, espace membre et admin compris (`base.html.twig` est commun). Un titre
  contient le nom d'un membre : « Démarrer une conversation avec … ».
- **Pages jamais mesurées** (30/12/2026) : « Nouveau mot de passe » et la confirmation de
  l'adresse, car leur adresse contient le code secret d'un lien reçu par email. Toute
  nouvelle page de ce genre doit écrire `{% set secret_in_url = true %}` (expliqué en haut
  de `base.html.twig`). Le `session_id` des pages de retour de Stripe n'est pas un secret :
  il ne sert à rien sans la clé secrète de Stripe.
- **Section 8** : elle promet un email aux membres en cas de modification significative.

## Conditions générales d'utilisation (01/01/2027)

À trancher par Gaëlle, et à voir avec l'avocat qui relira ces textes en 2027 :

- **Email aux membres** : l'article 10 promet de prévenir par email, au moins 15 jours
  avant, de toute modification significative. Aucun email de ce genre n'existe dans le
  code : il serait à envoyer à la main.
- **Date de la page** : elle affiche « Version en vigueur depuis : juin 2026 », alors que
  deux passages ont changé depuis : l'article 8 (supprimer son compte arrête
  l'abonnement, sans rembourser la période en cours, 21/12/2026) et l'article 1 (lives
  retirés de la liste des services tant qu'ils sont en pause, 01/01/2027).

## Étapes suivantes annoncées par Gaëlle

- Architecture : réfléchir ensemble aux nouvelles fonctionnalités.
- Fonctionnalité « organisation » / gestion de projet autour des opportunités
  sélectionnées par l'artiste. → Arbitré : ADR-0040, outil d'organisation des
  artistes (projets et candidatures, du catalogue ou extérieurs), avec trois offres
  Gratuit / Membre / Pro et une IA par niveaux, 17/12/2026. Prix du Pro et questions
  ouvertes à trancher avant les lots concernés.
- Meilleur sourcing des opportunités par l'IA (davantage de sources).

## Comptes structures (ADR-0046, 18/12/2026)

Hors périmètre de la règle « Structure seulement », à discuter plus tard :

- **Email à l'équipe** à chaque nouvelle demande de compte structure (aujourd'hui, seul
  le badge du menu admin signale une demande ; la promesse de réponse sous 48 h en
  dépend).
- **Annuaire ou page publique des structures** : rien n'est promis dans les textes.
- **Plusieurs connexions pour une même structure** (plusieurs personnes d'une
  association).
- **Collectifs** rattachés à un artiste, et **artistes rattachés à une structure**
  (association, coopérative) : à définir à partir d'un usage concret. Ce sont les deux
  questions posées par Gaëlle le 18/12/2026.
- **Fichiers envoyés** : durcir la façon dont le serveur sert le dossier `uploads`
  (ticket séparé, à traiter en priorité). Le contrôle du logo est fait dans ce lot. Le
  dossier contient aussi des fichiers suivis par git (logos Bazaart, favicon et logos
  partenaires dans `uploads/logos`, images d'articles, une page HTML) : les ranger
  ailleurs. Remplacer ou anonymiser un logo efface le fichier enregistré sans autre
  contrôle : un profil qui pointerait vers l'un d'eux le ferait disparaître.
- **Soumission d'opportunités par les artistes** : le cahier des charges la prévoit (avec
  validation par l'équipe), mais `/resources/submit` est réservé à `ROLE_STRUCTURE`
  (règle antérieure à ADR-0046). `ResourceSubmissionTest` attend encore des soumissions
  d'artistes (3 échecs connus). La page est maintenant écrite en « vous », et son
  introduction dit qu'une structure validée publie directement. À trancher.
- **Lien de désinscription des alertes** : il mène à une page payante pour un compte
  gratuit (`app/templates/emails/resource_alert.html.twig`).
- Réglés sur main, intégrée dans cette branche le 28/12/2026 : le nom d'auteur du
  forum et du fil (`User::getPublicName()`, jamais l'email), le formulaire admin
  « Créer un utilisateur » (`AuthService::createByAdmin()`, qui crée toujours un compte
  artiste, même si la requête porte un choix « Structure ») et les profils artistes des
  comptes supprimés (ADR-0041 : effacés en place par `AccountErasureService`, plus de
  purge à prévoir).
- Réglé dans cette branche le 28/12/2026 : le **lien de confirmation modifié à la main**,
  noté jusque-là dans la dette technique (défaut antérieur à ADR-0046, présent sur main).
  `/verifier-email` avec l'identifiant d'un compte pas encore confirmé et une signature
  fausse mettait l'adresse de ce compte en session, et la page de confirmation
  l'affichait : en changeant l'identifiant, on lisait l'adresse des comptes pas encore
  confirmés. Seul un vrai lien expiré (signé par la plateforme, pour l'adresse actuelle
  du compte) garde maintenant l'adresse, pour le bouton « Renvoyer »
  (`EmailVerificationService::isGenuineExpiredLink()`). Tout autre lien refusé ne met
  rien du compte en session : la page montre le champ vide, en formulation neutre
  (ADR-0043, complément du 28/12/2026).
- **Abonnement des structures** : la tuile « Abonnement » de `/dashboard` parle aux
  structures en « vous », mais la page `/tarifs` est écrite pour les artistes. Savoir si
  l'abonnement vise aussi les structures est à décider avec l'étude du prix (question 1
  d'ADR-0046).
- **« Bonjour » de l'email de confirmation de l'adresse** : pour un artiste comme pour
  une structure, il est suivi de la partie de l'adresse avant le « @ »
  (`emails/verify_email.html.twig` et `verify_email.txt.twig` : comportement d'origine
  du gabarit, qu'ADR-0041 garde volontairement). Pourtant `/register` demande le prénom
  et le nom pour les deux choix (`RegisterDTO::fromArray()` refuse un champ vide,
  `AuthService` les enregistre), et les comptes créés avec Google ou par l'équipe sont
  confirmés d'office, sans cet email : après une inscription, le prénom est donc connu
  quand l'email part. Pour une adresse comme `contact@…`, cela donne « Bonjour
  contact, ». À proposer à Gaëlle : « Bonjour » suivi du prénom (« Bonjour Awa, »), et
  « Bonjour, » seul pour un compte sans prénom (comptes créés avant que le prénom soit
  demandé), sur le modèle des emails d'un compte inactif et des coordonnées de
  versement effacées, venus de main (`User::getGreetingName()` : prénom, sinon nom
  d'affichage ou de structure, jamais l'adresse). Autre choix possible : « Bonjour, »
  pour tout le monde.
- **Versements d'un compte structure** (vu en intégrant main le 28/12/2026, ADR-0044) :
  le parcours des versements ne dépend d'aucun rôle (tout compte connecté), donc la
  règle « Structure seulement » n'y change rien. Une structure garde son dossier, la
  tâche de nuit l'efface 6 mois après le dernier versement comme pour un artiste, et
  l'export « Mes données » et la suppression du compte le traitent de la même façon.
  Mais tout le parcours tutoie, structures comprises : page « Mes coordonnées de
  versement », messages du formulaire, emails de dossier validé, de dossier à corriger
  et, depuis main, de coordonnées effacées (`payout_details_erased`). À décider avec
  Gaëlle : les structures sont-elles payées par ce parcours (un atelier animé par une
  association, par exemple) ? Si oui, vouvoyer tout le parcours pour elles, avec le
  pronom choisi d'après le compte comme pour la confirmation de l'adresse
  (`User::isAddressedAsStructure()`).
- **Pages « Mot de passe oublié » et « Nouveau mot de passe »** (venues de main, vu le
  28/12/2026) : elles tutoient (« Saisis ton adresse e-mail », « Choisis un mot de
  passe sécurisé pour ton compte »). Ce sont des pages publiques : la règle demande un
  texte neutre. Depuis le 28/12/2026, une structure
  inscrite par le formulaire, jamais confirmée, qui essaie Google y est envoyée (avec
  un message neutre, ADR-0043) ; l'email de réinitialisation, lui, vouvoie. À reprendre
  dans un lot à part, avec les tests qui lisent ces textes.
- Questions ouvertes d'ADR-0046 : abonnement et alerte d'un artiste qui devient
  structure (avec la coupure de l'alerte à la rétrogradation d'un admin, à confirmer),
  profil public d'une ancienne artiste devenue structure, « Je suis finalement artiste »
  avant l'envoi de la demande, motif de refus, compteur « N artistes intéressés »,
  longueur de la description, adresse du profil public sur le tableau de bord, tiret
  long dans le titre des onglets (question 9, ajoutée le 28/12/2026). La
  question des emails de confirmation en « vous » est tranchée (Gaëlle, 19/12/2026 :
  « vous » pour les structures, appliqué). Reste à lui faire confirmer un écart voulu :
  les textes neutres de la confirmation de l'adresse (page sans souvenir de
  l'inscription, refus de connexion, lien invalide ou expiré, renvoi pour une autre
  adresse) valent aussi pour les artistes, tutoyés là avant ce lot (ADR-0043,
  complément du 28/12/2026).

## Dette technique repérée

- **PHPStan et tests**, lancés sur tout le code pendant le lot ADR-0046 (décembre 2026).
  Restent, antérieurs à ce lot :
  - PHPStan : plus d'erreur depuis l'intégration de main (28/12/2026), qui a corrigé
    `NotificationService` et retiré l'entrée de baseline de `DiscoverSourcesCommand`.
  - 17 échecs E2E connus : `PaywallLotDTest` (9), `SwipeLotCTest` (4,
    `testAlertEndpoint_*`), `ResourceSubmissionTest` (3, voir « Soumission
    d'opportunités par les artistes »), `ProjectImportAndProfileTest` (1). Un 18e entre
    0 h et 4 h UTC : `ProjectSpaceTest::testOverviewStaysLightWithManyTasks`, dont la
    tâche « d'hier » est encore « d'aujourd'hui » en Guadeloupe (vu le 29/12/2026).
  - 40 notices PHPUnit dans les tests unitaires (`SubscriptionCheckerTest` 19,
    `CreatorPayoutServiceValidationTest` 11, `RgpdServiceTest` 10, dont les tests venus
    de main) : doubles sans attente, sans `#[AllowMockObjectsWithoutExpectations]`.
- La page de connexion affiche ses messages flash depuis l'intégration de main
  (`auth/_flash_messages.html.twig`).
- **`app:promote-admin`** (`PromoteAdminCommand`) part encore de `getRoles()` et
  enregistre `ROLE_USER` en base. Sans effet sur les droits, mais contraire à la règle
  d'ADR-0046 : modifier les rôles à partir de `getStoredRoles()`.
- **Compte créé avec l'adresse d'une autre personne** : réglé le 29/12/2026 (décision
  de Gaëlle, ADR-0043, complément du 29/12/2026). N'importe qui pouvait s'inscrire avec
  l'adresse d'une autre personne et un mot de passe de son choix ; si la vraie
  propriétaire ouvrait ensuite le lien de confirmation, elle était connectée dans un
  compte qui gardait le mot de passe du créateur. Le lien ne connecte maintenant
  directement que le navigateur qui a fait l'inscription
  (`PendingVerificationSessionService::isSignupBrowserFor()`). Ailleurs, une page
  neutre demande le mot de passe choisi à l'inscription : le bon confirme l'adresse et
  connecte ; sinon rien ne change, et « Mot de passe oublié » remplace le mot de passe
  et confirme l'adresse. Le lien d'un compte déjà confirmé ne connecte plus personne.
  Une nouvelle inscription ne remplace toujours pas le mot de passe d'un compte non
  confirmé. Tests : `SignupWithSomeoneElsesAddressTest`.
- **`/verifier-email?id=N` avec une fausse signature** (défaut antérieur, vu à la
  relecture du 28/12/2026) : depuis la correction de la fuite d'adresses, la page ne
  montre plus rien du compte, mais la réponse change encore selon le compte. Identifiant
  inconnu : retour à l'inscription (« Ce compte n'existe plus »). Compte confirmé : page
  de connexion (« Ce compte est déjà confirmé »). Compte pas encore confirmé (ou
  anonymisé) : page de confirmation. En parcourant les numéros, on apprend combien de
  comptes existent et lesquels ne sont pas confirmés, sans adresse ni type. Impact très
  faible : par adresse, la plateforme donne déjà ces signaux (« Cet email est déjà
  utilisé. » à l'inscription, refus « pas encore confirmée » avant le contrôle du mot de
  passe). Pour fermer ce canal : la même réponse neutre que pour un compte non confirmé
  dans les deux premiers cas, sauf si la signature du lien est valable
  (`UriSigner::checkRequest()`) ; adapter `EmailVerificationLinkTest` (tests 5 et 6) et
  `AuthFlashMessagesTest::testLoginPageShowsInfoFlash` (lui donner un vrai lien expiré,
  `expiredVerifyUrl()`).
- **Tirets longs venus de main** : titres d'onglet (« Titre — Bazaart », question 9
  d'ADR-0046) et sujets de quatre emails (`LiveService`, `ForumService`,
  `CourseProposalService`, `EventRegistrationService`). Les pieds de page et les
  en-têtes des emails de main sont passés le 28/12/2026 à « Bazaart, Pôle Lab : … » et
  « BAZAART : … », comme ceux des emails de ce lot.
- **Page admin Utilisateurs** : les profils artiste et organisation sont chargés compte
  par compte (requêtes N+1), déjà avant ADR-0046.
- **Saisies mal encodées** : `StructureApplicationData` refuse l'UTF-8 invalide et
  l'octet nul (ADR-0046, §9). Le même défaut existe probablement dans `RegisterDTO`
  (main) et dans d'autres formulaires : une telle saisie y donnerait une erreur 500 à
  l'enregistrement.
- Références de la page Accompagnement et sujets du formulaire de contact
  écrits en dur (gabarit et enum) : à rendre modifiables dans l'admin si besoin.
