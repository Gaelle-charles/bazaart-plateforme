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
 * Une adresse qui ne diffère de celle de l'inscription que par les majuscules
 * est la même adresse (ADR-0045) : elle garde le pronom.
 *
 * ── D'où vient l'adresse affichée ──────────────────────────────────────────
 * De deux endroits seulement, qui ne montrent jamais l'adresse d'un autre membre :
 * l'inscription faite dans ce navigateur (rememberSignup(), adresse que la personne
 * vient de taper) et un VRAI lien expiré, reçu à cette adresse
 * (rememberAddressFromLink()). Un lien trafiqué n'écrit rien ici (ADR-0043,
 * complément du 28/12/2026).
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
     * Appelé par AuthController::verifyEmail() pour un VRAI lien expiré seulement
     * (EmailVerificationService::isGenuineExpiredLink() : signé par la plateforme,
     * pour l'adresse actuelle du compte) : la page de confirmation affichera cette
     * adresse et proposera un nouveau lien.
     *
     * Jamais pour un lien trafiqué : n'importe qui peut en fabriquer un pour
     * n'importe quel compte, et la page montrerait alors l'adresse de ce compte
     * (faille corrigée le 28/12/2026, ADR-0043).
     *
     * Même vrai, un lien expiré ne prouve plus qui l'ouvre : le choix d'inscription
     * n'est gardé que s'il concerne déjà CETTE adresse dans ce navigateur (à la casse
     * près, voir isSameAddress()). Sinon il est effacé, et la page reste neutre.
     */
    public function rememberAddressFromLink(SessionInterface $session, string $email): void
    {
        $known = $this->email($session);
        if ($known === null || !self::isSameAddress($known, $email)) {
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
     * l'adresse de l'inscription, à la casse près (isSameAddress()) : pour toute
     * autre adresse, rien n'est connu.
     */
    public function voice(SessionInterface $session, ?string $targetEmail = null): ?string
    {
        $email = $this->email($session);
        if ($email === null || ($targetEmail !== null && !self::isSameAddress($targetEmail, $email))) {
            return null;
        }

        return match ($session->get(self::PROFILE_KEY)) {
            SignupProfileType::Organisation->value => self::VOICE_VOUS,
            SignupProfileType::Artist->value       => self::VOICE_TU,
            default                                => null,
        };
    }

    /**
     * Deux adresses qui ne diffèrent que par les majuscules sont la même adresse
     * (ADR-0045) : « Alice@Exemple.fr » retrouve le compte inscrit en
     * « alice@exemple.fr », et le renvoi part vers la même boîte. Le pronom suit
     * donc la même règle : retaper son adresse avec d'autres majuscules garde le
     * « vous » ou le « tu » de l'inscription. Rien n'est révélé sur les comptes :
     * la comparaison se fait avec l'adresse gardée en session par ce navigateur,
     * jamais avec la base.
     *
     * mb_strtolower(), comme la clé de la limite de renvois (AuthController).
     */
    private static function isSameAddress(string $a, string $b): bool
    {
        return mb_strtolower($a) === mb_strtolower($b);
    }
}
