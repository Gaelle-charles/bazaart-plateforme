# ADR-0044 — Versements : coordonnées effacées 6 mois après le dernier versement

- **Date** : 2026-12-28
- **Statut** : accepté
- **Décidé par** : Gaëlle

## Contexte

La page « Mes coordonnées de versement » (`templates/creator/payout_form.html.twig`)
promet aux créateurs : « Elles seront supprimées sur ta demande ou 6 mois après le
dernier versement. » Elles : le nom du titulaire, l'IBAN, le BIC, le SIRET et la pièce
d'identité (`CreatorPayoutProfile`, [[0027]]).

Rien ne tenait cette promesse (point relevé dans [[0042]]) :

- **6 mois après le dernier versement** : les versements sont des virements faits par
  l'équipe, hors du site. Le site ne connaissait pas leur date.
- **Sur ta demande** : aucun bouton ne permettait d'effacer un dossier seul. Seule la
  suppression du compte entier l'effaçait.

La politique de confidentialité disait donc seulement « supprimées sur votre demande
et, au plus tard, à la suppression de votre compte ».

## Options envisagées

1. **Tenir la promesse** (retenu) : l'équipe note chaque virement sur le site, et le
   site efface le dossier 6 mois après le dernier.
   - Avantages : la durée promise est appliquée, et la page de l'artiste peut annoncer
     le jour exact de l'effacement.
   - Inconvénients : un clic de plus pour l'équipe après chaque virement ; un artiste
     qui n'a pas eu de versement depuis 6 mois doit redonner ses coordonnées avant le
     suivant.
2. **Changer la phrase** : ne promettre que l'effacement sur demande et à la
   suppression du compte.
   - Avantages : rien à construire.
   - Inconvénients : des IBAN et des pièces d'identité gardés sans limite pour des
     artistes qui ne sont plus payés, contre la minimisation des données.

## Décision

Option 1, choisie par Gaëlle le 28/12/2026.

- **Noter le versement** : sur chaque dossier validé de `/admin/versements`, un champ
  « Versement du » (aujourd'hui par défaut, ou un jour passé si le virement est noté
  après coup) et un bouton « Noter le versement ». Le jour est gardé dans
  `creator_payout_profiles.last_payout_at` (migration `Version20261228120000`).
  Refusés : un dossier pas validé, un jour dans le futur ou avant le dépôt du dossier.
  Un jour plus ancien que le dernier versement déjà noté ne change rien : une erreur
  de saisie ne peut pas avancer l'effacement (`CreatorPayoutService::recordPayout()`).
- **Effacement 6 mois après** : chaque nuit, `app:rgpd:durees-de-conservation`
  (étape 4) efface le dossier dont le dernier versement date de 6 mois, au jour près,
  dès minuit (`CreatorPayoutRetentionService`). Un mois trop court ne déborde pas :
  un versement du 31 août est effacé le 28 février (le 29 les années bissextiles).
  L'artiste reçoit un court e-mail (`templates/emails/payout_details_erased.*`) qui
  le lui dit et l'invite à redonner ses coordonnées avant un prochain versement.
- **Sur demande** : un bouton « Effacer ce dossier » sur chaque dossier de
  `/admin/versements`, avec confirmation, pour quand l'artiste le demande à
  bonjourbazaart@gmail.com. Pas d'e-mail automatique : l'équipe répond à la demande.
- **Ce qui est effacé**, dans les deux cas (`CreatorPayoutService::erase()`) : le
  fichier de la pièce d'identité d'abord, puis la ligne du dossier (titulaire, IBAN,
  BIC, SIRET, statut). Si le disque refuse de supprimer le fichier, rien n'est effacé
  en base, pour ne pas laisser une pièce d'identité que plus aucun dossier ne
  mentionne ; la nuit suivante, la tâche réessaie, et la commande sort en échec.
  Le compte reste : l'artiste peut déposer un nouveau dossier, à vérifier.
- **Sans versement noté**, le dossier n'est jamais effacé par la tâche de nuit : il
  reste jusqu'à la demande de l'artiste ou la suppression de son compte, comme le dit
  la politique.
- **Dossiers existants** : leurs versements passés sont inconnus, la colonne reste
  vide, rien n'est effacé tant que l'équipe n'a rien noté. Pour un artiste déjà payé,
  l'équipe peut noter le jour réel de son dernier virement : s'il a plus de 6 mois,
  le dossier part la nuit suivante.
- **Textes** : la page de l'artiste et la liste de l'admin affichent le dernier
  versement et le jour d'effacement prévu ; la politique de confidentialité (section 4)
  dit « supprimées 6 mois après votre dernier versement, ou plus tôt si vous le
  demandez » ; l'export « Mes données » contient `dernier_versement_le`.

## Conséquences

- L'équipe doit cliquer « Noter le versement » après chaque virement. Un oubli ne fait
  rien effacer : il retarde seulement l'effacement, jusqu'au prochain versement noté.
- Les 6 mois partent du versement, pas de la dernière modification du dossier : un
  artiste qui change d'IBAN 5 mois après un versement voit son dossier effacé un mois
  plus tard s'il n'est pas payé entre-temps. L'e-mail le prévient.
- Un premier pas vers le « Lot 4 » de [[0027]] (suivi des virements : montant,
  référence, « payé / à payer »), qui n'est pas fait : seul le jour est noté.

## Liens

- Tient la promesse relevée dans [[0042]] (points relevés en chemin).
- Complète [[0027]] (versements manuels aux créateurs) et [[0041]] (le dossier est
  aussi effacé à la suppression du compte).
