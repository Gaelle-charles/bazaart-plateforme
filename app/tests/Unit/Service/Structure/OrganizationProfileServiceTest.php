<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Enum\StructureType;
use App\Service\OrganizationProfileService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * OrganizationProfileService (ADR-0044) : modification du profil d'une structure
 * validée, contrôle du logo et effacement RGPD.
 *
 * Le logo est testé sur un VRAI dossier temporaire (sys_get_temp_dir()), qui joue le
 * rôle de la racine du projet : <dossier>/public/uploads/logos. Il est supprimé en
 * tearDown(). Les fichiers « envoyés » sont des UploadedFile en mode test
 * (dernier argument true) : move() fait alors un simple rename(), sans
 * is_uploaded_file().
 *
 * Les images de test sont de vraies images de 1 × 1 pixel, écrites en base64 pour ne
 * pas dépendre de l'extension GD (absente de l'image Docker de production).
 *
 * L'EntityManager est un mock : chaque test pose une attente sur flush() (ou vérifie
 * qu'il n'est jamais appelé), pour prouver qu'un logo refusé n'enregistre rien.
 */
class OrganizationProfileServiceTest extends TestCase
{
    /** Message exact d'un logo refusé (section 3.12 de la spécification). */
    private const string LOGO_ERROR = 'Le logo doit être une image JPEG, PNG ou WebP de 5 Mo au plus.';

    /** PNG valide de 1 × 1 pixel (90 octets). */
    private const string PNG_1X1 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAIAAACQd1PeAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADElEQVQI12M4IScHAAK2AQXlhWr1AAAAAElFTkSuQmCC';

    /** JPEG valide de 1 × 1 pixel. */
    private const string JPEG_1X1 = '/9j/4AAQSkZJRgABAQEAYABgAAD//gA7Q1JFQVRPUjogZ2QtanBlZyB2MS4wICh1c2luZyBJSkcgSlBFRyB2ODApLCBxdWFsaXR5ID0gNTAK/9sAQwAQCwwODAoQDg0OEhEQExgoGhgWFhgxIyUdKDozPTw5Mzg3QEhcTkBEV0U3OFBtUVdfYmdoZz5NcXlwZHhcZWdj/9sAQwEREhIYFRgvGhovY0I4QmNjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2NjY2Nj/8AAEQgAAQABAwEiAAIRAQMRAf/EAB8AAAEFAQEBAQEBAAAAAAAAAAABAgMEBQYHCAkKC//EALUQAAIBAwMCBAMFBQQEAAABfQECAwAEEQUSITFBBhNRYQcicRQygZGhCCNCscEVUtHwJDNicoIJChYXGBkaJSYnKCkqNDU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6g4SFhoeIiYqSk5SVlpeYmZqio6Slpqeoqaqys7S1tre4ubrCw8TFxsfIycrS09TV1tfY2drh4uPk5ebn6Onq8fLz9PX29/j5+v/EAB8BAAMBAQEBAQEBAQEAAAAAAAABAgMEBQYHCAkKC//EALURAAIBAgQEAwQHBQQEAAECdwABAgMRBAUhMQYSQVEHYXETIjKBCBRCkaGxwQkjM1LwFWJy0QoWJDThJfEXGBkaJicoKSo1Njc4OTpDREVGR0hJSlNUVVZXWFlaY2RlZmdoaWpzdHV2d3h5eoKDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uLj5OXm5+jp6vLz9PX29/j5+v/aAAwDAQACEQMRAD8Ax6KKK4T6g//Z';

    /** WebP valide de 1 × 1 pixel (62 octets). */
    private const string WEBP_1X1 = 'UklGRjYAAABXRUJQVlA4ICoAAACQAQCdASoBAAEAAsBMJaACdLoAA5gA/u2QP4hd7G2//PTP62/j/xkAAAA=';

    /** GIF valide de 1 × 1 pixel : une vraie image, mais hors de la liste des types acceptés. */
    private const string GIF_1X1 = 'R0lGODdhAQABAIAAAMweHAAAACwAAAAAAQABAAACAkQBADs=';

