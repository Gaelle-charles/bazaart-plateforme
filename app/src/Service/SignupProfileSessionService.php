<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\SignupProfileType;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Garde en session le choix « Artiste » ou « Structure » (valeur technique
 * 'organisation', SignupProfileType::Organisation) fait sur le bouton Google de la
 * page d'inscription, le temps de l'aller-retour chez Google (ADR-0046, D2).
 *
 * Le choix ne sert QUE si Google crée un nouveau compte (GoogleAuthenticator). Un
 * compte existant garde ses rôles : GoogleAuthenticator le signale alors avec
 * markExistingAccount(), et PostLoginRedirectResolver prévient la personne au lieu
 * d'ignorer son choix en silence (étape 0 bis). Sur la page de connexion, le bouton
 * Google n'a pas de paramètre : remember() efface alors toute valeur ancienne.
 *
 * Même style que MatchingFormSessionService : des clés de session préfixées
 * « bazaart_ », et toute la connaissance de ces clés reste dans ce service.
 *
 * La session survit à l'authentification : la stratégie de migration de session de
 * Symfony change l'identifiant sans vider les attributs (comme pour
 * MatchingFormSessionService).
 */
final class SignupProfileSessionService
{
    /** Choix fait sur le bouton Google : seule la valeur 'organisation' est stockée. */
    public const string SESSION_KEY = 'bazaart_google_signup_profile';

    /** Signal « Structure choisi, mais Google a retrouvé un compte existant » (booléen true). */
    public const string EXISTING_ACCOUNT_KEY = 'bazaart_google_signup_existing_account';

    /**
     * Appelé par GoogleController::connect() juste avant la redirection vers Google.
     *
     * Liste blanche : seul « Structure » est mémorisé. « Artiste » (le défaut, ou toute
     * valeur inconnue déjà ramenée à Artist par SignupProfileType::fromRequestValue())
     * EFFACE la clé : un choix ancien ne peut jamais resservir.
     */
    public function remember(SessionInterface $session, SignupProfileType $profileType): void
    {
        if ($profileType === SignupProfileType::Organisation) {
            $session->set(self::SESSION_KEY, $profileType->value);

            return;
        }

        $session->remove(self::SESSION_KEY);
    }

    /**
     * Lit puis efface le choix : il ne sert qu'une fois. Défaut : « Artiste ».
     * Une valeur inattendue en session (autre chaîne, autre type) donne aussi « Artiste ».
     */
    public function pull(SessionInterface $session): SignupProfileType
    {
        $value = $session->get(self::SESSION_KEY);
        $session->remove(self::SESSION_KEY);

        return SignupProfileType::fromRequestValue(is_string($value) ? $value : null);
    }

    /**
     * « Structure » a été choisi, mais Google a retrouvé un compte existant : le
     * choix n'a rien changé. Appelé par GoogleAuthenticator::authenticate().
     */
    public function markExistingAccount(SessionInterface $session): void
    {
        $session->set(self::EXISTING_ACCOUNT_KEY, true);
    }

    /**
     * Lit puis efface le signal : le message ne s'affiche qu'une fois.
     * Seule la valeur booléenne true compte (comparaison stricte).
     */
    public function pullExistingAccount(SessionInterface $session): bool
    {
        $value = $session->get(self::EXISTING_ACCOUNT_KEY) === true;
        $session->remove(self::EXISTING_ACCOUNT_KEY);

        return $value;
    }
}
