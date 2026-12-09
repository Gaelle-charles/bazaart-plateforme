<?php

declare(strict_types=1);

namespace App\Asset;

use Symfony\Component\Asset\VersionStrategy\VersionStrategyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Versionne chaque fichier statique (CSS, JS, image…) avec sa date de modification.
 *
 * Pourquoi : Nginx sert nos fichiers statiques avec un cache navigateur long
 * (30 jours, « immutable »). Tant que l'adresse du fichier ne change pas, le
 * navigateur garde donc SON ancienne copie, même après un déploiement.
 * Avant, on changeait l'adresse en incrémentant à la main `assets.version` :
 * un oubli suffisait pour que les personnes déjà venues sur le site voient les
 * nouvelles pages avec les anciens CSS (encarts sans couleur sur l'accueil).
 *
 * Ici, plus rien à incrémenter : `asset('css/bazaart-kit.css')` produit
 * `/css/bazaart-kit.css?v=1765230990`, où le nombre est la date de dernière
 * modification du fichier sur le serveur. Fichier modifié = nouvelle adresse =
 * le navigateur le retélécharge. Fichier inchangé = adresse identique = le
 * cache continue de servir (le site reste rapide).
 */
final class FileMtimeVersionStrategy implements VersionStrategyInterface
{
    /**
     * Petit cache en mémoire : une page appelle asset() plusieurs fois pour le
     * même fichier, inutile d'interroger le disque à chaque fois.
     *
     * @var array<string, string>
     */
    private array $versions = [];

    public function __construct(
        // Dossier public/ du projet : c'est là que vivent les fichiers servis par Nginx.
        #[Autowire('%kernel.project_dir%/public')]
        private readonly string $publicDir,
    ) {
    }

    public function getVersion(string $path): string
    {
        // On retire une éventuelle query string ou ancre pour retrouver le fichier.
        $file = ltrim((string) preg_replace('/[?#].*$/', '', $path), '/');

        if (isset($this->versions[$file])) {
            return $this->versions[$file];
        }

        $mtime = @filemtime($this->publicDir.'/'.$file);

        // Fichier introuvable (faute de frappe, fichier généré ailleurs) :
        // pas de version, on laisse l'adresse telle quelle plutôt que de planter.
        return $this->versions[$file] = false === $mtime ? '' : (string) $mtime;
    }

    public function applyVersion(string $path): string
    {
        $version = $this->getVersion($path);

        if ('' === $version) {
            return $path;
        }

        // Si l'adresse porte déjà des paramètres, on ajoute le nôtre à la suite.
        return $path.(str_contains($path, '?') ? '&' : '?').'v='.$version;
    }
}