    private EntityManagerInterface&MockObject $em;

    /** Faux kernel.project_dir : dossier temporaire propre à chaque test. */
    private string $projectDir;

    /** Dossier des logos enregistrés : <projectDir>/public/uploads/logos. */
    private string $logoDir;

    /** Dossier des fichiers « envoyés », hors de public/ (comme le /tmp de PHP). */
    private string $uploadDir;

    protected function setUp(): void
    {
        $this->projectDir = sys_get_temp_dir() . '/bazaart-org-profile-test-' . bin2hex(random_bytes(6));
        $this->logoDir    = $this->projectDir . '/public/uploads/logos';
        $this->uploadDir  = $this->projectDir . '/envois';
        mkdir($this->logoDir, 0775, true);
        mkdir($this->uploadDir, 0775, true);

        $this->em = $this->createMock(EntityManagerInterface::class);
    }

    protected function tearDown(): void
    {
        $this->removeDirectory($this->projectDir);
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 1. saveProfile() : logos acceptés
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Le type est lu dans le contenu : un vrai PNG nommé « logo.svg » est accepté et
     * enregistré en .png, sous un nom choisi par le serveur.
     */
    public function testPngNommeSvgEstAccepteEtEnregistreEnPng(): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $upload  = $this->upload(base64_decode(self::PNG_1X1), 'logo.svg');
        $sentPath = $upload->getPathname();
        $this->em->expects(self::once())->method('flush');

        $errors = $this->service()->saveProfile($user, $this->form(), $upload);

        self::assertSame([], $errors);
        $logoPath = $profile->getLogoPath();
        self::assertNotNull($logoPath);
        self::assertMatchesRegularExpression('#^uploads/logos/logo_[0-9a-f]+\.png$#', $logoPath);
        self::assertFileExists($this->projectDir . '/public/' . $logoPath);
        self::assertSame(base64_decode(self::PNG_1X1), file_get_contents($this->projectDir . '/public/' . $logoPath));
        // Le fichier a été déplacé (et non copié), et c'est le seul logo du dossier.
        self::assertFileDoesNotExist($sentPath);
        self::assertSame([basename($logoPath)], $this->logoFiles());
        // Les champs saisis sont recopiés (SIRET nettoyé par setSiret()).
        self::assertSame('Galerie du Lambi', $profile->getName());
        self::assertSame(StructureType::Gallery, $profile->getStructureType());
        self::assertSame('contact@lambi.fr', $profile->getContactEmail());
        self::assertSame('12345678901234', $profile->getSiret());
        self::assertSame('Arts visuels.', $profile->getDescription());
        self::assertSame('https://www.lambi.fr', $profile->getWebsiteUrl());
        self::assertSame('Fort-de-France', $profile->getLocation());
        // La modification ne touche ni au statut partenaire ni aux rôles.
        self::assertTrue($profile->isStructurePartner());
        self::assertSame(['ROLE_STRUCTURE'], $user->getStoredRoles());
    }

    /**
     * JPEG et WebP sont acceptés eux aussi, avec l'extension fixée par le serveur
     * (jamais celle du nom envoyé).
     */
    #[DataProvider('otherAcceptedLogoProvider')]
    public function testJpegEtWebpSontAcceptesAvecLExtensionDuServeur(string $base64, string $clientName, string $expectedExtension): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $this->em->expects(self::once())->method('flush');

        $errors = $this->service()->saveProfile($user, $this->form(), $this->upload(base64_decode($base64), $clientName));

