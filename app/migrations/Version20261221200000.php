<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * RGPD : comptes inactifs depuis 3 ans (ADR-0042, décision de Gaëlle du 21/12/2026).
 *   - users.last_login_at : date de la dernière connexion, mise à jour à chaque
 *     connexion (RecordLastLoginListener) ;
 *   - users.inactivity_warning_sent_at : date de l'e-mail qui prévient
 *     l'effacement du compte, remise à vide quand la personne se reconnecte.
 *
 * Comptes existants : on ne connaît pas leur dernière connexion. L'horloge
 * démarre donc à la mise en ligne (NOW()) : aucun compte existant ne peut être
 * compté comme inactif avant 3 ans, même si la personne s'est connectée hier.
 * Les comptes déjà supprimés restent à NULL : ils ne sont pas concernés.
 *
 * Migration NON DESTRUCTIVE : deux colonnes facultatives.
 */
final class Version20261221200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'RGPD : date de dernière connexion et e-mail des comptes inactifs';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD last_login_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE users ADD inactivity_warning_sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('UPDATE users SET last_login_at = NOW() WHERE anonymized_at IS NULL');
    }

    public function down(Schema $schema): void
    {
        // Retour arrière : les dates de dernière connexion sont perdues.
        $this->addSql('ALTER TABLE users DROP last_login_at');
        $this->addSql('ALTER TABLE users DROP inactivity_warning_sent_at');
    }
}
