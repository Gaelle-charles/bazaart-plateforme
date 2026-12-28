<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Profil d'une structure validée : mise à jour, logo contrôlé, effacement RGPD (ADR-0046).
 *
 * Trois opérations :
 *   - saveProfile()       : modification du profil depuis /profile/organization/edit ;
 *   - anonymizeProfile()  : effacement en place des données, pour AccountErasureService
 *                           (suppression du compte, RgpdService::anonymizeUser()) ;
 *   - deleteLogoFile()    : effacement d'un logo sur le disque, toujours APRÈS le flush.
 *
 * Le profil lui-même est créé par la demande de compte structure
 * (StructureService::applyAsStructure()), jamais ici.
 *
 * Pourquoi contrôler le logo ? nginx sert public/uploads tel quel, sans en-tête
 * « nosniff » : un fichier HTML enregistré comme logo serait servi comme une page
 * du domaine de la plateforme (XSS stocké). Le type est donc lu dans le CONTENU du
 * fichier, et l'extension écrite sur le disque est choisie par le serveur. Même
 * méthode que ForumImageService (type lu par finfo, taille contrôlée côté serveur).
 */
class OrganizationProfileService
{
    /** Dossier des logos, relatif à public/ (adresse /uploads/logos/…). */
    private const string LOGO_DIR = 'uploads/logos';

    /** Taille maximale d'un logo : 5 Mo, comme les images du forum et l'avatar. */
    private const int LOGO_MAX_SIZE_BYTES = 5 * 1024 * 1024;

    /**
     * Types acceptés pour un logo, et l'extension écrite sur le disque pour chacun.
     * Le type est lu dans le CONTENU du fichier (finfo, via getMimeType()), jamais dans
     * son nom ni dans l'en-tête envoyé par le navigateur. Pas de SVG : un SVG peut
     * contenir du script, et nginx sert /uploads tel quel. Pas de GIF non plus : un
     * logo n'a pas besoin d'animation.
     *
     * @var array<string, string> type MIME => extension
     */
    private const array LOGO_EXTENSIONS = [
        'image/jpeg' => 'jpg',
        'image/png'  => 'png',
        'image/webp' => 'webp',
    ];