        self::assertSame([], $errors);
        self::assertMatchesRegularExpression(
            '#^uploads/logos/logo_[0-9a-f]+\.' . $expectedExtension . '$#',
            (string) $profile->getLogoPath(),
        );
        self::assertCount(1, $this->logoFiles());
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function otherAcceptedLogoProvider(): iterable
    {
        yield 'JPEG nommé logo.png'  => [self::JPEG_1X1, 'logo.png', 'jpg'];
        yield 'WebP nommé logo.html' => [self::WEBP_1X1, 'logo.html', 'webp'];
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 2. saveProfile() : logos refusés (rien n'est écrit ni enregistré)
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Un logo refusé ne change rien : message exact, aucun fichier écrit dans
     * uploads/logos, aucun flush(), et les champs du profil restent ceux d'avant.
     */
    #[DataProvider('refusedLogoProvider')]
    public function testLogoRefuseNEnregistreRien(string $content, string $clientName, ?int $uploadError): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $this->em->expects(self::never())->method('flush');

        $errors = $this->service()->saveProfile($user, $this->form(), $this->upload($content, $clientName, $uploadError));

        self::assertSame([self::LOGO_ERROR], $errors);
        self::assertSame([], $this->logoFiles(), 'Aucun fichier ne doit être écrit dans uploads/logos.');
        // Le contrôle du logo passe AVANT la recopie des champs.
        self::assertSame('Ancien nom', $profile->getName());
        self::assertSame(StructureType::Association, $profile->getStructureType());
        self::assertSame('ancien@structure.fr', $profile->getContactEmail());
        self::assertNull($profile->getLogoPath());
    }

    /**
     * @return iterable<string, array{string, string, int|null}>
     */
    public static function refusedLogoProvider(): iterable
    {
        // XSS stocké : une page HTML déguisée en image.
        yield 'fichier HTML nommé logo.png' => [
            "<!DOCTYPE html>\n<html><body><script>alert(document.cookie)</script></body></html>\n",
            'logo.png',
            null,
        ];
        // Un SVG est une vraie image, mais il peut contenir du script.
        yield 'SVG' => [
            "<?xml version=\"1.0\"?>\n<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"1\" height=\"1\"><script>alert(1)</script><rect width=\"1\" height=\"1\"/></svg>\n",
            'logo.svg',
            null,
        ];
        yield 'fichier texte nommé logo.jpg' => ["Ceci n'est pas une image.\n", 'logo.jpg', null];
        // Vraie image, mais type hors liste (JPEG, PNG ou WebP seulement).
        yield 'GIF' => [base64_decode(self::GIF_1X1), 'logo.gif', null];
        // finfo y lit la signature PNG, mais getimagesize() ne trouve pas de dimensions :
        // c'est le second contrôle qui refuse ce fichier.
        yield 'PNG tronqué' => [substr(base64_decode(self::PNG_1X1), 0, 16), 'logo.png', null];
        // Envoi raté (fichier trop gros pour PHP) : isValid() est faux.
        yield 'envoi raté' => [base64_decode(self::PNG_1X1), 'logo.png', \UPLOAD_ERR_INI_SIZE];
    }

    /**
     * Plus de 5 Mo : refusé, même si c'est une vraie image PNG (la taille est
     * contrôlée côté serveur, sur le fichier reçu).
     */
    public function testLogoDePlusDe5MoEstRefuse(): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $this->em->expects(self::never())->method('flush');
        // Un PNG valide suivi de zéros : son en-tête se lit toujours comme une image.
        $content = base64_decode(self::PNG_1X1) . str_repeat("\0", 5 * 1024 * 1024);
        self::assertGreaterThan(5 * 1024 * 1024, strlen($content));

        $errors = $this->service()->saveProfile($user, $this->form(), $this->upload($content, 'logo.png'));

        self::assertSame([self::LOGO_ERROR], $errors);
        self::assertSame([], $this->logoFiles());
        self::assertSame('Ancien nom', $profile->getName());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 3. saveProfile() : profil absent, ancien logo
    // ═════════════════════════════════════════════════════════════════════════

    /** saveProfile() ne crée jamais de profil : sans profil, c'est une erreur de programmation. */
    public function testProfilAbsentLeveUneLogicException(): void
    {
        $user = (new User())->setEmail('sans-profil@structure.fr')->setRoles(['ROLE_STRUCTURE']);
        $this->em->expects(self::never())->method('flush');

        $this->expectException(\LogicException::class);

        $this->service()->saveProfile($user, $this->form(), null);
    }

    /**
     * L'ancien logo est effacé du disque seulement APRÈS le flush : au moment du
     * flush, il existe encore.
     */
    public function testAncienLogoEffaceSeulementApresLeFlush(): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $oldFile = $this->existingLogo($profile, 'logo_ancien.png');

        $flushed = false;
        $this->em->expects(self::once())->method('flush')
            ->willReturnCallback(static function () use ($oldFile, &$flushed): void {
                self::assertFileExists($oldFile, 'L\'ancien logo doit encore exister au moment du flush.');
                $flushed = true;
            });

        $errors = $this->service()->saveProfile($user, $this->form(), $this->upload(base64_decode(self::PNG_1X1), 'nouveau.png'));

        self::assertSame([], $errors);
        self::assertTrue($flushed);
        self::assertFileDoesNotExist($oldFile);
        self::assertNotSame('uploads/logos/logo_ancien.png', $profile->getLogoPath());
        self::assertFileExists($this->projectDir . '/public/' . $profile->getLogoPath());
    }

