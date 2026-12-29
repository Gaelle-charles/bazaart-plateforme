<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\DTO\RegisterDTO;
use App\Entity\User;
use App\Enum\SignupProfileType;
use App\Repository\UserRepository;
use App\Service\AuthService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * AuthService::applySignupProfile() et register() (ADR-0046, D1) : les rôles d'un
 * nouveau compte selon le choix fait à l'inscription.
 *
 *   - « Artiste » (par défaut) : ROLE_ARTIST, comme avant (ADR-0029) ;
 *   - « Structure » (valeur technique 'organisation') : aucun rôle stocké, et le
 *     marqueur User::$structureRequestedAt posé (état « demande à envoyer »).
 *
 * Le repository et le hacheur de mot de passe sont des stubs, l'EntityManager un
 * mock (on vérifie le persist et le flush du compte créé).
 */
class AuthServiceSignupProfileTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private UserRepository&Stub $userRepository;
    private AuthService $service;

    protected function setUp(): void
    {
        $this->em             = $this->createMock(EntityManagerInterface::class);
        $this->userRepository = $this->createStub(UserRepository::class);
        $hasher               = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('mot-de-passe-hache');
        $this->service        = new AuthService($this->em, $this->userRepository, $hasher);
    }

    // ─── applySignupProfile() ───────────────────────────────────────────────

    public function testChoixArtisteDonneRoleArtiste(): void
    {
        $user = (new User())->setEmail('artiste@test.fr');
        $this->em->expects(self::never())->method('flush');

        $this->service->applySignupProfile($user, SignupProfileType::Artist);

        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
        self::assertNull($user->getStructureRequestStatus());
    }

    public function testChoixStructureNeDonneAucunRoleEtPoseLeMarqueur(): void
    {
        $user = (new User())->setEmail('structure@test.fr');
        // Ne fait pas de flush : l'appelant persiste le compte qu'il vient de créer.
        $this->em->expects(self::never())->method('flush');

        $before = new \DateTimeImmutable();
        $this->service->applySignupProfile($user, SignupProfileType::Organisation);
        $after = new \DateTimeImmutable();

        self::assertSame([], $user->getStoredRoles());
        // ROLE_USER seulement, ajouté par getRoles() : jamais stocké.
        self::assertSame(['ROLE_USER'], $user->getRoles());
        self::assertNotNull($user->getStructureRequestedAt());
        self::assertGreaterThanOrEqual($before, $user->getStructureRequestedAt());
        self::assertLessThanOrEqual($after, $user->getStructureRequestedAt());
        self::assertSame('to_send', $user->getStructureRequestStatus());
    }

    // ─── register() ─────────────────────────────────────────────────────────

    public function testInscriptionStructureCreeUnCompteSansRoleArtiste(): void
    {
        $this->em->expects(self::once())->method('persist')->with(self::isInstanceOf(User::class));
        $this->em->expects(self::once())->method('flush');

        $user = $this->service->register($this->dto(SignupProfileType::Organisation));

        self::assertInstanceOf(User::class, $user);
        self::assertSame([], $user->getStoredRoles());
        self::assertSame('to_send', $user->getStructureRequestStatus());
        self::assertSame('structure@test.fr', $user->getEmail());
        self::assertSame('Awa', $user->getFirstName());
        self::assertSame('Diallo', $user->getLastName());
        self::assertSame('mot-de-passe-hache', $user->getPassword());
        // Comme tout compte inscrit par formulaire : à confirmer par email.
        self::assertFalse($user->isVerified());
    }

    public function testInscriptionArtisteParDefaut(): void
    {
        $this->em->expects(self::once())->method('persist')->with(self::isInstanceOf(User::class));
        $this->em->expects(self::once())->method('flush');

        // Constructeur sans le dernier argument : « Artiste » par défaut.
        $user = $this->service->register(new RegisterDTO('Awa', 'Diallo', 'structure@test.fr', 'TestPass12!', 'TestPass12!'));

        self::assertInstanceOf(User::class, $user);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
    }

    public function testEmailDejaPrisNeCreeRien(): void
    {
        // Adresse déjà prise, à la casse près : la recherche passe par
        // findOneByEmailIgnoringCase() (ADR-0045), pour « Structure » comme pour « Artiste ».
        $this->userRepository->method('findOneByEmailIgnoringCase')->willReturn((new User())->setEmail('Structure@Test.fr'));
        $this->em->expects(self::never())->method('persist');
        $this->em->expects(self::never())->method('flush');

        self::assertNull($this->service->register($this->dto(SignupProfileType::Organisation)));
    }

    private function dto(SignupProfileType $profileType): RegisterDTO
    {
        return new RegisterDTO('Awa', 'Diallo', 'structure@test.fr', 'TestPass12!', 'TestPass12!', null, $profileType);
    }
}
