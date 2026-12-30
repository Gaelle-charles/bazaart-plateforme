<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Enum\SignupProfileType;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * Garde en session ce que la confirmation de l'adresse doit savoir sur la personne
 * qui utilise CE navigateur :
 *   - l'adresse en attente de confirmation (affichée par la page « Vérifiez votre
 *     boîte mail », /verifier-email/confirmation, et reprise par le bouton
 *     « Renvoyer l'email de confirmation ») ;
 *   - le choix fait à l'inscription DANS CE NAVIGATEUR (« Artiste » ou
 *     « Structure »), pour écrire la page et ses messages en « tu » ou en « vous » ;
 *   - le compte créé par cette inscription : le lien de confirmation ne connecte
 *     directement que ce navigateur-là (voir plus bas, décision de Gaëlle du
 *     29/12/2026, ADR-0043).
 *
 * Décision de Gaëlle du 19/12/2026 (ADR-0046, question 6) : « vous » pour les
 * structures, « tu » pour les artistes, y compris sur cette page.
 *
 * ── Le navigateur de l'inscription (29/12/2026, ADR-0043) ──────────────────
 * Le lien de confirmation prouve l'accès à la boîte mail, pas le choix du mot de
 * passe. Or n'importe qui peut s'inscrire avec l'adresse d'une autre personne et un
 * mot de passe de son choix. Avant cette date, le lien connectait toujours la
 * personne qui l'ouvrait : la vraie propriétaire de l'adresse se retrouvait dans un
 * compte qui gardait le mot de passe du créateur, et celui-ci pouvait y entrer à son
 * tour pour lire ce qu'elle y mettait.
 *
 * rememberSignup() retient donc aussi l'identifiant du compte que CE navigateur
 * vient de créer : le mot de passe a été choisi par la personne qui l'utilise.
 * isSignupBrowserFor() relit cette marque au clic sur le lien. Ailleurs (autre
 * appareil, autre navigateur, ou session expirée depuis l'inscription), le lien
 * demande le mot de passe (AuthController::verifyEmail()).
 * La session est gardée sur le serveur, le navigateur n'en a que le numéro (cookie
 * de session) : personne ne peut y écrire l'identifiant d'un autre compte.
 * Un vrai lien expiré (rememberAddressFromLink()) ne pose jamais cette marque : il
 * prouve l'accès à la boîte, pas le choix du mot de passe.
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

    /**
     * Compte créé par l'inscription faite dans ce navigateur : son identifiant
     * (entier). Seul ce compte est connecté directement par son lien de
     * confirmation dans ce navigateur (isSignupBrowserFor()).
     */
    public const string SIGNUP_ACCOUNT_KEY = 'bazaart_pending_verification_signup_account';

    /** Valeurs renvoyées par voice() : « vous » (structure) ou « tu » (artiste). */
    public const string VOICE_VOUS = 'vous';
    public const string VOICE_TU   = 'tu';

    /**
     * Appelé par AuthController::register() après l'envoi de l'email : retient
     * l'adresse du compte, le choix (« Structure » donne « vous », « Artiste » donne
     * « tu ») et l'identifiant du compte créé dans ce navigateur.
     * Une nouvelle inscription remplace toujours les trois valeurs : seul le dernier
     * compte créé ici est reconnu au clic sur son lien.
     *
     * @param User $user le compte que l'inscription vient d'enregistrer (avec son identifiant)
     */
    public function rememberSignup(SessionInterface $session, User $user, SignupProfileType $profileType): void
    {
        $session->set(self::EMAIL_KEY, $user->getEmail());
        $session->set(self::PROFILE_KEY, $profileType->value);

        // L'identifiant n'existe qu'une fois le compte enregistré en base
        // (AuthService::register() fait le flush avant de le rendre). Par prudence,
        // un compte sans identifiant ne marque rien, et efface l'ancienne marque :
        // elle désignerait le compte d'une inscription précédente.
        $accountId = $user->getId();
        if ($accountId === null) {
            $session->remove(self::SIGNUP_ACCOUNT_KEY);

            return;
        }

        $session->set(self::SIGNUP_ACCOUNT_KEY, $accountId);
    }

    /**
     * Ce navigateur est-il celui qui a créé ce compte, par l'inscription retenue dans
     * sa session ? C'est la question que pose AuthController::verifyEmail() au clic
     * sur un lien de confirmation valable :
     *   - oui : la personne qui ouvre le lien est celle qui a choisi le mot de passe,
     *     elle est connectée directement, comme avant ;
     *   - non : le lien prouve seulement l'accès à la boîte mail, le mot de passe
     *     est demandé (voir le docblock de la classe).
     *
     * Comparaison stricte (===) : la marque est un entier, écrit par
     * rememberSignup() seulement. Une autre valeur (chaîne, tableau…) ne vaut rien.
     */
    public function isSignupBrowserFor(SessionInterface $session, User $user): bool
    {
        $accountId = $user->getId();

        return $accountId !== null && $session->get(self::SIGNUP_ACCOUNT_KEY) === $accountId;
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
     *
     * La marque du compte créé ici (SIGNUP_ACCOUNT_KEY) n'est jamais posée par un
     * lien : seule une inscription faite dans ce navigateur la pose. Elle n'est pas
     * effacée non plus : elle continue de désigner le compte créé ici, quelle que
     * soit l'adresse affichée par la page.
     */
    public function rememberAddressFromLink(SessionInterface $session, string $email): void
    {
        $known = $this->email($session);
        if ($known === null || !self::isSameAddress($known, $email)) {
            $session->remove(self::PROFILE_KEY);
        }
        $session->set(self::EMAIL_KEY, $email);
    }

    /** Adresse confirmée : plus rien à retenir, pas même le compte créé ici. */
    public function forget(SessionInterface $session): void
    {
        $session->remove(self::EMAIL_KEY);
        $session->remove(self::PROFILE_KEY);
        $session->remove(self::SIGNUP_ACCOUNT_KEY);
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
