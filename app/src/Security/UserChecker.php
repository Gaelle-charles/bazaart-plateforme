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
 * Problème résolu :
 *   Sans ce checker, un compte anonymisé (RGPD droit à l'oubli) peut être
 *   contourné via Google OAuth. Si l'utilisateur tente de se reconnecter
 *   avec Google après anonymisation, GoogleAuthenticator ne trouve plus son
 *   email (remplacé par "anonymise_X@bazaart-deleted.fr") et crée un NOUVEAU
 *   compte — ce qui bypass complètement l'anonymisation.
 *
 * Solution :
 *   checkPreAuth() est appelé par Symfony AVANT la vérification du mot de passe
 *   ou du token OAuth. Si le compte est marqué anonymisé (anonymizedAt != null),
 *   on lève une exception qui bloque l'authentification immédiatement.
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
        // (Pour Google, isVerified est mis à true à la création du compte —
        //  voir GoogleAuthenticator::authenticate() — donc ce bloc ne les bloque pas.)
        //
        // Message avec instruction claire : l'utilisateur sait quoi faire.
        //
        // Exception dédiée (EmailNotVerifiedException) : la page de connexion la
        // reconnaît et affiche, sous ce message, un bouton « Recevoir un nouveau lien
        // de confirmation » qui reprend l'adresse saisie (cf. AuthController::login()).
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
