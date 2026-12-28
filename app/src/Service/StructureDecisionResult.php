<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Résultat d'une décision de l'équipe sur une demande de compte structure
 * (validation ou refus, ADR-0044, D4 et D5). Le contrôleur admin en tire son message flash.
 *
 * Objet valeur sur le modèle de PromotionResult : classe final readonly, propriétés
 * publiques en lecture seule. On le fabrique uniquement par les deux méthodes statiques,
 * pour qu'un résultat soit toujours cohérent :
 *   - refused() : la décision n'a PAS été appliquée (demande déjà traitée, compte
 *     supprimé…). Rien n'a été enregistré et aucun email n'est parti ;
 *   - done()    : la décision est enregistrée (flush fait). L'email a pu échouer :
 *     $emailSent le dit, et l'admin doit alors prévenir la structure lui-même.
 *
 * Exemple dans un contrôleur :
 *   $result = $structureService->activateStructure($orgProfile, $admin);
 *   if ($result->error !== null) { flash 'error' avec $result->error }
 *   elseif ($result->emailSent) { flash 'success' } else { flash 'warning' }
 */
final readonly class StructureDecisionResult
{
    private function __construct(
        /** Message d'erreur si la décision n'a pas été appliquée, sinon null. */
        public ?string $error,
        /** Vrai si l'email de décision est parti (toujours faux quand $error est renseigné). */
        public bool $emailSent,
        /**
         * Validation : vrai si CETTE validation a retiré ROLE_ARTIST (jamais pour un admin).
         * Refus : vrai si le compte a ROLE_ARTIST stocké.
         */
        public bool $wasArtist,
    ) {}

    /**
     * La décision est refusée par le service : rien n'a changé en base, aucun email.
     *
     * @param string $error message affiché tel quel à l'admin (« Cette demande a déjà été traitée. »…)
     */
    public static function refused(string $error): self
    {
        return new self($error, false, false);
    }

    /**
     * La décision est enregistrée.
     *
     * @param bool $emailSent vrai si l'email de décision est parti
     * @param bool $wasArtist voir la propriété $wasArtist (sens différent pour une validation et un refus)
     */
    public static function done(bool $emailSent, bool $wasArtist): self
    {
        return new self(null, $emailSent, $wasArtist);
    }
}
