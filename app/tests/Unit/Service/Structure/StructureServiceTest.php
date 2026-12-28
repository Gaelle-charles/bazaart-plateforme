<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\OrganizationProfile;
use App\Entity\ResourceAlert;
use App\Entity\User;
use App\Enum\StructureType;
use App\Repository\OrganizationProfileRepository;
use App\Repository\ResourceAlertRepository;
use App\Service\StructureNotifier;
use App\Service\StructureService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;

/**
 * StructureService (ADR-0046) : les quatre transitions d'une demande de compte structure,
 * et le rôle admin (bouton « Admin » de la page Utilisateurs).
 *
 *   - applyAsStructure()           : demande et renvoi après refus ;
 *   - activateStructure()          : validation, règle « Structure seulement » ;
 *   - rejectStructureApplication() : refus ;
 *   - revertToArtist()             : « Je suis finalement artiste » ;
 *   - promoteAdmin(), demoteAdmin(): la règle « Structure seulement » s'applique quand
 *                                    un admin perd ROLE_ADMIN.
 *
 * L'EntityManager et le StructureNotifier sont des mocks : on vérifie qu'il y a UN
 * seul flush par décision, que l'email part APRÈS ce flush, et qu'un refus du service
 * ne touche à rien (ni flush, ni email). Les repositories sont des stubs, sauf quand
 * un test vérifie qu'une méthode n'est pas appelée.
 *
 * Chaque test pose une attente sur les deux mocks : PHPUnit signale sinon un mock
 * sans attente (l'absence d'email est d'ailleurs une règle à vérifier).
 */
class StructureServiceTest extends TestCase
{
    private EntityManagerInterface&MockObject $em;
    private StructureNotifier&MockObject $notifier;
    private OrganizationProfileRepository&Stub $orgRepository;
    private ResourceAlertRepository&Stub $alertRepository;

    /**
     * Journal des appels, pour vérifier l'ordre flush puis email.
     *
     * @var list<string>
     */
    private array $calls = [];

    protected function setUp(): void
    {
        $this->em              = $this->createMock(EntityManagerInterface::class);
        $this->notifier        = $this->createMock(StructureNotifier::class);
        // Par défaut, le repository ne trouve aucun profil et aucun compte n'a d'alerte.
        $this->orgRepository   = $this->createStub(OrganizationProfileRepository::class);
        $this->alertRepository = $this->createStub(ResourceAlertRepository::class);
        $this->calls           = [];
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 1. applyAsStructure()
    // ═════════════════════════════════════════════════════════════════════════

    public function testPremiereDemandeCreeLeProfilAvecLesDeuxCotesDeLaRelation(): void
    {
        $user = $this->user(['ROLE_ARTIST']);
        $this->em->expects(self::once())->method('persist')->with(self::isInstanceOf(OrganizationProfile::class));
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $before = new \DateTimeImmutable();
        $result = $this->service()->applyAsStructure($user, $this->form());

        self::assertInstanceOf(OrganizationProfile::class, $result);
        // Les deux côtés de la relation OneToOne sont posés.
        self::assertSame($user, $result->getUser());
        self::assertSame($result, $user->getOrganizationProfile());
        // Les 7 champs saisis sont recopiés (SIRET nettoyé par setSiret()).
        self::assertSame('Compagnie du Lambi', $result->getName());
        self::assertSame(StructureType::CollectiveOrCompany, $result->getStructureType());
        self::assertSame('contact@lambi.fr', $result->getContactEmail());
        self::assertSame('12345678901234', $result->getSiret());
        self::assertSame('Théâtre et conte.', $result->getDescription());
        self::assertSame('https://www.lambi.fr', $result->getWebsiteUrl());
        self::assertSame('Pointe-à-Pitre', $result->getLocation());
        // La demande est en attente, datée de maintenant.
        self::assertSame('pending', $result->getStructureApplicationStatus());
        self::assertNull($result->getStructureRejectedAt());
        self::assertNotNull($result->getStructureApplicationAt());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $result->getStructureApplicationAt()->getTimestamp());
        self::assertFalse($result->isStructurePartner());
        // Les rôles ne changent pas avant la validation (D3) : l'artiste reste artiste.
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertSame('pending', $user->getStructureRequestStatus());
    }

    public function testDemandeDejaEnAttenteEstRefusee(): void
    {
        $user    = $this->user([]);
        $profile = $this->profile($user, appliedAt: new \DateTime('-2 days'));
        $appliedAt = $profile->getStructureApplicationAt();
        $this->em->expects(self::never())->method('persist');
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->applyAsStructure($user, $this->form());

        self::assertSame('Votre demande est déjà en cours d\'examen.', $result);
        // Rien n'a bougé : ni le nom, ni la date (la place dans la file est gardée).
        self::assertSame('Structure test', $profile->getName());
        self::assertSame($appliedAt, $profile->getStructureApplicationAt());
    }

