<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Média : rubrique d'un article (Ta dose, Portraits, Agenda, Parole,
 * Écran & son, Collabs, BazaArt — cf. App\Enum\ArticleRubrique).
 *
 * Migration NON DESTRUCTIVE : une colonne facultative ajoutée. Les articles
 * existants gardent rubrique = NULL et restent visibles dans l'index général.
 */
final class Version20261208200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Média : rubrique des articles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE articles ADD rubrique VARCHAR(20) DEFAULT NULL');
        // Index : la page d'une rubrique filtre sur cette colonne.
        $this->addSql('CREATE INDEX idx_articles_rubrique ON articles (rubrique)');
    }

    public function down(Schema $schema): void
    {
        // ⚠️ Retour arrière : les rubriques saisies sont perdues.
        $this->addSql('DROP INDEX idx_articles_rubrique');
        $this->addSql('ALTER TABLE articles DROP rubrique');
    }
}
