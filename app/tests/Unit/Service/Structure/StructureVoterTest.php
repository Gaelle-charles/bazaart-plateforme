<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Security\Voter\StructureVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Yaml\Yaml;

/**
 * StructureVoter (ADR-0046, §1 et §2) : les trois attributs de la règle
 * « Structure seulement », et les quatre attributs existants, inchangés.
 *
 *   - STRUCTURE_ONLY          : structure validée qui n'a pas ROLE_ARTIST accordé (état D) ;
 *   - STRUCTURE_PENDING       : demande de compte structure sans rôle artiste ni
 *                               structure (état B : à envoyer, envoyée ou refusée) ;
 *   - STRUCTURE_BECOME_ARTIST : « Je suis finalement artiste », avant l'envoi ou
 *                               après un refus, jamais pendant l'examen.
 *
 * Sur le modèle d'AtelierVoterTest : Security::isGranted() est simulé. Il répond à
 * partir des rôles ACCORDÉS au compte, calculés avec la vraie hiérarchie de
 * config/packages/security.yaml (un admin hérite de ROLE_ARTIST et de ROLE_STRUCTURE).
 * Un test qui oublierait cette hiérarchie validerait un voter faux pour les admins.
 */
class StructureVoterTest extends TestCase
{
    private static ?RoleHierarchy $roleHierarchy = null;

    // ─── STRUCTURE_ONLY ─────────────────────────────────────────────────────

