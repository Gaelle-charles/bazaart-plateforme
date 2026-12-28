<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Security\Voter\MatchingVoter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\NullToken;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;
use Symfony\Component\Security\Core\Role\RoleHierarchy;
use Symfony\Component\Yaml\Yaml;

/**
 * MatchingVoter (ADR-0044, section 4.3) : la matrice des droits, ligne par ligne.
 *
 *   - MATCHING_VIEW : consulter ses matchs (artistes et admins, comportement inchangé) ;
 *   - MATCHING_FORM : remplir le formulaire de matching et l'onboarding, qui donnent
 *     ROLE_ARTIST. Refusé aux structures validées et aux demandes de compte structure,
 *     pour que ces écrans ne transforment jamais une structure en artiste.
 *
 * Comme dans StructureVoterTest, Security::isGranted() est simulé à partir des rôles
 * ACCORDÉS, calculés avec la vraie hiérarchie de config/packages/security.yaml.
 */
class MatchingVoterTest extends TestCase
{
    private static ?RoleHierarchy $roleHierarchy = null;

    /**
     * Une ligne de la matrice de la section 4.3 par jeu de données.
     */
    #[DataProvider('matrixProvider')]
    public function testMatriceDesDroits(?User $user, bool $canView, bool $canFillForm): void
    {
        self::assertSame(
            $canView ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $this->vote($user, MatchingVoter::MATCHING_VIEW),
            'MATCHING_VIEW',
        );
        self::assertSame(
            $canFillForm ? VoterInterface::ACCESS_GRANTED : VoterInterface::ACCESS_DENIED,
            $this->vote($user, MatchingVoter::MATCHING_FORM),
            'MATCHING_FORM',
        );
    }

    /**
     * @return iterable<string, array{?User, bool, bool}>
     */
    public static function matrixProvider(): iterable
    {
        // [compte (null : visiteur), MATCHING_VIEW accordé, MATCHING_FORM accordé]
        yield 'admin'                                               => [self::user(['ROLE_ADMIN']), true, true];
        yield 'admin avec une demande de structure envoyée'           => [self::withApplication(self::user(['ROLE_ADMIN'])), true, true];
        yield 'artiste (état A)'                                      => [self::user(['ROLE_ARTIST']), true, true];
        yield 'artiste qui candidate (état C)'                        => [self::withApplication(self::user(['ROLE_ARTIST'])), true, true];
        yield 'artiste dont la demande a été refusée (état C)'        => [self::withApplication(self::user(['ROLE_ARTIST']), rejected: true), true, true];
        yield 'structure validée (état D)'                            => [self::validatedStructure(), false, false];
        yield 'demande à envoyer (état B)'                            => [self::organisationSignup(), false, false];
        yield 'demande en attente (état B)'                           => [self::withApplication(self::organisationSignup()), false, false];
        yield 'demande refusée (état B)'                              => [self::withApplication(self::organisationSignup(), rejected: true), false, false];
        yield 'membre sans rôle et sans demande (avant migration)'    => [self::user(), false, true];
        yield 'membre de l\'équipe projets sans rôle artiste'         => [self::user(['ROLE_PROJECT']), false, true];
        yield 'visiteur'                                              => [null, false, false];
    }

    public function testAutreAttributAbstention(): void
    {
        $artist = self::user(['ROLE_ARTIST']);

        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter($artist)->vote($this->token($artist), null, ['STRUCTURE_ONLY']));
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter(null)->vote(new NullToken(), null, ['ATELIER_ACCESS']));
    }

    // ─── Fabriques et doubles ───────────────────────────────────────────────

    /**
     * Vote du MatchingVoter pour le compte donné (null : visiteur non connecté).
     */
    private function vote(?User $user, string $attribute): int
    {
        $token = $user !== null ? $this->token($user) : new NullToken();

        return $this->voter($user)->vote($token, null, [$attribute]);
    }

    /**
     * Voter dont Security::isGranted() répond selon les rôles ACCORDÉS au compte.
     */
    private function voter(?User $user): MatchingVoter
    {
        $granted = $user !== null ? self::grantedRoles($user->getRoles()) : [];

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturnCallback(
            static fn (mixed $attribute): bool => in_array($attribute, $granted, true),
        );

        return new MatchingVoter($security);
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
    private static function user(array $roles = []): User
    {
        return (new User())->setEmail('compte@test.fr')->setRoles($roles);
    }

    /** Inscription « Structure » : rôles stockés vides, marqueur posé. */
    private static function organisationSignup(): User
    {
        return self::user()->setStructureRequestedAt(new \DateTimeImmutable('-5 days'));
    }

    /** Structure validée : ROLE_STRUCTURE seul et profil partenaire. */
    private static function validatedStructure(): User
    {
        $user = self::user(['ROLE_STRUCTURE']);
        self::profileFor($user)
            ->setStructureApplicationAt(new \DateTime('-3 days'))
            ->setIsStructurePartner(true);

        return $user;
    }

    /** Demande envoyée il y a 3 jours, refusée hier si $rejected. */
    private static function withApplication(User $user, bool $rejected = false): User
    {
        self::profileFor($user)
            ->setStructureApplicationAt(new \DateTime('-3 days'))
            ->setStructureRejectedAt($rejected ? new \DateTimeImmutable('-1 day') : null);

        return $user;
    }

    /**
     * Profil d'organisation relié au compte : setUser() d'abord, puis
     * User::setOrganizationProfile() (qui lit getUser()).
     */
    private static function profileFor(User $user): OrganizationProfile
    {
        $profile = (new OrganizationProfile())->setUser($user)->setName('Structure test');
        $user->setOrganizationProfile($profile);

        return $profile;
    }
}
