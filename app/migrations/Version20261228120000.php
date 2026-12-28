<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Versements aux créateurs : jour du dernier versement (ADR-0044, décision de
 * Gaëlle du 28/12/2026).
 *   - creator_payout_profiles.last_payout_at : jour du dernier virement, noté par
 *     l'équipe avec le bouton « Noter le versement » de /admin/versements. Sans
 *     nouveau versement, la tâche de nuit efface le dossier 6 mois après
 *     (CreatorPayoutRetentionService).
 *
 * Dossiers existants : le site ne connaît pas leurs versements passés. La colonne
 * reste vide, et un dossier sans versement noté n'est jamais effacé par la tâche
 * de nuit : rien ne part tant que l'équipe n'a pas noté de versement.
 *
 * Migration NON DESTRUCTIVE : une colonne facultative.
 */
final class Version20261228120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Versements créateurs : jour du dernier versement, pour effacer le dossier 6 mois après';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE creator_payout_profiles ADD last_payout_at DATE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        // Retour arrière : les jours de versement notés sont perdus.
        $this->addSql('ALTER TABLE creator_payout_profiles DROP last_payout_at');
    }
}
