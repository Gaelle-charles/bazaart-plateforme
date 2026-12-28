# ADR-0041 — Profil artiste d'un compte supprimé : masquer seulement, ou aussi effacer

- **Date** : 2026-12-18 (décision le 2026-12-21)
- **Statut** : accepté (option B)
- **Décidé par** : Gaëlle

## Contexte

Quand un membre demande la suppression de son compte (espace RGPD, `/profil/rgpd`),
Bazaart ne supprime pas la ligne du compte : il l'anonymise
(`RgpdService::anonymizeUser()`), pour garder les posts, messages et sujets de forum
déjà publiés. L'e-mail est remplacé, le mot de passe rendu inutilisable, les données
bancaires supprimées.

Le profil artiste n'était pas touché : nom de scène, bio, photo, ville et liens
restaient visibles dans l'annuaire et sur la page publique `/profile/artist/{id}`.
La politique de confidentialité dit l'inverse : le profil est public parce que la
personne l'a choisi (consentement, art. 6.1.a), et après une suppression ses contenus
« ne sont plus rattachés à [son] identité ».

Depuis le correctif `fix(rgpd): masquer le profil artiste des comptes anonymisés`,
ces profils ne s'affichent plus nulle part : absents de l'annuaire, page publique en
404, nom de scène retiré du fil, plus de lien depuis le forum ni depuis les articles.
Mais leurs données restent en base, et la photo reste un fichier sur le serveur.

Il reste à décider si on s'en tient là ou si on efface aussi ces données.

## Options envisagées