    public function testStructureOnlyAccordeAUneStructurePartenaireNonArtiste(): void
    {
        $structure = $this->validatedStructure(['ROLE_STRUCTURE']);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($structure, StructureVoter::STRUCTURE_ONLY));
        // Une structure validée n'est pas « en attente » et ne peut pas redevenir artiste ici.
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($structure, StructureVoter::STRUCTURE_PENDING));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($structure, StructureVoter::STRUCTURE_BECOME_ARTIST));

        // Les autres rôles gardés à la validation (modération, équipe projets) n'y changent rien.
        $moderator = $this->validatedStructure(['ROLE_STRUCTURE', 'ROLE_MODERATOR', 'ROLE_PROJECT']);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($moderator, StructureVoter::STRUCTURE_ONLY));
    }

    public function testStructureOnlyRefuseAUnAdmin(): void
    {
        // Admin avec un profil partenaire : il voit l'espace structure (VIEW_DASHBOARD),
        // mais il hérite de ROLE_ARTIST, donc il n'est pas « structure seulement ».
        $admin = $this->validatedStructure(['ROLE_ADMIN']);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($admin, StructureVoter::STRUCTURE_VIEW_DASHBOARD));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($admin, StructureVoter::STRUCTURE_ONLY));

        // Admin validé comme structure (il garde ROLE_ARTIST tant qu'il est admin, D4).
        $adminStructure = $this->validatedStructure(['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE']);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($adminStructure, StructureVoter::STRUCTURE_ONLY));

        // Admin sans profil d'organisation.
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(['ROLE_ADMIN']), StructureVoter::STRUCTURE_ONLY));
    }

    public function testStructureOnlyRefuseARoleStructureSansProfilPartenaire(): void
    {
        // Rôle posé à la main, sans profil d'organisation (cas anormal : requête 4 de la
        // section « Mise en service » d'ADR-0046).
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(['ROLE_STRUCTURE']), StructureVoter::STRUCTURE_ONLY));

        // Rôle présent mais profil non partenaire, avec une demande en cours (ancien refus
        // après une validation, puis renvoi) : ni « structure seulement », ni « en attente »,
        // puisque ROLE_STRUCTURE est accordé.
        $withoutPartner = $this->user(['ROLE_STRUCTURE']);
        $this->application($withoutPartner);

        self::assertSame('pending', $withoutPartner->getStructureRequestStatus());
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($withoutPartner, StructureVoter::STRUCTURE_ONLY));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($withoutPartner, StructureVoter::STRUCTURE_PENDING));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($withoutPartner, StructureVoter::STRUCTURE_BECOME_ARTIST));
    }

    public function testStructureOnlyRefuseAUneStructureQuiADesRolesArtiste(): void
    {
        // Structure validée avant la migration D10(b) : ROLE_ARTIST encore stocké.
        $legacy = $this->validatedStructure(['ROLE_STRUCTURE', 'ROLE_ARTIST']);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($legacy, StructureVoter::STRUCTURE_ONLY));
    }

    public function testStructureOnlyRefuseAUnArtiste(): void
    {
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(['ROLE_ARTIST']), StructureVoter::STRUCTURE_ONLY));
    }

    public function testVisiteurNObtientAucunDesTroisAttributs(): void
    {
        foreach ([StructureVoter::STRUCTURE_ONLY, StructureVoter::STRUCTURE_PENDING, StructureVoter::STRUCTURE_BECOME_ARTIST] as $attribute) {
            self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(null, $attribute), $attribute);
        }
    }

    // ─── STRUCTURE_PENDING ──────────────────────────────────────────────────

    #[DataProvider('requestStatusProvider')]
    public function testStructurePendingAccordePourChaqueEtatDeDemandeSansRole(string $status): void
    {
        // Inscription « Structure » : rôles stockés vides, marqueur posé.
        $user = $this->pendingOrganisation($status);

        self::assertSame($status, $user->getStructureRequestStatus(), 'Le compte de test doit être dans l\'état voulu.');
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($user, StructureVoter::STRUCTURE_PENDING));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($user, StructureVoter::STRUCTURE_ONLY));
    }

    /**
     * @return iterable<string, array{'to_send'|'pending'|'rejected'}>
     */
    public static function requestStatusProvider(): iterable
    {
        yield 'demande à envoyer' => ['to_send'];
        yield 'demande envoyée'   => ['pending'];
        yield 'demande refusée'   => ['rejected'];
    }

    public function testStructurePendingAccordeSansMarqueurDInscription(): void
    {
        // Demande envoyée par un compte sans rôle qui ne s'était pas inscrit comme
        // structure (membre sans étiquette, ou rôle artiste perdu depuis) : état B aussi.
        $member = $this->user();
        $this->application($member);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($member, StructureVoter::STRUCTURE_PENDING));
    }

    public function testStructurePendingRefuseAUnArtisteQuiCandidate(): void
    {
        // État C : l'artiste garde ses outils jusqu'à la validation (D3).
        $candidate = $this->user(['ROLE_ARTIST']);
        $this->application($candidate);

        self::assertSame('pending', $candidate->getStructureRequestStatus());
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($candidate, StructureVoter::STRUCTURE_PENDING));

        // Même chose après un refus.
        $rejected = $this->user(['ROLE_ARTIST']);
        $this->application($rejected, rejected: true);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($rejected, StructureVoter::STRUCTURE_PENDING));
    }

    public function testStructurePendingRefuseAUnAdmin(): void
    {
        // Un admin hérite de ROLE_ARTIST et de ROLE_STRUCTURE : jamais « en attente ».
        $adminToSend = $this->user(['ROLE_ADMIN'])->setStructureRequestedAt(new \DateTimeImmutable());
        $adminPending = $this->user(['ROLE_ADMIN']);
        $this->application($adminPending);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($adminToSend, StructureVoter::STRUCTURE_PENDING));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($adminPending, StructureVoter::STRUCTURE_PENDING));
    }

    public function testStructurePendingRefuseSansDemande(): void
    {
        // Membre sans rôle et sans demande (compte ancien ou équipe projets).
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(), StructureVoter::STRUCTURE_PENDING));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(['ROLE_PROJECT']), StructureVoter::STRUCTURE_PENDING));

        // Compte anonymisé : getStructureRequestStatus() vaut null, même avec le marqueur.
        $anonymized = $this->pendingOrganisation('to_send');
        $anonymized->setAnonymizedAt(new \DateTime());

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($anonymized, StructureVoter::STRUCTURE_PENDING));
    }

    // ─── STRUCTURE_BECOME_ARTIST ────────────────────────────────────────────

    public function testJeSuisFinalementArtistePossibleAvantEnvoiEtApresRefus(): void
    {
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->pendingOrganisation('to_send'), StructureVoter::STRUCTURE_BECOME_ARTIST));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($this->pendingOrganisation('rejected'), StructureVoter::STRUCTURE_BECOME_ARTIST));
    }

    public function testJeSuisFinalementArtisteRefusePendantLExamen(): void
    {
        // Demande envoyée : l'équipe l'examine, le bouton n'est pas proposé (D5).
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->pendingOrganisation('pending'), StructureVoter::STRUCTURE_BECOME_ARTIST));
    }

    public function testJeSuisFinalementArtisteRefuseAUnArtisteOuUnAdmin(): void
    {
        // Artiste dont la demande a été refusée : il est déjà artiste.
        $artist = $this->user(['ROLE_ARTIST']);
        $this->application($artist, rejected: true);

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($artist, StructureVoter::STRUCTURE_BECOME_ARTIST));

        // Admin avec le marqueur d'inscription : jamais concerné.
        $admin = $this->user(['ROLE_ADMIN'])->setStructureRequestedAt(new \DateTimeImmutable());

        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($admin, StructureVoter::STRUCTURE_BECOME_ARTIST));

        // Membre sans demande : rien à abandonner.
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(), StructureVoter::STRUCTURE_BECOME_ARTIST));
    }

    // ─── Attributs existants (comportement inchangé) ────────────────────────

    public function testAttributsExistantsInchanges(): void
    {
        $structure = $this->validatedStructure(['ROLE_STRUCTURE']);
        $pending   = $this->pendingOrganisation('pending');
        $artist    = $this->user(['ROLE_ARTIST']);
        $admin     = $this->user(['ROLE_ADMIN']);

        // Tableau de bord et auto-publication : rôle structure ET profil partenaire.
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($structure, StructureVoter::STRUCTURE_VIEW_DASHBOARD));
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($structure, StructureVoter::STRUCTURE_PUBLISH_RESOURCE));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($pending, StructureVoter::STRUCTURE_VIEW_DASHBOARD));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($this->user(['ROLE_STRUCTURE']), StructureVoter::STRUCTURE_PUBLISH_RESOURCE));

        // Validation des demandes : admin seulement.
        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($admin, StructureVoter::STRUCTURE_ACTIVATE));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote($structure, StructureVoter::STRUCTURE_ACTIVATE));

        // Formulaire de demande : tout compte connecté, artistes compris (D7).
        foreach ([$structure, $pending, $artist, $admin, $this->user()] as $user) {
            self::assertSame(VoterInterface::ACCESS_GRANTED, $this->vote($user, StructureVoter::STRUCTURE_REGISTER));
        }
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->vote(null, StructureVoter::STRUCTURE_REGISTER));
    }

    public function testAutreAttributIgnore(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter(null)->vote(new NullToken(), null, ['MATCHING_FORM']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter($this->user())->vote($this->token($this->user()), null, ['ROLE_STRUCTURE']));
    }

    // ─── Fabriques et doubles ───────────────────────────────────────────────

    /**
     * Vote du StructureVoter pour le compte donné (null : visiteur non connecté).
     */
    private function vote(?User $user, string $attribute): int
    {
        $token = $user !== null ? $this->token($user) : new NullToken();

        return $this->voter($user)->vote($token, null, [$attribute]);
    }

    /**
     * Voter dont Security::isGranted() répond selon les rôles ACCORDÉS au compte.
     */
    private function voter(?User $user): StructureVoter
    {
        $granted = $user !== null ? self::grantedRoles($user->getRoles()) : [];

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => in_array($attribute, $granted, true),
        );

        return new StructureVoter($security);
    }

    private function token(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    /**
     * Rôles accordés par la hiérarchie de config/packages/security.yaml (lue une fois),
     * comme le fait le RoleHierarchyVoter de Symfony.
     *
     * @param list<string> $roles rôles du jeton (stockés + ROLE_USER)
     *
     * @return list<string>
     */
    private static function grantedRoles(array $roles): array
    {
        if (self::$roleHierarchy === null) {
            /** @var array{security: array{role_hierarchy: array<string, list<string>>}} $config */
            $config = Yaml::parseFile(dirname(__DIR__, 4) . '/config/packages/security.yaml');
            self::$roleHierarchy = new RoleHierarchy($config['security']['role_hierarchy']);
        }

        return array_values(self::$roleHierarchy->getReachableRoleNames($roles));
    }

    /**
     * @param list<string> $roles rôles stockés
     */
    private function user(array $roles = []): User
    {
        return (new User())->setEmail('compte@test.fr')->setRoles($roles);
    }

    /**
     * Inscription « Structure » (rôles vides, marqueur posé) dans l'état demandé.
     *
     * @param 'to_send'|'pending'|'rejected' $status
     */
    private function pendingOrganisation(string $status): User
    {
        $user = $this->user()->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
        if ($status !== 'to_send') {
            $this->application($user, rejected: $status === 'rejected');
        }

        return $user;
    }

    /**
     * Structure validée par l'équipe : profil partenaire, rôles stockés donnés.
     *
     * @param list<string> $roles
     */
    private function validatedStructure(array $roles): User
    {
        $user = $this->user($roles);
        $this->application($user)
            ->setIsStructurePartner(true)
            ->setStructureActivatedAt(new \DateTime('-1 day'));

        return $user;
    }

    /**
     * Demande envoyée il y a 3 jours, refusée hier si $rejected. Les deux côtés de la
     * relation sont posés : setUser() d'abord, puis User::setOrganizationProfile().
     */
    private function application(User $user, bool $rejected = false): OrganizationProfile
    {
        $profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Structure test')
            ->setStructureApplicationAt(new \DateTime('-3 days'))
            ->setStructureRejectedAt($rejected ? new \DateTimeImmutable('-1 day') : null);
        $user->setOrganizationProfile($profile);

        return $profile;
    }
}
