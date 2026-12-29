# ADR-0043 — Renvoi du lien de confirmation d'inscription, lien valable 24 heures

- **Date** : 2026-12-21
- **Statut** : accepté
- **Décidé par** : Gaëlle

## Contexte

Une personne qui s'inscrit reçoit un lien de confirmation, valable 1 heure jusqu'ici.
Une fois ce lien expiré, elle pouvait se retrouver bloquée :

1. À la connexion, `UserChecker` refusait l'accès : « Ton adresse email n'est pas
   encore confirmée […] va sur /verifier-email/confirmation pour en recevoir un nouveau. »
2. Sans l'adresse en session (autre appareil, session expirée), cette page
   redirigeait vers `/register`…
3. … où l'adresse était « déjà utilisée ». La page de connexion n'avait pas de
   formulaire de renvoi.

Elle ne pouvait plus confirmer son compte sans l'aide de l'équipe. Seule issue : recliquer
sur le lien expiré de l'email d'origine, qui menait à la page de renvoi, à condition
d'avoir encore cet email.

En regardant le renvoi, deux défauts voisins sont apparus : sa réponse n'était pas
neutre (« adresse inconnue » et « compte déjà confirmé » partaient vers `/login` avec un
autre message, ce qui laissait deviner quels comptes existent), et les pages `/login` et
`/register` n'affichaient pas une partie des messages flash.

## Options envisagées

1. **Champ email sur `/verifier-email/confirmation` quand la session est vide** — la page
   indiquée par le message de refus marche enfin, mais il faut recopier l'adresse de la page.
2. **Bouton de renvoi sous le refus de connexion** — un clic, sans rien retaper, mais la
   page de confirmation reste une impasse pour qui y arrive sans session.
3. **Allonger la durée du lien** — moins de liens expirés, sans régler le blocage : un lien
   finit toujours par expirer, ou par se perdre dans les spams.

## Décision

Les options 1 et 2 ensemble, plus l'option 3 avec une durée de 24 heures.

- `/verifier-email/confirmation` affiche un champ email quand la session ne contient pas
  d'adresse.
- La page de connexion propose « Recevoir un nouveau lien de confirmation » sous le refus
  d'un compte non confirmé (exception dédiée `EmailNotVerifiedException`), avec l'adresse
  saisie.
- Le renvoi répond exactement pareil pour toutes les adresses (même message, même page,
  même session) ; `EmailVerificationService::resendIfPending()` n'indique pas au
  contrôleur si un email est parti.
- Le lien de confirmation est valable 24 heures (`lifetime: 86400`).
- `/login` et `/register` affichent tous les messages flash (partial
  `auth/_flash_messages.html.twig`).

## Conséquences

- **Sécurité** : jusqu'au 29/12/2026, le lien de confirmation connectait aussi la
  personne qui l'ouvrait (`AuthController::verifyEmail()`) : il restait une clé du compte
  pendant 24 heures pour qui avait accès à la boîte mail, même après la confirmation.
  Depuis, il ne connecte directement que le navigateur qui a fait l'inscription, et
  ailleurs il demande le mot de passe choisi à l'inscription (complément du 29/12/2026,
  plus bas). Le lien de réinitialisation du mot de passe reste à 1 heure.
- **Limite connue** : le contrôle « adresse non confirmée » a lieu avant la vérification
  du mot de passe (`checkPreAuth`). Le refus, et donc le bouton, s'affichent aussi avec un
  mauvais mot de passe. Le bouton ne donne pas plus de pouvoir que le formulaire public
  (3 renvois / 10 min / adresse).
- **À garder synchronisé** : `lifetime` dans `config/packages/symfonycasts_verify_email.yaml`
  et la durée affichée, `EmailVerificationService::LINK_VALIDITY_LABEL`.
- **Complément du 28/12/2026 (décision de Gaëlle du 19/12/2026, ADR-0046, question 6)** :
  la confirmation de l'adresse vouvoie les structures. L'email, sujet compris, suit le
  compte : « vous » pour une structure, « tu » pour un artiste. La page de confirmation
  suit l'inscription faite dans ce navigateur (`PendingVerificationSessionService`) :
  « vous » après le choix « Structure », « tu » après le choix « Artiste ». Pour
  l'adresse de cette inscription, la réponse au renvoi prend le même pronom que la page
  (« Pensez à regarder dans vos spams. » après une inscription « Structure »).
