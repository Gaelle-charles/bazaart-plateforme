# ADR-0042 — Durées de conservation : comptes inactifs et historique des paiements

- **Date** : 2026-12-21
- **Statut** : accepté
- **Décidé par** : Gaëlle

## Contexte

La politique de confidentialité annonçait trois choses que le site ne faisait pas :

1. **Comptes inactifs** : « après 3 ans d'inactivité, nous envoyons un email de
   relance. Sans réponse sous 30 jours, les données personnelles sont anonymisées. »
   Rien ne le faisait, et le site n'enregistrait même pas la date de dernière
   connexion.
2. **Coordonnées bancaires** : « Bazaart ne stocke aucune coordonnée bancaire »
   (politique, section 5) et « Bazaart ne stocke jamais vos coordonnées bancaires »
   (CGU, 11.5). Or les personnes que Bazaart paie par virement (après un atelier, par
   exemple) déposent leur IBAN, leur BIC, leur SIRET, le nom du titulaire du compte et
   une pièce d'identité (page « Mes coordonnées de versement », `CreatorPayoutProfile`).
3. **Historique des paiements** : gardé 10 ans après la suppression du compte, comme
   le Code de commerce l'impose (art. L123-22), mais rien ne l'effaçait ensuite.

## Options envisagées

Pour les comptes inactifs et l'historique des paiements :

1. **Automatique, chaque nuit** (retenu)
   - Avantages : la règle annoncée est appliquée sans dépendre de la mémoire de
     quelqu'un ; chaque personne est prévenue 30 jours avant.
   - Inconvénients : un effacement part sans décision humaine au cas par cas.
2. **À la main** : l'équipe lance une commande quand elle le décide.
   - Avantages : l'équipe garde la main sur chaque effacement.
   - Inconvénients : la politique promet une durée ; un oubli la rendrait fausse.

Pour les coordonnées bancaires, une seule option : corriger les textes. Le site a
besoin de l'IBAN pour payer.

## Décision

Automatique pour les deux, choisi par Gaëlle le 21/12/2026.

**Comptes inactifs** (`InactiveAccountService`) :

- La date de dernière connexion est enregistrée à chaque connexion : formulaire,
  Google, « se souvenir de moi » (`RecordLastLoginListener`). Pour les comptes
  existants, la migration `Version20261221200000` la fixe au jour du déploiement : on
  ne connaît pas leur vraie dernière connexion, leurs 3 ans partent donc de là. Aucun
  e-mail ne part avant fin 2029.
- Au bout de 3 ans sans connexion (depuis la création, pour qui ne s'est jamais
  connecté), la personne reçoit un e-mail (`templates/emails/inactive_account_warning.*`)
  qui annonce le jour de la suppression : 30 jours après l'envoi. La date d'envoi
  n'est notée que si l'e-mail est parti ; sinon il repart la nuit suivante.
- 50 e-mails au plus par nuit : fin 2029, tous les comptes qui ne se seront pas
  reconnectés depuis le déploiement atteindront 3 ans le même jour, et un envoi
  massif dépasserait le quota quotidien du service d'e-mails (Brevo ou Resend), au
  risque de bloquer le mot de passe oublié. Chacun garde ses 30 jours à compter de
  son propre e-mail.
- Se connecter suffit à garder son compte : la connexion annule la suppression
  annoncée.
- Sans connexion, le jour annoncé, le compte est supprimé comme si la personne
  l'avait demandé (`RgpdService::anonymizeUser()`, ADR-0041).
- Jamais concernés : les comptes de l'équipe (`ROLE_ADMIN`, et `ROLE_PROJECT`, qui
  n'est pas hérité de `ROLE_ADMIN`, ADR-0037) et ceux qui ont un abonnement en cours.
  Un compte qui le devient entre l'e-mail et la suppression est gardé et sort du
  circuit.

**Historique des paiements** (`PaymentHistoryRetentionService`) :

- Seulement pour les comptes supprimés : tant que le compte existe, son historique en
  fait partie.
- Les paiements de formations et les abonnements terminés sont effacés quand leur
  dernière opération (paiement, remboursement, fin de période, résiliation) date d'une
  année close depuis 10 ans. L'exercice de Bazaart suit l'année civile : un paiement de
  2026 s'efface à partir du 01/01/2037. Rien ne s'efface donc avant 2037.
- Un abonnement qui n'est pas terminé n'est jamais effacé.

**Coordonnées de versement** : la politique (sections 2 à 5) et les CGU (11.5) disent
maintenant ce qui est gardé, pourquoi et jusqu'à quand. Le numéro de carte, lui, est
bien saisi chez Stripe : Bazaart ne le voit pas.

## Conséquences

- La commande `app:rgpd:durees-de-conservation` fait tout, chaque nuit, dans cet
  ordre : suppression des comptes prévenus il y a 30 jours, e-mails aux comptes
  inactifs, effacement des paiements de plus de 10 ans. Cron à 12 h UTC, soit 8 h en
  Guadeloupe (`docs/scraping-cron.md`). Avec `--dry-run`, elle montre ce qui serait
  fait sans rien envoyer ni modifier. Son journal (`/var/log/bazaart-rgpd.log`) ne
  contient que des numéros de compte, jamais d'e-mail ni de nom.
- Sans la ligne de cron sur le serveur, rien ne se passe : elle est à ajouter à la
  mise en ligne.
- Contrairement à `app:rgpd:effacer-comptes-supprimes` (ADR-0041), aucune question
  n'est posée : la commande tourne sans personne devant, et chaque suppression a été
  annoncée à la personne par e-mail 30 jours avant.
- Une adresse abandonnée ne reçoit pas l'e-mail : le compte est supprimé 30 jours
  plus tard, comme l'annonce la politique.
- La date de dernière connexion figure dans l'export RGPD et est effacée à la
  suppression du compte.
- Toute nouvelle table de paiements devra être ajoutée à
  `PaymentHistoryRetentionService`.

## Points relevés en chemin (hors de cette décision)

- **Versements, « 6 mois après le dernier versement »** : la page « Mes coordonnées
  de versement » promet de supprimer l'IBAN et la pièce d'identité sur demande « ou
  6 mois après le dernier versement ». Le site ne connaît pas la date des versements
  (ce sont des virements faits par l'équipe) : rien ne le fait. La politique dit
  seulement ce que le site garantit : supprimées sur demande et, au plus tard, à la
  suppression du compte. À trancher par Gaëlle. **Tranché le 28/12/2026 : la
  promesse est tenue, voir [[0044]].**
- **Pièce d'identité** : elle reste sur le serveur une fois le dossier vérifié, et
  n'est remplacée que si la personne en dépose une nouvelle. Par minimisation, on
  pourrait la supprimer après la vérification. Non modifié.
- **Politique, section 8** : elle promet un e-mail aux membres en cas de modification
  importante. Ces corrections vont dans le sens des membres (plus d'effacement) ou
  rectifient un texte faux ; à Gaëlle de juger s'il faut l'e-mail.