    /**
     * Si l'enregistrement échoue, l'ancien logo reste sur le disque : le profil en
     * base pointe encore vers un fichier qui existe. Le nouveau logo, déjà déplacé
     * dans uploads/logos, est effacé : aucune ligne ne le référence, il resterait
     * sinon sur le disque (servi publiquement, sans profil).
     */
    public function testEchecDuFlushGardeLAncienLogo(): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $oldFile = $this->existingLogo($profile, 'logo_ancien.png');
        $this->em->expects(self::once())->method('flush')
            ->willThrowException(new \RuntimeException('Base indisponible'));

        try {
            $this->service()->saveProfile($user, $this->form(), $this->upload(base64_decode(self::PNG_1X1), 'nouveau.png'));
            self::fail('L\'échec du flush doit remonter à l\'appelant.');
        } catch (\RuntimeException $e) {
            self::assertSame('Base indisponible', $e->getMessage());
        }

        self::assertFileExists($oldFile);
        self::assertSame(['logo_ancien.png'], $this->logoFiles(), 'Le nouveau logo ne doit pas rester sur le disque.');
    }

    /**
     * Même règle sans ancien logo : si l'enregistrement échoue, le dossier des logos
     * reste vide.
     */
    public function testEchecDuFlushNeLaissePasLeNouveauLogo(): void
    {
        $user = $this->structure();
        $this->em->expects(self::once())->method('flush')
            ->willThrowException(new \RuntimeException('Base indisponible'));

        try {
            $this->service()->saveProfile($user, $this->form(), $this->upload(base64_decode(self::PNG_1X1), 'nouveau.png'));
            self::fail('L\'échec du flush doit remonter à l\'appelant.');
        } catch (\RuntimeException $e) {
            self::assertSame('Base indisponible', $e->getMessage());
        }

        self::assertSame([], $this->logoFiles(), 'Le nouveau logo ne doit pas rester sur le disque.');
    }

    /** Sans nouveau logo, les champs sont enregistrés et l'ancien logo ne bouge pas. */
    public function testSansNouveauLogoLAncienEstGarde(): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user);
        $oldFile = $this->existingLogo($profile, 'logo_ancien.png');
        $this->em->expects(self::once())->method('flush');

        $errors = $this->service()->saveProfile($user, $this->form(), null);

        self::assertSame([], $errors);
        self::assertSame('Galerie du Lambi', $profile->getName());
        self::assertSame('uploads/logos/logo_ancien.png', $profile->getLogoPath());
        self::assertFileExists($oldFile);
        self::assertSame(['logo_ancien.png'], $this->logoFiles());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 4. anonymizeProfile() et deleteLogoFile() (RGPD)
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Structure validée : les données qui identifient la structure sont effacées en
     * place ; le type, le statut partenaire et les dates de validation sont gardés
     * (ils datent les offres déjà publiées).
     */
    public function testAnonymizeProfileEffaceEnPlaceEtGardeLesDatesDUneStructureValidee(): void
    {
        $user    = $this->structure();
        $profile = $this->profileOf($user)
            ->setSiret('12345678901234')
            ->setDescription('Arts visuels.')
            ->setWebsiteUrl('https://www.lambi.fr')
            ->setLocation('Fort-de-France');
        $oldFile     = $this->existingLogo($profile, 'logo_ancien.png');
        $appliedAt   = $profile->getStructureApplicationAt();
        $activatedAt = $profile->getStructureActivatedAt();
        // Ni persist, ni remove, ni flush : c'est RgpdService::anonymizeUser() qui
        // enregistre (anonymizeProfile() est appelée par AccountErasureService).
        $this->em->expects(self::never())->method(self::anything());

        $logoToDelete = $this->service()->anonymizeProfile($profile);

        self::assertSame('uploads/logos/logo_ancien.png', $logoToDelete);
        self::assertSame(User::DELETED_ACCOUNT_NAME, $profile->getName());
        self::assertNull($profile->getSiret());
        self::assertNull($profile->getDescription());
        self::assertNull($profile->getWebsiteUrl());
        self::assertNull($profile->getContactEmail());
        self::assertNull($profile->getLocation());
        self::assertNull($profile->getLogoPath());
        // Gardés : type, statut partenaire, dates de demande et de validation.
        self::assertSame(StructureType::Association, $profile->getStructureType());
        self::assertTrue($profile->isStructurePartner());
        self::assertSame($appliedAt, $profile->getStructureApplicationAt());
        self::assertSame($activatedAt, $profile->getStructureActivatedAt());
        // Le profil reste relié au compte, des deux côtés : rien n'est supprimé.
        self::assertSame($user, $profile->getUser());
        self::assertSame($profile, $user->getOrganizationProfile());
        // Le fichier n'est pas effacé ici : AccountErasureService::deleteFiles() le fait
        // une fois la transaction validée.
        self::assertFileExists($oldFile);
    }

    /**
     * Demande non validée (en attente ou refusée) : les dates de demande et de refus
     * sont effacées, la demande sort donc de la liste admin.
     */
    #[DataProvider('unapprovedApplicationProvider')]
    public function testAnonymizeProfileEffaceLesDatesDUneDemandeNonValidee(?\DateTimeImmutable $rejectedAt, string $statusBefore): void
    {
        $user    = (new User())->setEmail('candidate@structure.fr')->setRoles([]);
        $profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Structure candidate')
            ->setStructureType(StructureType::Festival)
            ->setContactEmail('contact@candidate.fr')
            ->setStructureApplicationAt(new \DateTime('-5 days'))
            ->setStructureRejectedAt($rejectedAt);
        $user->setOrganizationProfile($profile);
        self::assertSame($statusBefore, $profile->getStructureApplicationStatus());
        $this->em->expects(self::never())->method(self::anything());

        $logoToDelete = $this->service()->anonymizeProfile($profile);

        self::assertNull($logoToDelete, 'Pas de logo : rien à effacer du disque.');
        self::assertSame(User::DELETED_ACCOUNT_NAME, $profile->getName());
        self::assertNull($profile->getContactEmail());
        self::assertNull($profile->getStructureApplicationAt());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertNull($profile->getStructureApplicationStatus());
        self::assertFalse($profile->isStructurePartner());
        self::assertSame($profile, $user->getOrganizationProfile());
    }

    /**
     * @return iterable<string, array{\DateTimeImmutable|null, string}>
     */
    public static function unapprovedApplicationProvider(): iterable
    {
        yield 'demande en attente' => [null, 'pending'];
        yield 'demande refusée'    => [new \DateTimeImmutable('-1 day'), 'rejected'];
    }

    /** deleteLogoFile() efface le fichier ; null et un fichier déjà absent sont sans effet. */
    public function testDeleteLogoFileEffaceLeFichierEtIgnoreNullOuAbsent(): void
    {
        $this->em->expects(self::never())->method(self::anything());
        file_put_contents($this->logoDir . '/logo_a_effacer.png', base64_decode(self::PNG_1X1));
        file_put_contents($this->logoDir . '/logo_a_garder.png', base64_decode(self::PNG_1X1));
        $service = $this->service();

        $service->deleteLogoFile(null);
        $service->deleteLogoFile('uploads/logos/logo_deja_absent.png');
        $service->deleteLogoFile('uploads/logos/logo_a_effacer.png');

        self::assertSame(['logo_a_garder.png'], $this->logoFiles());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // Fabriques
    // ═════════════════════════════════════════════════════════════════════════

    private function service(): OrganizationProfileService
    {
        return new OrganizationProfileService($this->em, $this->projectDir);
    }

    /**
     * Structure validée avec son profil (setUser() d'abord, puis
     * User::setOrganizationProfile(), qui lit getUser()).
     */
    private function structure(): User
    {
        $user    = (new User())->setEmail('connexion@structure.fr')->setRoles(['ROLE_STRUCTURE']);
        $profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Ancien nom')
            ->setStructureType(StructureType::Association)
            ->setContactEmail('ancien@structure.fr')
            ->setIsStructurePartner(true)
            ->setStructureApplicationAt(new \DateTime('-30 days'))
            ->setStructureActivatedAt(new \DateTime('-20 days'));
        $user->setOrganizationProfile($profile);

        return $user;
    }

    private function profileOf(User $user): OrganizationProfile
    {
        $profile = $user->getOrganizationProfile();
        self::assertNotNull($profile);

        return $profile;
    }

    /** Saisie valide du formulaire (déjà passée par validate(), sans case de conversion). */
    private function form(): StructureApplicationData
    {
        $form = new StructureApplicationData();
        $form->name          = 'Galerie du Lambi';
        $form->structureType = StructureType::Gallery;
        $form->contactEmail  = 'contact@lambi.fr';
        $form->siret         = '123 456 789 01234';
        $form->description   = 'Arts visuels.';
        $form->websiteUrl    = 'https://www.lambi.fr';
        $form->location      = 'Fort-de-France';
        self::assertSame([], $form->validate(false), 'La saisie de test doit être valide.');

        return $form;
    }

    /**
     * Fichier « envoyé » par le navigateur : écrit hors de public/, sous un nom
     * temporaire sans extension (comme /tmp/phpXXXXXX), avec le nom client donné.
     */
    private function upload(string $content, string $clientName, ?int $uploadError = null): UploadedFile
    {
        $path = $this->uploadDir . '/php' . bin2hex(random_bytes(4));
        file_put_contents($path, $content);

        // Type MIME annoncé par le navigateur : null, il ne sert jamais au contrôle.
        return new UploadedFile($path, $clientName, null, $uploadError, true);
    }

    /** Pose un logo existant sur le disque et dans le profil ; renvoie son chemin absolu. */
    private function existingLogo(OrganizationProfile $profile, string $filename): string
    {
        $fullPath = $this->logoDir . '/' . $filename;
        file_put_contents($fullPath, base64_decode(self::PNG_1X1));
        $profile->setLogoPath('uploads/logos/' . $filename);

        return $fullPath;
    }

    /**
     * Noms des fichiers présents dans uploads/logos, triés.
     *
     * @return list<string>
     */
    private function logoFiles(): array
    {
        $entries = scandir($this->logoDir);
        self::assertIsArray($entries, 'Le dossier des logos doit exister.');
        $files = array_values(array_diff($entries, ['.', '..']));
        sort($files);

        return $files;
    }

    /** Supprime le dossier temporaire du test et tout son contenu. */
    private function removeDirectory(string $dir): void
    {
        $entries = is_dir($dir) ? scandir($dir) : false;
        if ($entries === false) {
            return;
        }

        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }
}