- **Textes qui passent au neutre** (ni « tu » ni « vous »), pour tout le monde : le
  refus de connexion d'un compte non confirmé (`UserChecker`), les messages d'un lien
  qui ne confirme rien (lien invalide ou expiré, adresse déjà confirmée, compte qui
  n'existe plus), les réponses au renvoi pour une adresse mal formée ou pour une autre
  adresse que celle de l'inscription faite dans ce navigateur (à la casse près :
  « Alice@… » et « alice@… » sont la même adresse, ADR-0045), et la page de
  confirmation quand le navigateur ne garde aucun souvenir de l'inscription (autre
  appareil, session expirée, adresse saisie à la main, lien expiré ouvert ailleurs).
  Avant ce complément, tous ces textes tutoyaient tout le monde (« Ton adresse email
  n'est pas encore confirmée », « Connecte-toi pour continuer », « Pense à regarder dans
  tes spams », « Vérifie ta boîte mail »). Raison : rien ne prouve qui lit ces textes,
  et choisir le pronom d'après le compte de l'adresse saisie révélerait qu'elle
  appartient à une structure. La réponse au renvoi ne dépend donc toujours pas du
  compte de l'adresse saisie, comme le veut la décision.
- **Écart à faire confirmer par Gaëlle** : dans ces textes, les artistes perdent eux
  aussi le « tu », alors que sa décision dit « les artistes restent tutoyés ». L'écart
  est voulu (anti-énumération) : un « tu » réservé aux comptes artistes trahirait le
  type du compte aussi sûrement qu'un « vous » réservé aux structures. Autres réponses
  possibles, sans pronom choisi d'après le compte : « tu » pour tout le monde dans ces
  textes (les structures y seraient tutoyées), ou « vous » pour tout le monde (les
  artistes y seraient vouvoyés).
