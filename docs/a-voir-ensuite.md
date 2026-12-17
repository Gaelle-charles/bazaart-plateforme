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

## Dette technique repérée

- PHPStan et les tests n'ont pas pu être lancés pendant la refonte (dépendances
  de développement absentes de l'environnement) : à lancer avant ou juste après
  la mise en ligne.
- Références de la page Accompagnement et sujets du formulaire de contact
  écrits en dur (gabarit et enum) : à rendre modifiables dans l'admin si besoin.
