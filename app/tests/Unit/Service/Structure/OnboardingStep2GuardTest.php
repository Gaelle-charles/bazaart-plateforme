<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\DTO\Onboarding\OnboardingStep2DTO;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Repository\DisciplineRepository;
use App\Service\OnboardingService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Garde de OnboardingService::saveStep2() (ADR-0044, D6) : cette méthode donne
 * ROLE_ARTIST (onboarding étape 2 et matching de l'accueil, « Flux B »). Elle ne doit
 * jamais le donner à un compte structure, même par un POST direct qui contournerait
 * les voters.
 *
 * Bloqués : structure validée, demande de compte structure (à envoyer, envoyée ou
 * refusée), ROLE_STRUCTURE sans structure validée. Laissés passer : un artiste qui
 * candidate (il reste artiste jusqu'à la validation), un admin (règle unique des
 * admins), et les comptes sans étiquette (membre sans rôle, ROLE_PROJECT seul).
 *
 * Calcul sur les rôles STOCKÉS : aucun Security n'est injecté dans le service.
 */
class OnboardingStep2GuardTest extends TestCase
{
    private const string GUARD_MESSAGE = 'Ce compte est un compte structure : le profil artiste est réservé aux comptes artistes.';

    private EntityManagerInterface&MockObject $em;
    private OnboardingService $service;

    protected function setUp(): void
    {
        $this->em = $this->createMock(EntityManagerInterface::class);
        // Aucune discipline trouvée par le stub : la garde est testée avant tout le reste,
        // et un compte laissé passer garde un profil sans discipline (sans importance ici).
        $this->service = new OnboardingService(
            $this->em,
            $this->createStub(DisciplineRepository::class),
            $this->createStub(MailerInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
        );
    }

    /**
     * @param list<string> $storedRoles
     */
    #[DataProvider('blockedProvider')]
    public function testCompteStructureNeRecoitJamaisDeProfilArtiste(array $storedRoles, bool $marker, ?string $applicationState): void
    {
        $user = $this->user($storedRoles, $marker, $applicationState);
        $this->em->expects(self::never())->method('persist');
        $this->em->expects(self::never())->method('flush');

        $error = $this->service->saveStep2($user, $this->dto());

        self::assertSame(self::GUARD_MESSAGE, $error);
        self::assertSame($storedRoles, $user->getStoredRoles(), 'ROLE_ARTIST n\'est pas ajouté.');
        self::assertNull($user->getArtistProfile(), 'Aucun profil artiste n\'est créé.');
    }

    /**
     * @return iterable<string, array{list<string>, bool, 'pending'|'rejected'|'approved'|null}>
     */
    public static function blockedProvider(): iterable
    {
        // [rôles stockés, marqueur d'inscription « Structure », état de la demande envoyée]
        yield 'structure validée'                  => [['ROLE_STRUCTURE'], false, 'approved'];
        yield 'structure validée et modératrice'   => [['ROLE_MODERATOR', 'ROLE_STRUCTURE'], false, 'approved'];
        yield 'demande à envoyer'                  => [[], true, null];
        yield 'demande envoyée'                    => [[], true, 'pending'];
        yield 'demande refusée'                    => [[], true, 'rejected'];
        yield 'demande refusée, sans marqueur'     => [[], false, 'rejected'];
        yield 'membre de projet qui candidate'     => [['ROLE_PROJECT'], false, 'pending'];
        yield 'ROLE_STRUCTURE sans structure'      => [['ROLE_STRUCTURE'], false, null];
    }

    /**
     * @param list<string> $storedRoles
     * @param list<string> $expectedRoles
     */
    #[DataProvider('allowedProvider')]
    public function testLesAutresComptesPassentLaGarde(array $storedRoles, bool $marker, ?string $applicationState, array $expectedRoles): void
    {
        $user = $this->user($storedRoles, $marker, $applicationState);
        $this->em->expects(self::once())->method('persist')->with($user);
        $this->em->expects(self::once())->method('flush');

        $error = $this->service->saveStep2($user, $this->dto());

        self::assertNull($error);
        self::assertSame($expectedRoles, $user->getStoredRoles());
        self::assertNotNull($user->getArtistProfile());
        self::assertSame('Awa Diallo', $user->getArtistProfile()->getDisplayName());
    }

    /**
     * @return iterable<string, array{list<string>, bool, 'pending'|'rejected'|'approved'|null, list<string>}>
     */
    public static function allowedProvider(): iterable
    {
        // [rôles stockés, marqueur, état de la demande, rôles stockés après]
        yield 'artiste qui candidate (état C)'     => [['ROLE_ARTIST'], false, 'pending', ['ROLE_ARTIST']];
        yield 'artiste refusé (état C)'            => [['ROLE_ARTIST'], false, 'rejected', ['ROLE_ARTIST']];
        // Règle unique des admins : un admin structure garde ROLE_ARTIST tant qu'il est admin.
        yield 'admin structure'                    => [['ROLE_ADMIN', 'ROLE_STRUCTURE'], false, 'approved', ['ROLE_ADMIN', 'ROLE_STRUCTURE', 'ROLE_ARTIST']];
        yield 'admin avec une demande à envoyer'   => [['ROLE_ADMIN'], true, null, ['ROLE_ADMIN', 'ROLE_ARTIST']];
        // Calcul sur les rôles stockés (ADR-0044) : ROLE_USER stocké (anonymisation,
        // ancienne commande app:promote-admin) n'est jamais recopié.
        yield 'admin avec ROLE_USER stocké'        => [['ROLE_USER', 'ROLE_ADMIN'], false, null, ['ROLE_ADMIN', 'ROLE_ARTIST']];
        // Cas résiduels de la règle actuelle (ADR-0026/0029) : ils deviennent artistes.
        yield 'membre sans rôle ni demande'        => [[], false, null, ['ROLE_ARTIST']];
        yield 'ROLE_PROJECT seul'                  => [['ROLE_PROJECT'], false, null, ['ROLE_PROJECT', 'ROLE_ARTIST']];
    }

    /**
     * @param list<string>                         $storedRoles
     * @param 'pending'|'rejected'|'approved'|null $applicationState
     */
    private function user(array $storedRoles, bool $marker, ?string $applicationState): User
    {
        $user = (new User())->setEmail('compte@test.fr')->setRoles($storedRoles);
        if ($marker) {
            $user->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
        }
        if ($applicationState !== null) {
            $profile = (new OrganizationProfile())
                ->setUser($user)
                ->setName('Structure test')
                ->setStructureApplicationAt(new \DateTime('-3 days'))
                ->setStructureRejectedAt($applicationState === 'rejected' ? new \DateTimeImmutable('-1 day') : null)
                ->setIsStructurePartner($applicationState === 'approved');
            $user->setOrganizationProfile($profile);
        }

        return $user;
    }

    private function dto(): OnboardingStep2DTO
    {
        $dto = new OnboardingStep2DTO();
        $dto->displayName   = 'Awa Diallo';
        $dto->location      = 'Fort-de-France';
        $dto->disciplineIds = [1];

        return $dto;
    }
}