- **28/12/2026, lien trafiqué** : un lien refusé ne garde l'adresse du compte en session
  (pour la page de confirmation et son bouton « Renvoyer ») que s'il est un vrai lien
  expiré, signé par la plateforme pour l'adresse actuelle du compte
  (`EmailVerificationService::isGenuineExpiredLink()`, qui refait le contrôle du jeton
  de l'adresse, que le bundle fait après celui de la date). Avant, tout lien refusé
  l'y mettait : `/verifier-email?id=<numéro>` avec une fausse signature montrait
  l'adresse de chaque compte pas encore confirmé. Lien trafiqué ou adresse changée
  depuis l'envoi : rien du compte en session, champ vide et message neutre ; un
  navigateur qui s'est inscrit garde son adresse et son pronom. Identifiant inconnu et
  compte déjà confirmé : inchangés. Tests : `EmailVerificationLinkTest`,
  `EmailVerificationServiceTest`.
- **28/12/2026, connexion Google d'un compte pas encore confirmé** (défaut venu de main,
  vu à la relecture de l'intégration) : un compte inscrit par le formulaire et jamais
  confirmé, que Google retrouve ensuite (même adresse, à la casse près depuis
  ADR-0045), reste refusé par `UserChecker`. La page disait seulement « La connexion via
  Google a échoué. Veuillez réessayer. » : réessayer échouait à chaque fois, sans bouton
  de renvoi. `GoogleAuthenticator::onAuthenticationFailure()` envoie maintenant ce refus
  vers « Mot de passe oublié », avec une explication neutre et rien du compte en
  session. Le lien de réinitialisation remplace le mot de passe et confirme l'adresse
  (`PasswordResetService::resetPassword()`, sauf compte anonymisé), puisqu'il prouve
  l'accès à la boîte : le compte s'ouvre ensuite, avec Google aussi. Le compte n'est
  pas confirmé sur la foi de Google : il garderait le mot de passe choisi à sa création,
  peut-être par quelqu'un d'autre que la propriétaire de l'adresse. Le même risque
  existe par le bouton « Recevoir un nouveau lien » et par le formulaire de renvoi, qui
  confirment le compte sans toucher au mot de passe : à trancher avec Gaëlle
  (`docs/a-voir-ensuite.md`, dette technique). Tranché le 29/12/2026 : voir le
  complément de cette date, plus bas. Les autres échecs Google gardent un
  message général, devenu neutre (« Merci de réessayer »). Tests :
  `GoogleUnconfirmedAccountTest`, `GoogleAuthenticatorSignupTest`,
  `PasswordResetServiceTest`.
- **Complément du 29/12/2026, compte créé avec l'adresse d'une autre personne**
  (décision de Gaëlle du 29/12/2026 ; défaut venu de main, vu à la relecture du
  28/12/2026). N'importe qui pouvait s'inscrire avec l'adresse d'une autre personne et
  un mot de passe de son choix. Si la vraie propriétaire de l'adresse ouvrait ensuite le
  lien de confirmation (celui de l'inscription, ou un nouveau lien demandé par le bouton
  ou le formulaire de renvoi), elle était connectée, mais le compte gardait le mot de
  passe du créateur : il pouvait s'y connecter à son tour et voir ce qu'elle y mettait
  (messages, candidatures, notes de Mon atelier, coordonnées de versement). Le lien
  prouve l'accès à la boîte mail, pas le choix du mot de passe. Depuis :
  - **Dans le navigateur qui a fait l'inscription** : le lien confirme l'adresse et
    connecte directement, comme avant. Ce navigateur est reconnu par une marque en
    session, posée à l'inscription (`PendingVerificationSessionService::rememberSignup()`,
    relue par `isSignupBrowserFor()`), donc seulement tant que sa session dure. Un vrai
    lien expiré ne pose jamais cette marque.
  - **Ailleurs** (autre navigateur, autre appareil, session expirée) : une page neutre
    demande le mot de passe choisi à l'inscription (`auth/verify_email_password.html.twig`,
    `AuthController::askRegistrationPassword()`). Bon mot de passe : adresse confirmée et
    connexion, avec les mêmes redirections qu'avant (inscription « Structure » →
    `/structure/register`, ADR-0046 ; intention matching → accueil, ADR-0033). Mauvais
    mot de passe ou champ vide : rien ne change. La page propose « Mot de passe oublié »,
    dont le lien remplace le mot de passe et confirme l'adresse (complément du
    28/12/2026) : c'est la sortie de la propriétaire qui n'a jamais choisi ce mot de
    passe. Le formulaire porte un jeton CSRF et compte les essais : 5 par compte en
    15 minutes (`verify_email_password_limiter`), après quoi même le bon mot de passe
    est refusé jusqu'à la fin du délai.
  - **Compte déjà confirmé** : le lien ne connecte plus personne. Page de connexion,
    avec le même message que pour un lien trafiqué (« Ce compte est déjà confirmé »).
  - `EmailVerificationService::handleVerification()` est remplacée par `validateLink()`
    (contrôle du lien seul), `confirmAddress()` et `isRegistrationPassword()`.
  - **Option écartée** : laisser une nouvelle inscription remplacer le mot de passe d'un
    compte non confirmé (l'ancien lien de confirmation resterait valable).
  - **Ce que les réponses ne disent pas** (ADR-0046, point 11) : la page du mot de passe
    et son message d'erreur sont les mêmes pour un compte artiste et un compte structure,
    ni « tu » ni « vous », sans l'adresse. Le créateur reçoit le même refus de connexion
    avant et après le clic de la propriétaire ; après « Mot de passe oublié », le même
    refus que pour une adresse sans compte. Les signaux antérieurs restent tels quels,
    notés dans `docs/a-voir-ensuite.md` (« Cet email est déjà utilisé. » à l'inscription,
    refus « pas encore confirmée » avant le contrôle du mot de passe,
    `/verifier-email?id=N`).
  - **Pour une personne qui confirme son adresse depuis un autre appareil** : une étape
    de plus, son mot de passe. Aucune migration : la marque vit en session.
  - Tests : `SignupWithSomeoneElsesAddressTest` (scénario complet), `StructureSignupTest`,
    `EmailVerificationServiceTest`, `PendingVerificationSessionServiceTest`.
- Tests E2E : `AuthFlashMessagesTest`, `EmailVerificationResendTest`,
  `StructureEmailConfirmationTest`.
