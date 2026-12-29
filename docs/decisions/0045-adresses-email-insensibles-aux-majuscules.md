# ADR-0045 — Adresses email insensibles aux majuscules, sans migration

- **Date** : 2026-12-28
- **Statut** : accepté
- **Décidé par** : Gaëlle
- **Numéro** : publié d'abord sous le numéro 0044 (demande de fusion n°31), renuméroté 0045
  le même jour. L'ADR-0044 est celui des versements (n°30), fusionné trois minutes avant.

## Contexte

Les adresses email sont enregistrées telles qu'elles ont été saisies à l'inscription,
majuscules comprises (« Alice@Exemple.fr »). Plusieurs parcours comparaient l'adresse
tapée à l'identique :

1. **Mot de passe oublié** : `ForgotPasswordController` mettait l'adresse tapée en
   minuscules, puis `PasswordResetService` cherchait le compte à l'identique. Un compte
   inscrit avec une majuscule ne recevait donc jamais l'email de réinitialisation, quelle
   que soit l'adresse tapée, et la réponse neutre de la page ne disait rien.
2. **Connexion** : le fournisseur d'utilisateurs (`property: email` dans `security.yaml`)
   cherchait à l'identique. « alice@… » ne permettait pas d'entrer dans le compte
   « Alice@… ».
3. **Connexion Google** : Google donne en général l'adresse en minuscules. Pour un compte
   inscrit en « Alice@gmail.com », la recherche échouait et un second compte était créé.
4. **Inscription** : le contrôle des doublons comparait à l'identique. « Alice@… »
   pouvait s'inscrire alors que « alice@… » existait déjà.
5. Le renvoi du lien de confirmation (ADR-0043) et la commande `app:promote-admin`
   cherchaient aussi à l'identique. Seul l'espace projets
   (`ProjectMemberService::findUserByEmail()`) ignorait déjà les majuscules.

## Options envisagées

1. **Correction minimale** : retirer la mise en minuscules du mot de passe oublié. La
   réinitialisation marche si l'adresse est tapée comme à l'inscription, comme pour la
   connexion. Les deux restent sensibles aux majuscules, et le second compte créé par
   Google aussi.
2. **Une seule recherche, insensible aux majuscules, partout, sans migration** : les
   adresses enregistrées ne changent pas.
3. **L'option 2, plus une migration** qui passe toutes les adresses en minuscules. Plus
   propre à terme, mais elle échoue à la mise en ligne si deux comptes ne diffèrent que
   par les majuscules : il faudrait d'abord le vérifier sur le serveur et traiter ces
   doublons.

## Décision

Option 2.

- `UserRepository::findOneByEmailIgnoringCase()` compare `LOWER(email)` des deux côtés :
  les deux valeurs suivent la même règle, lettres accentuées comprises. Toutes les
  recherches de compte par adresse passent par elle :
  - la connexion : `UserRepository` implémente `UserLoaderInterface`, et le fournisseur
    n'a plus de `property: email` ;
  - le mot de passe oublié et le renvoi du lien de confirmation ;
  - la connexion Google ;
  - l'inscription et la création d'un compte par un admin ;
  - `app:promote-admin` et l'espace projets.
- **Doublons existants** (deux comptes qui ne diffèrent que par les majuscules) :
  l'adresse identique à celle tapée l'emporte ; sinon, le compte le plus ancien (plus
  petit id).
- Les emails partent toujours à l'adresse enregistrée du compte, pas à celle tapée.
- La limite de renvoi du lien de confirmation (3 par 10 minutes et par adresse) compte
  l'adresse en minuscules. Sinon, comme le compte est retrouvé quelle que soit la casse,
  chaque variante (« alice@… », « Alice@… », « ALICE@… »…) aurait sa propre limite, et
  autant d'emails partiraient vers la même boîte.
- Les nouvelles inscriptions gardent l'adresse telle qu'elle est saisie.

## Conséquences

- Une personne inscrite avec une majuscule se connecte et réinitialise son mot de passe,
  quelle que soit la casse tapée. Google retrouve son compte au lieu d'en créer un second.
  L'inscription refuse une adresse déjà prise à la casse près.
- **Doublons existants** : ils restent en base. Avec la règle ci-dessus, le compte le plus
  récent ne s'atteint plus qu'en tapant son adresse exacte. Pour savoir s'il y en a
  (lecture seule) :
  `SELECT COUNT(*) FROM (SELECT 1 FROM users GROUP BY LOWER(email) HAVING COUNT(*) > 1) d;`
- **Performance** : la recherche n'utilise pas l'index unique de `email` et parcourt la
  table `users`, ce qui reste rapide à sa taille actuelle. Si la table grossit beaucoup,
  on pourra ajouter par migration un index `CREATE INDEX … ON users (LOWER(email))`.
- **Deux créations au même instant** (vu à la relecture du 28/12/2026) : le refus d'une
  adresse déjà prise à la casse près est un contrôle de l'application (recherche, puis
  enregistrement), et l'index unique de `email` compare à l'identique. Deux créations
  qui arrivent en même temps pour « Alice@x.fr » et « alice@x.fr » (deux inscriptions,
  ou une inscription et une première connexion Google) passent donc toutes les deux :
  deux comptes pour la même boîte. Cas très improbable ; la règle des doublons ci-dessus
  garde la connexion prévisible. Avec la même casse, l'index unique refuse la seconde,
  mais ni l'inscription ni la connexion Google ne traitent ce refus : erreur 500. Pour
  fermer les deux cas, plus tard : une migration avec un index UNIQUE sur
  `LOWER(email)`, après avoir traité les doublons trouvés par la requête ci-dessus
  (sinon la migration échoue) ; puis, quand l'enregistrement est refusé, la réponse
  « Cet email est déjà utilisé. » à l'inscription, et une nouvelle recherche du compte,
  qui existe alors, pour la connexion Google.
- **Règle pour la suite** : toute nouvelle recherche de compte par adresse passe par
  `findOneByEmailIgnoringCase()`, jamais par `findOneBy(['email' => …])`.
- Tests E2E : `EmailCaseInsensitiveTest`.
