# ADR-0041 — Profil artiste d'un compte supprimé : masquer seulement, ou aussi effacer

- **Date** : 2026-12-18
- **Statut** : proposé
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

En attente de Gaëlle.

En attendant, l'option A est en place : c'est la seule qui ne perd rien, et l'option B
peut s'y ajouter plus tard sans rien défaire. Aucune donnée n'a été effacée.

## Conséquences

**Dans les deux cas.** Le masquage repose sur une seule règle :
`ArtistProfile::isPubliclyVisible()`, reprise en requête dans
`ArtistProfileRepository` (`findAllForDirectory()`, `findPubliclyVisible()`). Toute
nouvelle page qui affiche des profils d'artistes doit passer par elle.

**Si A est retenue.** Rien de plus dans le code. La politique de confidentialité doit
dire que le profil est masqué, pas effacé, et préciser la durée de conservation.

**Si B est retenue.**
- `RgpdService::anonymizeUser()` efface les champs choisis et supprime le fichier
  photo, dans la même opération que le reste de l'anonymisation.
- Le test `RgpdServiceTest::testAnonymizeUser_AvecProfilArtiste_LeMasqueSansRienEffacer`
  change de sens : il vérifie aujourd'hui que rien n'est effacé.
- Les comptes anonymisés avant la mise en ligne garderaient leurs données. Il faudrait
  un nettoyage ponctuel, par une commande dédiée, essayée d'abord sur une copie de la
  base, et lancée en production seulement avec l'accord explicite de Gaëlle. Pas de
  migration Doctrine pour cela : une migration part automatiquement au déploiement,
  un effacement ne doit pas pouvoir partir sans décision.

## Points relevés en chemin (hors de cette décision)

- **Abonnement** : rien n'annule l'abonnement chez Stripe quand un compte est
  supprimé. Un membre abonné qui supprime son compte risque d'être encore prélevé.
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
  moment de l'envoi, même si son compte est supprimé ensuite. Les plus anciennes
  gardent le début de son e-mail (il n'est plus affiché). À traiter avec l'option B
  si elle est retenue.
- **Articles** : si un administrateur modifie un article dont l'artiste présenté·e a
  supprimé son compte, le lien vers cet artiste est retiré à l'enregistrement (la
  liste de choix ne le propose plus).
- **Profil organisation** : il n'a pas de page publique, mais son nom reste affiché
  sur les ressources qu'il a publiées. Non traité ici.