    public function testStructureDejaValideeEstRefusee(): void
    {
        $user    = $this->user(['ROLE_STRUCTURE']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-30 days'), partner: true);
        $this->em->expects(self::never())->method('persist');
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->applyAsStructure($user, $this->form());

        self::assertSame('Votre compte est déjà une structure validée.', $result);
        self::assertSame('Structure test', $profile->getName());
        self::assertTrue($profile->isStructurePartner());
    }

    public function testRenvoiApresRefusRepasseEnAttenteAvecUneNouvelleDate(): void
    {
        $user    = $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-12 days'));
        $profile = $this->profile($user, appliedAt: new \DateTime('-10 days'), rejectedAt: new \DateTimeImmutable('-1 day'));
        $oldAppliedAt = $profile->getStructureApplicationAt();
        self::assertSame('rejected', $user->getStructureRequestStatus());
        $this->em->expects(self::once())->method('persist')->with($profile);
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->applyAsStructure($user, $this->form());

        // Le même profil est réutilisé, corrigé, et repasse « en attente ».
        self::assertSame($profile, $result);
        self::assertSame('Compagnie du Lambi', $profile->getName());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertNotNull($profile->getStructureApplicationAt());
        self::assertNotNull($oldAppliedAt);
        self::assertGreaterThan($oldAppliedAt, $profile->getStructureApplicationAt(), 'La demande renvoyée repasse en fin de file.');
        self::assertSame('pending', $profile->getStructureApplicationStatus());
        self::assertSame('pending', $user->getStructureRequestStatus());
        // Le marqueur d'inscription reste posé jusqu'à la validation.
        self::assertNotNull($user->getStructureRequestedAt());
        self::assertSame([], $user->getStoredRoles());
    }

    public function testProfilRetrouveParLeRepositoryEstReutiliseEtRelie(): void
    {
        // Compte chargé sans sa relation : le repository sert de filet, et le côté
        // compte de la relation est posé pour la suite de la requête.
        $user    = $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-1 day'));
        $profile = (new OrganizationProfile())->setUser($user)->setName('Profil sans demande');
        $this->orgRepository->method('findByUser')->willReturn($profile);
        $this->em->expects(self::once())->method('persist')->with($profile);
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->applyAsStructure($user, $this->form());

        self::assertSame($profile, $result);
        self::assertSame($profile, $user->getOrganizationProfile());
        self::assertSame('Compagnie du Lambi', $profile->getName());
        self::assertSame('pending', $user->getStructureRequestStatus());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 2. activateStructure()
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Correspondance des rôles stockés avant et après la validation.
     *
     * @param list<string> $storedRoles
     * @param list<string> $expectedRoles
     */
    #[DataProvider('activationRolesProvider')]
    public function testValidationCalculeLesRolesSurLesRolesStockes(array $storedRoles, array $expectedRoles, bool $expectedWasArtist): void
    {
        $user    = $this->user($storedRoles)->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->willReturn(true);
        $this->notifier->expects(self::never())->method('sendRejected');

        $result = $this->service()->activateStructure($profile, $this->admin());

        self::assertSame($expectedRoles, $user->getStoredRoles());
        self::assertSame($expectedWasArtist, $result->wasArtist);
        self::assertNull($result->error);
        self::assertTrue($result->emailSent);
        // Le choix « Structure » de l'inscription a abouti : marqueur effacé.
        self::assertNull($user->getStructureRequestedAt());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>, bool}>
     */
    public static function activationRolesProvider(): iterable
    {
        // [rôles stockés avant, rôles stockés après, wasArtist]
        yield 'artiste qui candidate : ROLE_ARTIST retiré'       => [['ROLE_ARTIST'], ['ROLE_STRUCTURE'], true];
        yield 'inscription « Structure » : aucun rôle avant'      => [[], ['ROLE_STRUCTURE'], false];
        yield 'modérateur artiste : ROLE_MODERATOR gardé'         => [['ROLE_ARTIST', 'ROLE_MODERATOR'], ['ROLE_MODERATOR', 'ROLE_STRUCTURE'], true];
        yield 'membre de projet : ROLE_PROJECT gardé'             => [['ROLE_PROJECT'], ['ROLE_PROJECT', 'ROLE_STRUCTURE'], false];
        yield 'tous les rôles sauf admin'                         => [['ROLE_ARTIST', 'ROLE_PROJECT', 'ROLE_MODERATOR'], ['ROLE_PROJECT', 'ROLE_MODERATOR', 'ROLE_STRUCTURE'], true];
        // Règle unique pour les admins : ROLE_ARTIST gardé tant qu'il est admin.
        yield 'admin artiste : ROLE_ARTIST gardé'                 => [['ROLE_ADMIN', 'ROLE_ARTIST'], ['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE'], false];
        yield 'admin sans ROLE_ARTIST stocké'                     => [['ROLE_ADMIN'], ['ROLE_ADMIN', 'ROLE_STRUCTURE'], false];
        // ROLE_USER stocké (ancienne commande app:promote-admin) : jamais recopié.
        yield 'ROLE_USER stocké : écarté'                         => [['ROLE_USER', 'ROLE_ARTIST'], ['ROLE_STRUCTURE'], true];
        // Cas anormal : ROLE_STRUCTURE déjà stocké, sans structure validée. Pas de doublon.
        yield 'ROLE_STRUCTURE déjà stocké : pas de doublon'       => [['ROLE_STRUCTURE', 'ROLE_ARTIST'], ['ROLE_STRUCTURE'], true];
    }

    public function testValidationMarqueLeProfilCommeStructureEtEnvoieLEmailApresLeFlush(): void
    {
        $user      = $this->user(['ROLE_ARTIST']);
        $appliedAt = new \DateTime('-3 days');
        $profile   = $this->profile($user, appliedAt: $appliedAt);
        $admin     = $this->admin();
        $this->em->expects(self::once())->method('flush')->willReturnCallback(function (): void {
            $this->calls[] = 'flush';
        });
        $this->notifier->expects(self::once())->method('sendApproved')
            ->with($profile, true, false)
            ->willReturnCallback(function (): bool {
                $this->calls[] = 'email';

                return true;
            });
        $this->notifier->expects(self::never())->method('sendRejected');

        $before = new \DateTimeImmutable();
        $result = $this->service()->activateStructure($profile, $admin);

        self::assertSame(['flush', 'email'], $this->calls, 'L\'email part APRÈS le flush, une seule fois.');
        self::assertTrue($profile->isStructurePartner());
        self::assertSame('approved', $profile->getStructureApplicationStatus());
        self::assertSame($admin, $profile->getStructureActivationValidatedBy());
        self::assertNotNull($profile->getStructureActivatedAt());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $profile->getStructureActivatedAt()->getTimestamp());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertSame($appliedAt, $profile->getStructureApplicationAt(), 'La date de demande est gardée (historique).');
        self::assertNull($user->getStructureRequestStatus(), 'Une structure validée n\'a plus de demande en cours.');
        self::assertNull($result->error);
        self::assertTrue($result->emailSent);
        self::assertTrue($result->wasArtist);
    }

    public function testValidationResteFaiteSiLEmailEchoue(): void
    {
        $user    = $this->user([]);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->willReturn(false);
        $this->notifier->expects(self::never())->method('sendRejected');

        $result = $this->service()->activateStructure($profile, $this->admin());

        // La décision est enregistrée ; l'admin sera prévenu de l'échec d'envoi.
        self::assertNull($result->error);
        self::assertFalse($result->emailSent);
        self::assertTrue($profile->isStructurePartner());
        self::assertSame(['ROLE_STRUCTURE'], $user->getStoredRoles());
    }

    public function testValidationCoupeLAlerteActiveDUnArtiste(): void
    {
        $user    = $this->user(['ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $alert   = (new ResourceAlert())->setUser($user)->setNotifyOnNewResource(true);
        $alerts  = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::once())->method('findByUser')->with($user)->willReturn($alert);
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->with($profile, true, true)->willReturn(true);
        $this->notifier->expects(self::never())->method('sendRejected');

        $this->service($alerts)->activateStructure($profile, $this->admin());

        // Coupée, pas supprimée : les filtres restent en base.
        self::assertFalse($alert->isNotifyOnNewResource());
    }

    public function testValidationDUnArtisteSansAlerte(): void
    {
        $user    = $this->user(['ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $alerts  = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::once())->method('findByUser')->with($user)->willReturn(null);
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->with($profile, true, false)->willReturn(true);
        $this->notifier->expects(self::never())->method('sendRejected');

        $this->service($alerts)->activateStructure($profile, $this->admin());
    }

    public function testValidationDUnArtisteDontLAlerteEstDejaCoupee(): void
    {
        // L'email ne parle de l'alerte que si CETTE validation l'a coupée.
        $user    = $this->user(['ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $alert   = (new ResourceAlert())->setUser($user)->setNotifyOnNewResource(false);
        $this->alertRepository->method('findByUser')->willReturn($alert);
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->with($profile, true, false)->willReturn(true);
        $this->notifier->expects(self::never())->method('sendRejected');

        $this->service()->activateStructure($profile, $this->admin());

        self::assertFalse($alert->isNotifyOnNewResource());
    }

    public function testValidationDUnAdminGardeRoleArtisteEtNeTouchePasALAlerte(): void
    {
        $user    = $this->user(['ROLE_ADMIN', 'ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $alerts  = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::never())->method('findByUser');
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->with($profile, false, false)->willReturn(true);
        $this->notifier->expects(self::never())->method('sendRejected');

        $result = $this->service($alerts)->activateStructure($profile, $this->admin());

        self::assertSame(['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE'], $user->getStoredRoles());
        self::assertFalse($result->wasArtist);
    }

    public function testValidationDUnCompteSansRoleArtisteNeChercheAucuneAlerte(): void
    {
        // Inscription « Structure » (état B) : pas de ROLE_ARTIST à retirer, pas d'alerte à couper.
        $user    = $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-4 days'));
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $alerts  = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::never())->method('findByUser');
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendApproved')->with($profile, false, false)->willReturn(true);
        $this->notifier->expects(self::never())->method('sendRejected');

        $this->service($alerts)->activateStructure($profile, $this->admin());
    }

    /**
     * Une demande qui n'est pas « en attente » ne se valide pas : rien ne change.
     */
    #[DataProvider('notPendingProvider')]
    public function testValidationDUneDemandeQuiNEstPasEnAttenteEstRefusee(?\DateTimeInterface $appliedAt, ?\DateTimeImmutable $rejectedAt, bool $partner): void
    {
        $user    = $this->user(['ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: $appliedAt, rejectedAt: $rejectedAt, partner: $partner);
        $alerts  = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::never())->method('findByUser');
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $result = $this->service($alerts)->activateStructure($profile, $this->admin());

        self::assertSame('Cette demande a déjà été traitée.', $result->error);
        self::assertFalse($result->emailSent);
        self::assertFalse($result->wasArtist);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertSame($partner, $profile->isStructurePartner());
        self::assertNull($profile->getStructureActivationValidatedBy());
    }

    /**
     * @return iterable<string, array{?\DateTimeInterface, ?\DateTimeImmutable, bool}>
     */
    public static function notPendingProvider(): iterable
    {
        // [date de demande, date de refus, structure validée]
        yield 'demande refusée'          => [new \DateTime('-3 days'), new \DateTimeImmutable('-1 day'), false];
        yield 'structure déjà validée'   => [new \DateTime('-3 days'), null, true];
        yield 'aucune demande envoyée'   => [null, null, false];
    }

    public function testValidationDUnCompteAnonymiseEstRefusee(): void
    {
        $user    = $this->user(['ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $user->setAnonymizedAt(new \DateTime());
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->activateStructure($profile, $this->admin());

        self::assertSame('Ce compte a été supprimé : la demande ne peut plus être traitée.', $result->error);
        self::assertFalse($result->emailSent);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertFalse($profile->isStructurePartner());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 3. rejectStructureApplication()
    // ═════════════════════════════════════════════════════════════════════════

    public function testRefusEnregistreLaDateDeRefusEtGardeLaDemande(): void
    {
        $user      = $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
        $appliedAt = new \DateTime('-3 days');
        $profile   = $this->profile($user, appliedAt: $appliedAt);
        $this->em->expects(self::once())->method('flush')->willReturnCallback(function (): void {
            $this->calls[] = 'flush';
        });
        // Ni artiste, ni structure, ni admin : « Je suis finalement artiste » est proposé.
        $this->notifier->expects(self::once())->method('sendRejected')
            ->with($profile, true)
            ->willReturnCallback(function (): bool {
                $this->calls[] = 'email';

                return true;
            });
        $this->notifier->expects(self::never())->method('sendApproved');

        $before = new \DateTimeImmutable();
        $result = $this->service()->rejectStructureApplication($profile);

        self::assertSame(['flush', 'email'], $this->calls, 'L\'email part APRÈS le flush, une seule fois.');
        self::assertNotNull($profile->getStructureRejectedAt());
        self::assertGreaterThanOrEqual($before->getTimestamp(), $profile->getStructureRejectedAt()->getTimestamp());
        self::assertSame($appliedAt, $profile->getStructureApplicationAt(), 'La date de demande est CONSERVÉE au refus.');
        self::assertSame('rejected', $profile->getStructureApplicationStatus());
        self::assertFalse($profile->isStructurePartner());
        // Rôles et marqueur inchangés.
        self::assertSame([], $user->getStoredRoles());
        self::assertNotNull($user->getStructureRequestedAt());
        self::assertSame('rejected', $user->getStructureRequestStatus());
        self::assertNull($result->error);
        self::assertTrue($result->emailSent);
        self::assertFalse($result->wasArtist);
    }

    /**
     * « Je suis finalement artiste » n'est proposé dans l'email qu'à un compte ni
     * artiste, ni structure, ni admin (rôles stockés).
     *
     * @param list<string> $storedRoles
     */
    #[DataProvider('rejectionRolesProvider')]
    public function testRefusDitSiLeComptePeutDevenirArtiste(array $storedRoles, bool $expectedCanBecomeArtist, bool $expectedWasArtist): void
    {
        $user    = $this->user($storedRoles);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendRejected')->with($profile, $expectedCanBecomeArtist)->willReturn(true);
        $this->notifier->expects(self::never())->method('sendApproved');

        $result = $this->service()->rejectStructureApplication($profile);

        self::assertSame($expectedWasArtist, $result->wasArtist);
        self::assertSame($storedRoles, $user->getStoredRoles(), 'Un refus ne change jamais les rôles.');
    }

    /**
     * @return iterable<string, array{list<string>, bool, bool}>
     */
    public static function rejectionRolesProvider(): iterable
    {
        // [rôles stockés, canBecomeArtist, wasArtist]
        yield 'inscription « Structure »'          => [[], true, false];
        yield 'membre de projet sans ROLE_ARTIST'  => [['ROLE_PROJECT'], true, false];
        yield 'artiste qui candidate'              => [['ROLE_ARTIST'], false, true];
        yield 'admin'                              => [['ROLE_ADMIN'], false, false];
        yield 'ROLE_STRUCTURE sans structure'      => [['ROLE_STRUCTURE'], false, false];
    }

    public function testRefusResteFaitSiLEmailEchoue(): void
    {
        $user    = $this->user(['ROLE_ARTIST']);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $this->em->expects(self::once())->method('flush');
        $this->notifier->expects(self::once())->method('sendRejected')->with($profile, false)->willReturn(false);
        $this->notifier->expects(self::never())->method('sendApproved');

        $result = $this->service()->rejectStructureApplication($profile);

        self::assertNull($result->error);
        self::assertFalse($result->emailSent);
        self::assertTrue($result->wasArtist);
        self::assertSame('rejected', $profile->getStructureApplicationStatus());
    }

    #[DataProvider('notPendingProvider')]
    public function testRefusDUneDemandeQuiNEstPasEnAttenteEstRefuse(?\DateTimeInterface $appliedAt, ?\DateTimeImmutable $rejectedAt, bool $partner): void
    {
        $user    = $this->user(['ROLE_STRUCTURE']);
        $profile = $this->profile($user, appliedAt: $appliedAt, rejectedAt: $rejectedAt, partner: $partner);
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->rejectStructureApplication($profile);

        self::assertSame('Cette demande a déjà été traitée.', $result->error);
        self::assertFalse($result->emailSent);
        // Une structure validée ne peut plus être « refusée » (l'ancien code le permettait).
        self::assertSame($partner, $profile->isStructurePartner());
        self::assertSame($rejectedAt, $profile->getStructureRejectedAt());
        self::assertSame($appliedAt, $profile->getStructureApplicationAt());
    }

    public function testRefusDUnCompteAnonymiseEstRefuse(): void
    {
        $user    = $this->user([]);
        $profile = $this->profile($user, appliedAt: new \DateTime('-3 days'));
        $user->setAnonymizedAt(new \DateTime());
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $result = $this->service()->rejectStructureApplication($profile);

        self::assertSame('Ce compte a été supprimé : la demande ne peut plus être traitée.', $result->error);
        self::assertNull($profile->getStructureRejectedAt());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 4. revertToArtist()
    // ═════════════════════════════════════════════════════════════════════════

    public function testJeSuisFinalementArtisteAvantLEnvoiDeLaDemande(): void
    {
        // Inscription « Structure » par erreur : demande pas encore envoyée.
        $user = $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-1 day'));
        self::assertSame('to_send', $user->getStructureRequestStatus());
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $error = $this->service()->revertToArtist($user);

        self::assertNull($error);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
        self::assertNull($user->getStructureRequestStatus());
    }

    public function testJeSuisFinalementArtisteApresUnRefusAbandonneLaDemande(): void
    {
        $user    = $this->user(['ROLE_PROJECT'])->setStructureRequestedAt(new \DateTimeImmutable('-12 days'));
        $profile = $this->profile($user, appliedAt: new \DateTime('-10 days'), rejectedAt: new \DateTimeImmutable('-1 day'));
        self::assertSame('rejected', $user->getStructureRequestStatus());
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $error = $this->service()->revertToArtist($user);

        self::assertNull($error);
        // Les autres rôles stockés sont gardés.
        self::assertSame(['ROLE_PROJECT', 'ROLE_ARTIST'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt());
        // La demande est abandonnée, mais le profil reste (rien n'est supprimé).
        self::assertSame($profile, $user->getOrganizationProfile());
        self::assertSame('Structure test', $profile->getName());
        self::assertNull($profile->getStructureApplicationAt());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertNull($user->getStructureRequestStatus());
    }

    /**
     * Refusé pendant l'examen, et pour un compte déjà artiste, structure ou admin.
     *
     * @param list<string> $storedRoles
     */
    #[DataProvider('revertRefusedProvider')]
    public function testJeSuisFinalementArtisteRefuse(array $storedRoles, bool $marker, ?string $applicationState): void
    {
        $user = $this->user($storedRoles);
        if ($marker) {
            $user->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
        }
        $profile = match ($applicationState) {
            'pending'  => $this->profile($user, appliedAt: new \DateTime('-3 days')),
            'rejected' => $this->profile($user, appliedAt: new \DateTime('-3 days'), rejectedAt: new \DateTimeImmutable('-1 day')),
            'approved' => $this->profile($user, appliedAt: new \DateTime('-3 days'), partner: true),
            default    => null,
        };
        $appliedAt = $profile?->getStructureApplicationAt();
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        $error = $this->service()->revertToArtist($user);

        self::assertSame('Ce compte ne peut pas être passé en compte artiste depuis cette page.', $error);
        self::assertSame($storedRoles, $user->getStoredRoles());
        self::assertSame($marker, $user->getStructureRequestedAt() !== null);
        self::assertSame($appliedAt, $profile?->getStructureApplicationAt());
    }

    /**
     * @return iterable<string, array{list<string>, bool, 'pending'|'rejected'|'approved'|null}>
     */
    public static function revertRefusedProvider(): iterable
    {
        // [rôles stockés, marqueur d'inscription posé, état de la demande envoyée]
        yield 'demande en cours d\'examen'        => [[], true, 'pending'];
        yield 'structure validée'                 => [['ROLE_STRUCTURE'], false, 'approved'];
        yield 'ROLE_STRUCTURE et demande refusée' => [['ROLE_STRUCTURE'], false, 'rejected'];
        yield 'artiste refusé (état C)'           => [['ROLE_ARTIST'], false, 'rejected'];
        yield 'artiste avec un marqueur'          => [['ROLE_ARTIST'], true, null];
        yield 'admin avec un marqueur'            => [['ROLE_ADMIN'], true, null];
        yield 'aucune demande'                    => [[], false, null];
    }

    public function testJeSuisFinalementArtisteRefusePourUnCompteAnonymise(): void
    {
        $user = $this->user([])->setStructureRequestedAt(new \DateTimeImmutable('-1 day'));
        $user->setAnonymizedAt(new \DateTime());
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        self::assertSame(
            'Ce compte ne peut pas être passé en compte artiste depuis cette page.',
            $this->service()->revertToArtist($user),
        );
        self::assertSame([], $user->getStoredRoles());
    }

    // ═════════════════════════════════════════════════════════════════════════
    // 5. promoteAdmin() et demoteAdmin() (bouton « Admin » de la page Utilisateurs)
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Rétrogradation : correspondance des rôles stockés avant et après (ADR-0046, §1 :
     * la règle « Structure seulement » s'applique quand un admin perd ROLE_ADMIN).
     *
     * @param list<string> $storedRoles
     * @param list<string> $expectedRoles
     */
    #[DataProvider('demotionRolesProvider')]
    public function testRetrogradationCalculeLesRolesSurLesRolesStockes(array $storedRoles, array $expectedRoles): void
    {
        $user = $this->user($storedRoles);
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $this->service()->demoteAdmin($user);

        self::assertSame($expectedRoles, $user->getStoredRoles());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function demotionRolesProvider(): iterable
    {
        // [rôles stockés avant, rôles stockés après]
        // Structure validée : « structure seulement », ROLE_ARTIST retiré s'il était stocké.
        yield 'admin validé comme structure (gardait ROLE_ARTIST)' => [['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN'], ['ROLE_STRUCTURE']];
        yield 'admin structure sans ROLE_ARTIST stocké'          => [['ROLE_STRUCTURE', 'ROLE_ADMIN'], ['ROLE_STRUCTURE']];
        yield 'admin structure modérateur : ROLE_MODERATOR gardé' => [['ROLE_STRUCTURE', 'ROLE_MODERATOR', 'ROLE_ARTIST', 'ROLE_ADMIN'], ['ROLE_STRUCTURE', 'ROLE_MODERATOR']];
        // ADR-0029 : un ancien admin redevient artiste, jamais « membre seul ».
        yield 'admin simple : redevient artiste'                 => [['ROLE_ADMIN'], ['ROLE_ARTIST']];
        yield 'admin artiste : garde ROLE_ARTIST'                => [['ROLE_ARTIST', 'ROLE_ADMIN'], ['ROLE_ARTIST']];
        yield 'admin modérateur et projets'                      => [['ROLE_MODERATOR', 'ROLE_PROJECT', 'ROLE_ADMIN'], ['ROLE_MODERATOR', 'ROLE_PROJECT', 'ROLE_ARTIST']];
        // ROLE_USER stocké (ancienne commande app:promote-admin) : jamais recopié.
        yield 'ROLE_USER stocké : écarté'                        => [['ROLE_USER', 'ROLE_ADMIN'], ['ROLE_ARTIST']];
    }

    /**
     * Un admin qui a une demande de compte structure (à envoyer, envoyée ou refusée)
     * ne devient pas artiste : il passe à l'état B, et la décision de l'équipe tranchera.
     * Même chose pour un compte supprimé (anonymisé).
     */
    #[DataProvider('demotionWithoutArtistRoleProvider')]
    public function testRetrogradationSansRoleArtistePourUneDemandeOuUnCompteSupprime(bool $marker, ?\DateTimeInterface $appliedAt, ?\DateTimeImmutable $rejectedAt, bool $anonymized): void
    {
        $user = $this->user(['ROLE_ADMIN']);
        if ($marker) {
            $user->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
        }
        if ($appliedAt !== null) {
            $this->profile($user, appliedAt: $appliedAt, rejectedAt: $rejectedAt);
        }
        if ($anonymized) {
            $user->setAnonymizedAt(new \DateTime());
        }
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $this->service()->demoteAdmin($user);

        self::assertSame([], $user->getStoredRoles());
    }

    /**
     * @return iterable<string, array{bool, \DateTimeInterface|null, \DateTimeImmutable|null, bool}>
     */
    public static function demotionWithoutArtistRoleProvider(): iterable
    {
        // [marqueur d'inscription « Structure », date de demande, date de refus, compte supprimé]
        yield 'demande à envoyer' => [true, null, null, false];
        yield 'demande envoyée'   => [false, new \DateTime('-2 days'), null, false];
        yield 'demande refusée'   => [false, new \DateTime('-3 days'), new \DateTimeImmutable('-1 day'), false];
        yield 'compte supprimé'   => [false, null, null, true];
    }

    /**
     * FON-2 : un admin structure rétrogradé devient « structure seulement » et perd le
     * matching (il l'avait par la hiérarchie) : son alerte email est coupée, comme à la
     * validation, sans rien supprimer. Sans cela, il recevait encore les alertes
     * artiste sans pouvoir les arrêter (page de réglage réservée aux abonnés).
     */
    public function testRetrogradationDUnAdminStructureCoupeSonAlerte(): void
    {
        $user   = $this->user(['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);
        $alert  = (new ResourceAlert())->setUser($user)->setNotifyOnNewResource(true);
        $alerts = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::once())->method('findByUser')->with($user)->willReturn($alert);
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $alertDisabled = $this->service($alerts)->demoteAdmin($user);

        self::assertTrue($alertDisabled);
        self::assertFalse($alert->isNotifyOnNewResource(), 'Coupée, pas supprimée : les filtres restent en base.');
        self::assertSame(['ROLE_STRUCTURE'], $user->getStoredRoles());
    }

    /**
     * Même règle pour un admin qui a une demande de compte structure : sans ROLE_ADMIN
     * ni ROLE_ARTIST stocké, il n'a plus le matching. Sinon, son alerte resterait
     * active, y compris après une validation (activateStructure() ne coupe l'alerte
     * que quand elle retire un ROLE_ARTIST stocké).
     */
    public function testRetrogradationDUnAdminQuiADemandeUnCompteStructureCoupeSonAlerte(): void
    {
        $user = $this->user(['ROLE_ADMIN']);
        $this->profile($user, appliedAt: new \DateTime('-2 days'));
        $alert = (new ResourceAlert())->setUser($user)->setNotifyOnNewResource(true);
        $this->alertRepository->method('findByUser')->willReturn($alert);
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        self::assertTrue($this->service()->demoteAdmin($user));
        self::assertFalse($alert->isNotifyOnNewResource());
    }

    /** Un admin qui redevient artiste garde le matching : son alerte n'est pas touchée. */
    public function testRetrogradationDUnAdminQuiRedevientArtisteNeTouchePasALAlerte(): void
    {
        $user   = $this->user(['ROLE_ADMIN']);
        $alerts = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::never())->method('findByUser');
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        self::assertFalse($this->service($alerts)->demoteAdmin($user));
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
    }

    /** Une alerte déjà coupée, ou absente : rien à signaler à l'admin. */
    public function testRetrogradationDUnAdminStructureSansAlerteActive(): void
    {
        $user  = $this->user(['ROLE_STRUCTURE', 'ROLE_ADMIN']);
        $alert = (new ResourceAlert())->setUser($user)->setNotifyOnNewResource(false);
        $this->alertRepository->method('findByUser')->willReturnOnConsecutiveCalls($alert, null);
        $this->em->expects(self::exactly(2))->method('flush');
        $this->expectNoEmail();

        self::assertFalse($this->service()->demoteAdmin($user), 'Alerte déjà coupée.');
        self::assertFalse($alert->isNotifyOnNewResource());

        $other = $this->user(['ROLE_STRUCTURE', 'ROLE_ADMIN']);
        self::assertFalse($this->service()->demoteAdmin($other), 'Aucune alerte.');
    }

    /** demoteAdmin() sur un compte qui n'est pas admin : erreur de programmation, rien ne change. */
    public function testRetrogradationDUnCompteQuiNEstPasAdminLeveUneLogicException(): void
    {
        $user = $this->user([]);
        $this->em->expects(self::never())->method('flush');
        $this->expectNoEmail();

        try {
            $this->service()->demoteAdmin($user);
            self::fail('Une LogicException est attendue.');
        } catch (\LogicException) {
            // Attendu : le contrôleur ne rétrograde qu'un compte qui a ROLE_ADMIN stocké.
        }

        self::assertSame([], $user->getStoredRoles(), 'Aucun rôle ne doit être ajouté.');
    }

    /**
     * Promotion : ROLE_ADMIN s'ajoute aux rôles stockés, sans rien retirer (un admin
     * est exempté de la règle « Structure seulement » tant qu'il est admin). L'alerte
     * n'est pas touchée : un admin a le matching par la hiérarchie.
     *
     * @param list<string> $storedRoles
     * @param list<string> $expectedRoles
     */
    #[DataProvider('promotionRolesProvider')]
    public function testPromotionAjouteRoleAdminSansRienRetirer(array $storedRoles, array $expectedRoles): void
    {
        $user   = $this->user($storedRoles);
        $alerts = $this->createMock(ResourceAlertRepository::class);
        $alerts->expects(self::never())->method('findByUser');
        $this->em->expects(self::once())->method('flush');
        $this->expectNoEmail();

        $this->service($alerts)->promoteAdmin($user);

        self::assertSame($expectedRoles, $user->getStoredRoles());
    }

    /**
     * @return iterable<string, array{list<string>, list<string>}>
     */
    public static function promotionRolesProvider(): iterable
    {
        // [rôles stockés avant, rôles stockés après]
        yield 'artiste'                     => [['ROLE_ARTIST'], ['ROLE_ARTIST', 'ROLE_ADMIN']];
        yield 'structure validée'           => [['ROLE_STRUCTURE'], ['ROLE_STRUCTURE', 'ROLE_ADMIN']];
        yield 'membre sans rôle'            => [[], ['ROLE_ADMIN']];
        // ROLE_USER stocké (ancienne commande app:promote-admin) : jamais recopié.
        yield 'ROLE_USER stocké : écarté'   => [['ROLE_USER', 'ROLE_ARTIST'], ['ROLE_ARTIST', 'ROLE_ADMIN']];
    }

    // ═════════════════════════════════════════════════════════════════════════
    // Fabriques
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * Service à tester. $alertRepository remplace le stub par défaut quand un test
     * doit vérifier les appels à ResourceAlertRepository::findByUser().
     */
    private function service(?ResourceAlertRepository $alertRepository = null): StructureService
    {
        return new StructureService(
            $this->em,
            $this->orgRepository,
            $this->notifier,
            $alertRepository ?? $this->alertRepository,
        );
    }

    /** Aucun email ne doit partir (demande, refus du service, retour artiste). */
    private function expectNoEmail(): void
    {
        $this->notifier->expects(self::never())->method('sendApproved');
        $this->notifier->expects(self::never())->method('sendRejected');
    }

    /**
     * @param list<string> $roles rôles stockés
     */
    private function user(array $roles): User
    {
        return (new User())->setEmail('connexion@structure.fr')->setRoles($roles);
    }

    private function admin(): User
    {
        return (new User())->setEmail('admin@bazaart.fr')->setRoles(['ROLE_ADMIN']);
    }

    /**
     * Profil d'organisation relié au compte (setUser() d'abord, puis
     * User::setOrganizationProfile(), qui lit getUser()).
     */
    private function profile(
        User $user,
        ?\DateTimeInterface $appliedAt = null,
        ?\DateTimeImmutable $rejectedAt = null,
        bool $partner = false,
    ): OrganizationProfile {
        $profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Structure test')
            ->setContactEmail('contact@structure.fr')
            ->setStructureApplicationAt($appliedAt)
            ->setStructureRejectedAt($rejectedAt)
            ->setIsStructurePartner($partner);
        $user->setOrganizationProfile($profile);

        return $profile;
    }

    /** Saisie valide du formulaire de demande (déjà passée par validate()). */
    private function form(): StructureApplicationData
    {
        $form = new StructureApplicationData();
        $form->name          = 'Compagnie du Lambi';
        $form->structureType = StructureType::CollectiveOrCompany;
        $form->contactEmail  = 'contact@lambi.fr';
        $form->siret         = '123 456 789 01234';
        $form->description   = 'Théâtre et conte.';
        $form->websiteUrl    = 'https://www.lambi.fr';
        $form->location      = 'Pointe-à-Pitre';
        self::assertSame([], $form->validate(false), 'La saisie de test doit être valide.');

        return $form;
    }
}
