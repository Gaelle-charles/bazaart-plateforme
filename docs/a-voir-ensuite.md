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
de page, la tuile du forum et les lives dans l'agenda.

## Étapes suivantes annoncées par Gaëlle

- Architecture : réfléchir ensemble aux nouvelles fonctionnalités.
- Fonctionnalité « organisation » / gestion de projet autour des opportunités
  sélectionnées par l'artiste. → Arbitré : ADR-0040, outil d'organisation des
  artistes (projets et candidatures, du catalogue ou extérieurs), avec trois offres
  Gratuit / Membre / Pro et une IA par niveaux, 17/12/2026. Prix du Pro et questions
  ouvertes à trancher avant les lots concernés.
- Meilleur sourcing des opportunités par l'IA (davantage de sources).

## Comptes structures (ADR-0044, 18/12/2026)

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
- **Profils artistes des comptes supprimés** : ils restent en base ; l'annuaire les cache
  déjà, une purge reste à prévoir.
- **Fichiers envoyés** : durcir la façon dont le serveur sert le dossier `uploads`
  (ticket séparé, à traiter en priorité). Le contrôle du logo est fait dans ce lot. Le
  dossier contient aussi des fichiers suivis par git (logos Bazaart, favicon et logos
  partenaires dans `uploads/logos`, images d'articles, une page HTML) : les ranger
  ailleurs. Remplacer ou anonymiser un logo efface le fichier enregistré sans autre
  contrôle : un profil qui pointerait vers l'un d'eux le ferait disparaître.
- **Soumission d'opportunités par les artistes** : le cahier des charges la prévoit (avec
  validation par l'équipe), mais `/resources/submit` est réservé à `ROLE_STRUCTURE`
  (règle antérieure à ADR-0044). `ResourceSubmissionTest` attend encore des soumissions
  d'artistes (3 échecs connus), et l'introduction de la page, en « tu », annonce un
  examen par l'équipe alors qu'une structure validée publie directement. À trancher.
- **Lien de désinscription des alertes** : il mène à une page payante pour un compte
  gratuit (`app/templates/emails/resource_alert.html.twig`).
- **Nom d'auteur** : sans profil artiste, la partie locale de l'email sert de nom dans le
  forum et le fil (`app/templates/forum/thread.html.twig`,
  `app/templates/post/feed.html.twig`).
- **Formulaire admin « Créer un utilisateur »** (`/admin/users`) : il n'envoie ni
  prénom, ni nom, ni confirmation du mot de passe, que l'inscription exige. Aucune
  création n'aboutit.
- Questions ouvertes d'ADR-0044 : abonnement et alerte d'un artiste qui devient
  structure, profil public d'une ancienne artiste devenue structure, « Je suis finalement
  artiste » avant l'envoi de la demande, motif de refus, compteur « N artistes
  intéressés », emails de confirmation en « vous », longueur de la description, adresse
  du profil public sur le tableau de bord.

## Dette technique repérée

- **PHPStan et tests**, lancés sur tout le code pendant le lot ADR-0044 (décembre 2026).
  Restent, antérieurs à ce lot :
  - 3 erreurs PHPStan. `NotificationService::markAllAsRead()` et
    `markReadForRelatedEntity()` appellent `$em->clear(Notification::class)` : avec
    Doctrine ORM 3, l'argument est ignoré et tout l'EntityManager est vidé, contrairement
    au commentaire. Choisir un rafraîchissement ciblé ou assumer le `clear()` complet,
    puis retirer l'entrée de la baseline. L'entrée de baseline de `DiscoverSourcesCommand`
    ne correspond plus à rien : la retirer.
  - 18 échecs E2E connus : `PaywallLotDTest` (9), `SwipeLotCTest` (4,
    `testAlertEndpoint_*`), `ResourceSubmissionTest` (3, voir « Soumission
    d'opportunités par les artistes »), `CourseEnrollmentTest` (1),
    `ProjectImportAndProfileTest` (1).
  - 35 notices PHPUnit dans les tests unitaires (`SubscriptionCheckerTest`,
    `CreatorPayoutServiceValidationTest`, `RgpdServiceTest`).
- **Page de connexion sans messages** : `auth/login.html.twig` n'affiche aucun message
  flash. Un message posé avant une redirection vers `/login` (« Ton compte est déjà
  confirmé… », « Votre mot de passe a bien été réinitialisé… ») ne s'affiche que plus
  tard, sur une autre page.
- **`app:promote-admin`** (`PromoteAdminCommand`) part encore de `getRoles()` et
  enregistre `ROLE_USER` en base. Sans effet sur les droits, mais contraire à la règle
  d'ADR-0044 : modifier les rôles à partir de `getStoredRoles()`.
- **Page admin Utilisateurs** : les profils artiste et organisation sont chargés compte
  par compte (requêtes N+1), déjà avant ADR-0044.
- Références de la page Accompagnement et sujets du formulaire de contact
  écrits en dur (gabarit et enum) : à rendre modifiables dans l'admin si besoin.