    /**
     * $projectDir : racine du projet Symfony (services.yaml), pour écrire dans public/.
     *
     * OrganizationProfileRepository n'est plus injecté (ADR-0046) : il ne servait qu'à
     * retrouver ou créer le profil dans saveProfile(), qui lit désormais le profil du
     * compte et n'en crée plus.
     */
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly string $projectDir,
    ) {}

    /**
     * Met à jour le profil d'une structure validée (/profile/organization/edit, ADR-0046).
     *
     * Les champs sont déjà validés par StructureApplicationData::validate() (appelé par
     * le contrôleur, sans case de conversion) ; le logo est contrôlé ici. Ne crée jamais
     * de profil : c'est le rôle de la demande de compte structure
     * (StructureService::applyAsStructure()).
     *
     * Ordre des opérations :
     *   1. contrôle du logo AVANT toute modification : un logo refusé ne change rien
     *      (ni champ, ni fichier sur le disque, ni flush) ;
     *   2. recopie des champs saisis (StructureApplicationData::applyTo(), la même
     *      méthode que pour la demande de compte structure) ;
     *   3. enregistrement du nouveau logo sous un nom choisi par le serveur ;
     *   4. un seul flush() ; s'il échoue, le nouveau logo est effacé du disque (aucune
     *      ligne ne le référence) et l'erreur remonte ;
     *   5. effacement de l'ancien logo, APRÈS le flush.
     *
     * @return list<string> messages d'erreur, vide si le profil est enregistré
     *
     * @throws \LogicException si le compte n'a pas de profil d'organisation
     */
    public function saveProfile(User $user, StructureApplicationData $data, ?UploadedFile $logoFile): array
    {
        // Erreur de programmation, pas de saisie : le contrôleur n'ouvre cette page
        // qu'aux comptes qui ont un profil.
        $profile = $user->getOrganizationProfile()
            ?? throw new \LogicException('saveProfile() exige un profil d\'organisation existant.');

        // ── 1. Contrôle du logo, avant de toucher au profil ──────────────────
        $extension = null;
        if ($logoFile !== null) {
            $extension = $this->checkLogo($logoFile);
            if ($extension === null) {
                return ['Le logo doit être une image JPEG, PNG ou WebP de 5 Mo au plus.'];
            }
        }

        // ── 2. Champs saisis (nom, type, email de contact, SIRET, description, ──
        //       site web, localisation). setSiret() retire déjà espaces et tirets.
        $data->applyTo($profile);

        // ── 3. Nouveau logo (son extension a été fixée par checkLogo()) ──────
        $oldLogo = null;
        $newLogo = null;
        if ($logoFile !== null) {
            $oldLogo = $profile->getLogoPath();
            // Nom choisi par le serveur : ni le nom ni l'extension du fichier envoyé ne
            // servent. uniqid() évite les collisions entre deux envois.
            // move() crée le dossier s'il n'existe pas encore.
            $filename = uniqid('logo_') . '.' . $extension;
            $logoFile->move($this->projectDir . '/public/' . self::LOGO_DIR, $filename);
            $newLogo = self::LOGO_DIR . '/' . $filename;
            $profile->setLogoPath($newLogo);
        }

        // ── 4. Un seul flush (le profil est déjà suivi par Doctrine) ─────────
        try {
            $this->em->flush();
        } catch (\Throwable $e) {
            // L'enregistrement a échoué (base indisponible, valeur refusée…) : aucune
            // ligne ne référence le nouveau logo, déjà déplacé dans uploads/logos.
            // Sans ce nettoyage, il resterait sur le disque, servi publiquement et
            // rattaché à aucun profil. L'ancien logo, lui, n'a pas été touché.
            // L'erreur remonte ensuite telle quelle à l'appelant.
            $this->deleteLogoFile($newLogo);

            throw $e;
        }

        // ── 5. L'ancien logo est effacé APRÈS le flush : si l'enregistrement ──
        //       échoue, le profil en base pointe encore vers un fichier qui existe.
        $this->deleteLogoFile($oldLogo);

        return [];
    }

    /**
     * Efface EN PLACE les données d'un profil d'organisation (RGPD, droit à l'effacement).
     * Appelé par AccountErasureService::erasePersonalData(), dans la transaction de
     * RgpdService::anonymizeUser(), qui fait le flush. Cette méthode ne fait ni persist,
     * ni remove, ni flush. AccountErasureService::remainingPersonalData() reprend ces
     * règles : ce qui est ajouté ici doit l'être là aussi.
     *
     * Ne JAMAIS supprimer l'entité ni appeler User::setOrganizationProfile(null) :
     * OrganizationProfile::$user est en cascade remove et User::$organizationProfile en
     * orphanRemoval. L'une ou l'autre supprimerait la ligne users, que l'anonymisation
     * doit garder (intégrité des posts, ressources et messages).
     *
     * Les offres déjà publiées restent liées au profil et affichent « Compte supprimé »
     * (User::DELETED_ACCOUNT_NAME, le nom de tout compte supprimé : ADR-0041).
     * Le type de structure, le statut partenaire et les dates de validation sont gardés :
     * ils n'identifient personne et datent les offres.
     *
     * @return string|null chemin du logo à effacer du disque APRÈS la transaction
     *                     (AccountErasureService::deleteFiles()), ou null si le profil
     *                     n'avait pas de logo
     */
    public function anonymizeProfile(OrganizationProfile $profile): ?string
    {
        $logoPath = $profile->getLogoPath();

        $profile->setName(User::DELETED_ACCOUNT_NAME);
        $profile->setSiret(null);
        $profile->setDescription(null);
        $profile->setWebsiteUrl(null);
        $profile->setContactEmail(null);
        $profile->setLocation(null);
        // Le fichier n'est pas effacé ici : la transaction n'est pas encore faite.
        $profile->setLogoPath(null);

        // Une demande non validée sort de la liste admin : plus personne ne recevrait la
        // décision (les requêtes d'OrganizationProfileRepository écartent aussi les
        // comptes anonymisés). Une structure validée garde ses dates : elles datent ses
        // offres.
        if (!$profile->isStructurePartner()) {
            $profile->setStructureApplicationAt(null);
            $profile->setStructureRejectedAt(null);
        }

        return $logoPath;
    }

    /**
     * Supprime le fichier d'un logo du disque s'il existe. Sans effet pour null.
     *
     * Toujours appelée APRÈS le flush : si la transaction échoue, le profil en base
     * pointe encore vers un fichier présent. (À la suppression d'un compte, le logo
     * renvoyé par anonymizeProfile() est effacé par AccountErasureService::deleteFiles(),
     * qui vérifie en plus que le chemin reste dans le dossier des logos.)
     *
     * @param string|null $logoPath chemin relatif à public/ (ex. « uploads/logos/logo_….png »)
     */
    public function deleteLogoFile(?string $logoPath): void
    {
        if ($logoPath === null) {
            return;
        }

        $fullPath = $this->projectDir . '/public/' . $logoPath;
        if (file_exists($fullPath)) {
            unlink($fullPath);
        }
    }

    /**
     * Extension à écrire pour un logo acceptable, ou null s'il est refusé (envoi raté,
     * trop lourd, type hors liste, ou contenu qui n'est pas une image lisible).
     */
    private function checkLogo(UploadedFile $logoFile): ?string
    {
        // isValid() : l'envoi s'est bien passé (pas de fichier tronqué ni de dépassement
        // de la limite de PHP). getSize() est la taille réelle du fichier reçu, pas
        // celle annoncée par le navigateur.
        if (!$logoFile->isValid() || $logoFile->getSize() > self::LOGO_MAX_SIZE_BYTES) {
            return null;
        }

        // Type lu dans le contenu (finfo) : un fichier HTML nommé « logo.png » est
        // text/html, un SVG est image/svg+xml ; ni l'un ni l'autre n'est dans la liste.
        $mimeType = $logoFile->getMimeType();
        $extension = $mimeType !== null ? (self::LOGO_EXTENSIONS[$mimeType] ?? null) : null;
        if ($extension === null) {
            return null;
        }

        // Deuxième contrôle : le fichier doit se lire comme une image (dimensions).
        // Le @ évite un avertissement PHP sur un fichier illisible : le résultat false
        // suffit. Le type a déjà été vérifié, donc ce cas est rare.
        return @getimagesize($logoFile->getPathname()) !== false ? $extension : null;
    }
}
