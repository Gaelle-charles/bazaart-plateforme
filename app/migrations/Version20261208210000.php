<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Média : filtres par discipline et par artiste.
 *   - articles.discipline_id      : discipline artistique dont parle l'article ;
 *   - articles.featured_artist_id : profil artiste à qui l'article est consacré
 *     (portrait, interview), différent de l'auteur·e de l'article.
 *
 * Migration NON DESTRUCTIVE : deux colonnes facultatives. ON DELETE SET NULL :
 * supprimer une discipline ou un profil artiste ne supprime jamais un article.
 * (Le filtre par date utilise published_at, déjà présent : rien à ajouter.)
 */
final class Version20261208210000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Média : discipline et artiste présenté sur les articles';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE articles ADD discipline_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE articles ADD featured_artist_id INT DEFAULT NULL');
        $this->addSql('ALTER TABLE articles ADD CONSTRAINT FK_BFDD3168A5522701 FOREIGN KEY (discipline_id) REFERENCES disciplines (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE articles ADD CONSTRAINT FK_BFDD3168EFF78C15 FOREIGN KEY (featured_artist_id) REFERENCES artist_profiles (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('CREATE INDEX IDX_BFDD3168A5522701 ON articles (discipline_id)');
        $this->addSql('CREATE INDEX IDX_BFDD3168EFF78C15 ON articles (featured_artist_id)');
    }

    public function down(Schema $schema): void
    {
        // ⚠️ Retour arrière : les disciplines et artistes rattachés aux articles sont perdus.
        $this->addSql('ALTER TABLE articles DROP CONSTRAINT FK_BFDD3168A5522701');
        $this->addSql('ALTER TABLE articles DROP CONSTRAINT FK_BFDD3168EFF78C15');
        $this->addSql('DROP INDEX IDX_BFDD3168A5522701');
        $this->addSql('DROP INDEX IDX_BFDD3168EFF78C15');
        $this->addSql('ALTER TABLE articles DROP discipline_id');
        $this->addSql('ALTER TABLE articles DROP featured_artist_id');
    }
}
