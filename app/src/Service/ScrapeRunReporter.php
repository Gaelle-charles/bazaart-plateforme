<?php

declare(strict_types=1);

namespace App\Service;

/**
 * Carnet de bord d'un passage de scraping : il retient POURQUOI une source n'a rien donné.
 *
 * Problème résolu : les scrapers ne lèvent jamais d'exception. Quand une page est
 * injoignable, que la clé de l'IA manque ou que la réponse de l'IA est illisible,
 * ils renvoient simplement une liste vide. La commande voyait donc « 0 opportunité »
 * et notait « Succès » : une source en panne ressemblait à une source sans appel
 * en cours, et personne ne pouvait le savoir depuis l'admin.
 *
 * Plutôt que de changer la signature de tous les scrapers (ils renvoient tous une
 * liste d'opportunités), chacun note ici la raison de son échec ; la commande lit
 * ce carnet après chaque source et enregistre une vraie erreur.
 *
 * Deux sortes d'échec :
 *   - échec de LA SOURCE (page introuvable, site qui bloque…) : il compte dans les
 *     échecs consécutifs et peut mener à la désactivation automatique ;
 *   - échec GLOBAL (clé de l'IA absente, service d'IA en panne…) : la source n'y est
 *     pour rien, on l'affiche sans la pénaliser.
 *
 * Le service est partagé (une seule instance) : la commande appelle reset() avant
 * chaque source.
 */
final class ScrapeRunReporter
{
    private ?string $reason = null;
    private bool $global = false;

    /** À appeler avant de traiter une nouvelle source. */
    public function reset(): void
    {
        $this->reason = null;
        $this->global = false;
    }

    /**
     * Note la raison d'un échec.
     *
     * @param string $reason Phrase lisible par un admin (affichée dans /admin/scraping-sources)
     * @param bool   $global true si la cause ne vient pas de la source (clé IA, service IA)
     */
    public function fail(string $reason, bool $global = false): void
    {
        // On garde la PREMIÈRE raison : c'est la cause, les suivantes n'en sont
        // souvent que les conséquences.
        if (null === $this->reason) {
            $this->reason = $reason;
            $this->global = $global;
        }
    }

    public function getReason(): ?string
    {
        return $this->reason;
    }

    public function isGlobal(): bool
    {
        return $this->global;
    }
}
