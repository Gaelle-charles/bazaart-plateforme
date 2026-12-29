<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\User;
use App\Exception\EmailNotVerifiedException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * UserChecker — vérifie l'état du compte avant l'authentification.
 *
 * Symfony appelle ce checker automatiquement pour TOUS les firewalls
 * qui le déclarent (formulaire de login ET Google OAuth via custom_authenticators).
 *
 * Deux refus (checkPreAuth()), pour les deux modes de connexion :
 *   1. Compte anonymisé (RGPD, droit à l'effacement). Son adresse a été remplacée
 *      par « anonymise_X@bazaart-deleted.fr » et son mot de passe par une valeur
 *      que personne ne connaît : ce refus est une sécurité de plus. Google, lui, ne
 *      retrouve jamais ce compte, puisqu'il cherche l'adresse Google, qui n'est plus
 *      celle du compte. Une connexion Google avec l'ancienne adresse crée donc un
 *      NOUVEAU compte, vide, comme une nouvelle inscription par le formulaire : rien
 *      de l'ancien compte n'y revient. (Ce commentaire disait avant que ce checker
 *      empêchait cette création : c'était faux, il ne voit jamais l'ancien compte
 *      dans ce cas.)
 *   2. Adresse email pas encore confirmée (détail dans checkPreAuth()).
 *
 * checkPreAuth() est appelé par Symfony AVANT la vérification du mot de passe
 * (formulaire). Pour Google, il est appelé dès que GoogleAuthenticator a retrouvé
 * ou créé le compte. Une exception levée ici bloque la connexion immédiatement.
 *
 * Enregistrement dans security.yaml :
 *   firewalls:
 *       main:
 *           user_checker: App\Security\UserChecker
 *
 * Convention Symfony : ce service est injecté via l'interface UserCheckerInterface.
 * L'autowiring Symfony reconnaît automatiquement l'implémentation si elle est
 * déclarée dans user_checker (pas besoin de configuration de service supplémentaire).
 */
class UserChecker implements UserCheckerInterface
{
    /**
     * Vérifié AVANT l'authentification (mot de passe, token OAuth...).
     *
     * Cette méthode est appelée par Symfony Security juste après que le provider
     * a chargé l'utilisateur depuis la base de données, mais AVANT que le
     * credentials (mot de passe ou token) soit vérifié.
     *
     * Si une exception est levée ici, l'authentification est avortée et
     * le message est affiché sur la page de login via le système de flash
     * de Symfony Security.
     *
     * @throws CustomUserMessageAccountStatusException si le compte est anonymisé
     * @throws EmailNotVerifiedException si l'adresse email n'est pas encore confirmée
     */
    public function checkPreAuth(UserInterface $user): void
    {
        // On ne traite que les entités User de l'application.
        // UserInterface est plus générique : on pourrait recevoir un autre type
        // dans un contexte multi-firewall avec plusieurs providers.
        if (!$user instanceof User) {
            return;
        }

        // ── Vérification 1 : compte anonymisé (RGPD) ─────────────────────────
        //
        // Bloquer les comptes anonymisés (demande RGPD d'effacement traitée).
        // isAnonymized() retourne true si anonymizedAt !== null.
        //
        // Message intentionnellement vague : ne pas révéler que le compte
        // "existait" et a été supprimé (protection vie privée, RGPD art. 5.1.c).
        // CustomUserMessageAccountStatusException est rendu par Symfony Security
        // dans le template de login — pas besoin de le gérer manuellement.
        if ($user->isAnonymized()) {
            throw new CustomUserMessageAccountStatusException(
                'Ce compte n\'est plus accessible. Contactez support@bazaart.fr pour toute question.'
            );
        }

        // ── Vérification 2 : email non confirmé (Lot 1, vérification email) ───
        //
        // Un compte dont l'adresse email n'a pas encore été confirmée ne peut
        // pas se connecter. Le parcours de confirmation est :
        //   1. Inscription → email envoyé avec lien signé
        //   2. Clic sur le lien → isVerified=true → connexion possible
        //
        // Ce blocage couvre TOUS les modes d'authentification déclarés dans
        // security.yaml pour le firewall "main" : form_login ET Google OAuth.
        //
        // Pour Google, deux cas :
        //   - compte CRÉÉ par Google : confirmé d'office à sa création (Google a
        //     vérifié l'adresse, GoogleAuthenticator::authenticate()), donc jamais
        //     bloqué ici ;
        //   - compte EXISTANT, créé par le formulaire et jamais confirmé, que Google
        //     retrouve (même adresse, à la casse près, ADR-0045) : il EST bloqué ici,
        //     exprès. Le confirmer sur la foi de Google garderait le mot de passe
        //     choisi à sa création, peut-être par quelqu'un d'autre que la
        //     propriétaire de l'adresse. GoogleAuthenticator::onAuthenticationFailure()
        //     envoie la personne vers « Mot de passe oublié » : le lien remplace ce mot
        //     de passe et confirme l'adresse (PasswordResetService::resetPassword()).
        //     (Ce commentaire disait avant que Google n'était jamais bloqué ici :
        //     c'était faux pour ce second cas.)
        //
        // Message avec instruction claire : l'utilisateur sait quoi faire.
        //
        // Exception dédiée (EmailNotVerifiedException) : la page de connexion la
        // reconnaît et affiche, sous ce message, un bouton « Recevoir un nouveau lien
        // de confirmation » qui reprend l'adresse saisie (cf. AuthController::login()).
        // Ce bouton ne concerne que le formulaire : le refus Google est traité par
        // GoogleAuthenticator, qui affiche son propre message.
        // Avant, le message renvoyait vers /verifier-email/confirmation, une page qui,
        // sans session, redirigeait vers /register : une impasse.
        //
        // À savoir : checkPreAuth() s'exécute AVANT la vérification du mot de passe.
        // Ce message, et donc le bouton, s'affichent aussi avec un mauvais mot de
        // passe. Le bouton ne donne pas plus de pouvoir que le formulaire public de
        // /verifier-email/confirmation : même limite de 3 renvois / 10 min / adresse.
        //
        // Formulation NEUTRE (ni « tu » ni « vous ») : ce message s'affiche avant la
        // vérification du mot de passe, à quiconque tape l'adresse. Le pronom d'un
        // compte (« vous » pour une structure, décision de Gaëlle du 19/12/2026,
        // ADR-0046) révélerait son type. L'email de confirmation, lui, suit le compte.
        if (!$user->isVerified()) {
            throw new EmailNotVerifiedException(
                'Cette adresse email n\'est pas encore confirmée. '
                . 'Le lien de confirmation a été envoyé par email ; s\'il a expiré ou reste introuvable, '
                . 'un nouveau lien peut être demandé ci-dessous.'
            );
        }
    }

    /**
     * Vérifié APRÈS l'authentification réussie.
     *
     * Appelé une fois que les credentials ont été validés avec succès.
     * Permet de bloquer des comptes dans des états spéciaux POST-authentification
     * (ex : compte suspendu, email non vérifié avec délai de grâce expiré...).
     *
     * Non utilisé en V1 — réservé pour des vérifications futures.
     * Ex V2 : bloquer un compte suspendu par un admin après une modération.
     */
    public function checkPostAuth(UserInterface $user): void
    {
        // Rien à vérifier en V1 après authentification réussie.
    }
}
