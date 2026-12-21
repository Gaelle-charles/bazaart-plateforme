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

- **Sécurité** : le lien de confirmation connecte aussi la personne à son compte
  (`AuthController::verifyEmail()`). Il reste donc une clé du compte pendant 24 heures
  pour qui a accès à la boîte mail. Le lien de réinitialisation du mot de passe reste à
  1 heure.
- **Limite connue** : le contrôle « adresse non confirmée » a lieu avant la vérification
  du mot de passe (`checkPreAuth`). Le refus, et donc le bouton, s'affichent aussi avec un
  mauvais mot de passe. Le bouton ne donne pas plus de pouvoir que le formulaire public
  (3 renvois / 10 min / adresse).
- **À garder synchronisé** : `lifetime` dans `config/packages/symfonycasts_verify_email.yaml`
  et la durée affichée, `EmailVerificationService::LINK_VALIDITY_LABEL`.
- Tests E2E : `AuthFlashMessagesTest`, `EmailVerificationResendTest`.
