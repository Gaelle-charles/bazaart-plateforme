<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Enum\ArticleRubrique;
use PHPUnit\Framework\TestCase;

/**
 * BazaartSpellingTest : le nom s'écrit « Bazaart », jamais « BazaArt » (claude.md, § 4).
 *
 * POURQUOI CE TEST (01/01/2027) :
 *   L'ancienne graphie restait dans une soixantaine de titres d'onglet et dans quelques
 *   textes. Un titre d'onglet se relit rarement : personne ne l'avait vue.
 *
 * POURQUOI LIRE LES FICHIERS au lieu d'ouvrir les pages ?
 *   Ouvrir chaque page demanderait un compte de chaque type et des données. Lire les
 *   fichiers prend moins d'une seconde, et couvre aussi les pages ajoutées plus tard.
 *
 * Les commentaires sont ignorés : ils ne s'affichent pas.
 *
 * SCÉNARIOS :
 *   1. Aucun gabarit n'affiche l'ancienne graphie
 *   2. Aucun texte affiché venu du PHP non plus (libellés, messages, objets d'email)
 *   3. Le titre d'une rubrique, coupé en deux pour l'italique, redonne son libellé
 */
final class BazaartSpellingTest extends TestCase
{
    public function testGabarits_EcriventBazaart(): void
    {
        $found = [];

        foreach ($this->files('templates', 'twig') as $path => $content) {
            // Seule exception : ce bouton est affiché par Google, avec le nom enregistré
            // chez lui. La page Drive le cite tel que l'équipe le verra.
            $content = str_replace('<em>Accéder à BazaArt</em>', '', $content);

            // Commentaires Twig, HTML et CSS. Le (?<!\w) évite de prendre « image/* » (champ
            // d'envoi d'une image) pour le début d'un commentaire CSS.
            $visible = preg_replace('~\{#.*?#\}|<!--.*?-->|(?<!\w)/\*.*?\*/~s', '', $content);
            $this->assertIsString($visible, sprintf('Commentaires illisibles dans %s.', $path));

            if (str_contains($visible, 'BazaArt')) {
                $found[] = $path;
            }
        }

        $this->assertSame([], $found, 'Ces gabarits écrivent « BazaArt » : écrire « Bazaart ».');
    }

    public function testTextesDuPhp_EcriventBazaart(): void
    {
        // Noms techniques, jamais affichés sur le site : textes des commandes du terminal,
        // nom du robot envoyé aux sites visités, nom déclaré à Google Sheets.
        $technical = '~^src/(Command/|Service/Scraper/|Service/GenericScraper\.php|Service/GoogleSheetsService\.php)~';

        $found = [];

        foreach ($this->files('src', 'php') as $path => $content) {
            if (preg_match($technical, $path) === 1) {
                continue;
            }

            // PHP découpe lui-même son code : on ne regarde que les chaînes de texte, donc ni
            // les commentaires, ni les noms de classes.
            foreach (\PhpToken::tokenize($content) as $token) {
                if ($token->is([T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE])
                    && str_contains($token->text, 'BazaArt')) {
                    $found[] = $path . ':' . $token->line;
                }
            }
        }

        $this->assertSame([], $found, 'Ces textes écrivent « BazaArt » : écrire « Bazaart ».');
    }

    public function testTitreDesRubriques_RedonneLeLibelle(): void
    {
        // Coupé en « Baza » et « Art », le nom échappait à une recherche de « BazaArt ».
        foreach (ArticleRubrique::cases() as $rubrique) {
            $this->assertSame($rubrique->label(), implode('', $rubrique->titleParts()));
        }
    }

    /**
     * Fichiers d'un dossier d'app/, sous-dossiers compris.
     *
     * @return iterable<string, string> chemin depuis app/ => contenu
     */
    private function files(string $directory, string $extension): iterable
    {
        $root  = \dirname(__DIR__, 2);
        $files = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($root . '/' . $directory, \FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->getExtension() === $extension) {
                yield substr($file->getPathname(), \strlen($root) + 1) => (string) file_get_contents($file->getPathname());
            }
        }
    }
}