1. **Option A — Masquer seulement (en place aujourd'hui)**
   - Avantages : rien n'est perdu. Si le compte a été supprimé par erreur, ou si la
     personne revient, on peut tout réafficher. Aucune opération irréversible.
   - Inconvénients : Bazaart garde des données personnelles dont il n'a plus l'usage,
     ce que le RGPD demande d'éviter (minimisation, art. 5). La photo reste dans le
     dossier public `public/uploads/avatars` : quelqu'un qui a gardé son adresse peut
     encore l'ouvrir. Le prénom et le nom du compte restent visibles de l'équipe.

2. **Option B — Masquer et effacer au moment de la suppression**
   - Ce qui serait effacé : la bio, la ville, les liens (site, portfolio, réseaux) et
     le fichier photo sur le disque. Le nom de scène serait remplacé par
     « Compte supprimé » (le champ ne peut pas rester vide). À trancher en même
     temps : effacer aussi le prénom et le nom du compte. Les disciplines et le statut
     juridique n'identifient personne à eux seuls ; on peut les garder pour des
     statistiques.
   - Avantages : c'est ce que la personne a demandé. Plus rien ne la relie au profil,
     et la photo disparaît vraiment.
   - Inconvénients : irréversible. Un compte supprimé par erreur ne peut plus être
     restauré à l'identique.

## Décision

Option B, retenue par Gaëlle le 21/12/2026 : « Effectue ce qui se fait en général pour
une suppression de compte. »

Ce qui se fait en général : effacer tout ce qui identifie la personne, garder ce que la
loi oblige à garder, et laisser sous un nom neutre ce qu'elle a partagé avec d'autres
membres, pour ne pas trouer les conversations. À la suppression du compte :

- **Effacé** : le prénom, le nom, les réponses « ce que je cherche » de l'accueil et le
  lien de réinitialisation du mot de passe en cours. Dans le profil artiste : la bio, la
  ville, les liens et le fichier photo ; le nom de scène devient « Compte supprimé ».
  Dans le profil structure : le SIRET, la description, le site, l'e-mail de contact, la
  ville et le fichier logo ; le nom devient « Compte supprimé ».
- **Supprimé** : les notifications reçues, les favoris, l'alerte ressources, les
  consultations de matchs, les propositions de formation (mini-bio, lien de
  portfolio) et les inscriptions aux lives à venir.
- **Retiré des notifications des autres membres** : le nom du membre dans les
  notifications de message et de réponse au forum qu'il leur a envoyées.
- **Gardé** : les posts, commentaires, sujets et réponses du forum, messages envoyés et
  ressources, affichés sous « Compte supprimé » ; les disciplines et le statut juridique,
  qui n'identifient personne à eux seuls ; les inscriptions aux lives passés ;
  l'historique des abonnements et des paiements, que le Code de commerce impose de
  garder 10 ans (art. L123-22).

L'abonnement en cours, s'il y en a un, est arrêté chez Stripe avant tout le reste :
plus aucun prélèvement, sans remboursement de la période en cours (CGU, article 11.3).
Si Stripe ne répond pas, la suppression n'a pas lieu : le membre reste connecté, voit
un message et peut réessayer. Sinon il serait prélevé sans pouvoir se reconnecter
pour arrêter son abonnement.

Le reste de l'anonymisation ne change pas : e-mail remplacé, mot de passe inutilisable,
rôles retirés, coordonnées bancaires et pièce d'identité de versement supprimées.

## Conséquences

- Le masquage reste la règle d'affichage : `ArtistProfile::isPubliclyVisible()`,
  reprise en requête dans `ArtistProfileRepository` (`findAllForDirectory()`,
  `findPubliclyVisible()`). Toute nouvelle page qui affiche des profils d'artistes doit
  passer par elle.
- L'effacement est fait par `AccountErasureService::erasePersonalData()`, appelé par
  `RgpdService::anonymizeUser()` dans la même transaction que le reste. La photo et le
  logo ne sont supprimés du disque qu'une fois la transaction validée : si
  l'enregistrement échoue, rien n'est perdu. Toute donnée personnelle ajoutée plus tard
  au compte doit être ajoutée à ce service, et à l'export.
- Un compte supprimé par erreur ne peut plus être restauré à l'identique.
- Aucun e-mail ne part vers l'adresse d'un compte supprimé
  (`DeletedAccountMailGuard`, au niveau du Mailer) : certains envois visent encore
  tous les inscrits, comme l'annulation d'une formation, et le domaine
  `bazaart-deleted.fr` n'existe pas (ces e-mails reviendraient en erreur).
- Les ressources publiées par une structure supprimée restent en ligne, sous
  « Compte supprimé ».
- Les notifications de réponse au forum ne gardent plus le nom de l'auteur de la
  réponse, qui n'était affiché nulle part : pour les nouvelles, il n'y a plus rien à
  effacer.
- Les comptes supprimés avant la mise en ligne gardent leurs données tant que la
  commande `app:rgpd:effacer-comptes-supprimes` n'a pas été lancée. Sans option, elle
  liste ce qui reste, compte par compte, sans rien modifier. Avec `--force`, elle
  demande confirmation (la lancer avec `docker exec -it` : sans terminal, elle
  abandonne sans rien modifier, sauf si `--no-interaction` est ajouté en toutes
  lettres) puis efface en rappelant `RgpdService::anonymizeUser()`, qui
  garde la date de suppression d'origine ; un compte dont l'abonnement ne peut pas être
  arrêté chez Stripe est laissé intact et signalé. À lancer en production seulement
  avec l'accord explicite de Gaëlle, après une sauvegarde de la base, de préférence en
  l'essayant d'abord sur une copie. Pas de migration Doctrine pour cela : une
  migration part automatiquement au déploiement, un effacement ne doit pas pouvoir
  partir sans décision.
- L'historique des paiements des comptes supprimés est effacé au bout de 10 ans, et
  les comptes inactifs depuis 3 ans sont supprimés après un e-mail : ADR-0042.

## Points relevés en chemin (hors de cette décision)

- **Abonnement** : rien n'annulait l'abonnement chez Stripe quand un compte était
  supprimé ; un membre abonné risquait d'être encore prélevé. Traité avec l'option B
  (voir la décision). Les comptes supprimés avant la mise en ligne sont repris par
  la commande `app:rgpd:effacer-comptes-supprimes`.
- **Export** : complété (prénom et nom, profil organisation, commentaires, réactions,
  favoris, abonnement, paiements...). L'espace projets interne (ADR-0037) n'est pas
  encore couvert.
- **Nom des membres** : le forum, le fil, la messagerie et ses notifications, les
  lives et leur e-mail de rappel, et l'accueil de l'espace membre affichaient le début
  de l'e-mail d'un membre (avant le « @ »). Corrigé à la demande de Gaëlle : partout,
  un membre apparaît sous son nom d'affichage d'artiste, sinon le nom de sa structure,
  sinon son prénom, et un compte supprimé sous « Compte supprimé »
  (`User::getPublicName()`). Un compte créé avec Google n'a pas de prénom : il apparaît
  sous « Membre » tant qu'il n'a pas de nom d'affichage. Restent volontairement à
  l'e-mail : les listes de l'administration, les e-mails internes à l'équipe, l'espace
  projets interne, et le « Bonjour … » des e-mails, qui salue chaque membre avec le
  début de sa propre adresse.
- **Notifications** : une notification de message garde le nom de l'expéditeur au
  moment de l'envoi. Les plus anciennes gardent le début de son e-mail (il n'est plus
  affiché). Traité avec l'option B : à la suppression du compte, ces informations sont
  retirées des notifications des autres membres, qui affichent alors un texte générique.
- **Articles** : si un administrateur modifie un article dont l'artiste présenté·e a
  supprimé son compte, le lien vers cet artiste est retiré à l'enregistrement (la
  liste de choix ne le propose plus).
- **Profil organisation** : il n'a pas de page publique, mais son nom est affiché sur
  les ressources qu'il a publiées. Avec l'option B, ce nom devient « Compte supprimé »
  à la suppression du compte.
