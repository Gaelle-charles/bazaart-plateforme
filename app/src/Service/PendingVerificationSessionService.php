<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\SignupProfileType;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Garde en session ce que la page « Vérifiez votre boîte mail »
 * (/verifier-email/confirmation) doit savoir sur la personne qui la lit :
 *   - l'adresse en attente de confirmation (affichée, et reprise par le bouton
 *     « Renvoyer l'email de confirmation ») ;
 *   - le choix fait à l'inscription DANS CE NAVIGATEUR (« Artiste » ou
 *     « Structure »), pour écrire la page et ses messages en « tu » ou en « vous ».
 *
 * Décision de Gaëlle du 19/12/2026 (ADR-0046, question 6) : « vous » pour les
 * structures, « tu » pour les artistes, y compris sur cette page.
 *
 * ── Ce qui ne révèle rien sur les comptes (anti-énumération, ADR-0043) ──────
 * Le pronom vient UNIQUEMENT de ce que la personne a fait dans ce navigateur
 * (son inscription). On ne cherche JAMAIS le compte d'une adresse saisie pour
 * choisir le pronom : la page et ses messages trahiraient alors le type de
 * compte d'une adresse quelconque. Quand rien n'est connu (autre appareil,
 * session expirée, adresse saisie qui n'est pas celle de l'inscription, lien
 * expiré ouvert ailleurs), la page prend une formulation neutre (voice() null).
 *
 * Même style que SignupProfileSessionService : toute la connaissance de ces clés
 * reste dans ce service.
 */
final class PendingVerificationSessionService
{
    /** Adresse en attente de confirmation (nom de clé repris d'avant ce service). */
    public const string EMAIL_KEY = 'pending_verification_email';

    /** Choix fait à l'inscription dans ce navigateur : valeur de SignupProfileType. */
    public const string PROFILE_KEY = 'bazaart_pending_verification_profile';

    /** Valeurs renvoyées par voice() : « vous » (structure) ou « tu » (artiste). */
    public const string VOICE_VOUS = 'vous';
    public const string VOICE_TU   = 'tu';

    /**
     * Appelé par AuthController::register() après l'envoi de l'email : retient
     * l'adresse ET le choix (« Structure » donne « vous », « Artiste » donne « tu »).
     * Une nouvelle inscription remplace toujours les deux valeurs.
     */
    public function rememberSignup(SessionInterface $session, string $email, SignupProfileType $profileType): void
    {
        $session->set(self::EMAIL_KEY, $email);
        $session->set(self::PROFILE_KEY, $profileType->value);
    }

    /**
     * Appelé par AuthController::verifyEmail() quand un lien est expiré ou invalide :
     * la page de confirmation proposera un nouveau lien pour cette adresse.
     *
     * Le lien ne prouve rien sur la personne qui l'ouvre (sa signature n'est pas
     * valable) : le choix d'inscription n'est gardé que s'il concerne déjà CETTE
     * adresse dans ce navigateur. Sinon il est effacé, et la page reste neutre.
     */
    public function rememberAddressFromLink(SessionInterface $session, string $email): void
    {
        if ($this->email($session) !== $email) {
            $session->remove(self::PROFILE_KEY);
        }
        $session->set(self::EMAIL_KEY, $email);
    }

    /** Adresse confirmée : plus rien à retenir. */
    public function forget(SessionInterface $session): void
    {
        $session->remove(self::EMAIL_KEY);
        $session->remove(self::PROFILE_KEY);
    }

    /**
     * Adresse en attente de confirmation dans ce navigateur, ou null.
     * Une valeur de session est de type mixed : seule une chaîne non vide compte.
     */
    public function email(SessionInterface $session): ?string
    {
        $email = $session->get(self::EMAIL_KEY);

        return is_string($email) && $email !== '' ? $email : null;
    }

    /**
     * Pronom à employer : VOICE_VOUS, VOICE_TU, ou null (formulation neutre).
     *
     * Il faut une adresse ET un choix d'inscription connus dans ce navigateur. Avec
     * $targetEmail (adresse visée par un renvoi), il faut en plus que ce soit
     * l'adresse de l'inscription : pour toute autre adresse, rien n'est connu.
     */
    public function voice(SessionInterface $session, ?string $targetEmail = null): ?string
    {
        $email = $this->email($session);
        if ($email === null || ($targetEmail !== null && $targetEmail !== $email)) {
            return null;
        }

        return match ($session->get(self::PROFILE_KEY)) {
            SignupProfileType::Organisation->value => self::VOICE_VOUS,
            SignupProfileType::Artist->value       => self::VOICE_TU,
            default                                => null,
        };
    }
}
