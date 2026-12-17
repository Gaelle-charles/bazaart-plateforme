<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Atelier;

use App\Entity\OpportunityApplication;
use App\Entity\User;
use App\Security\Voter\AtelierVoter;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\Voter\VoterInterface;

/**
 * AtelierVoter (ADR-0040 lot 1) : l'atelier est réservé aux artistes, et une
 * candidature ne se modifie que par la personne qui l'a créée.
 */
class AtelierVoterTest extends TestCase
{
    public function testOnlyArtistsHaveAccess(): void
    {
        $user = $this->userWithId(1);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter(true)->vote($this->token($user), null, [AtelierVoter::ACCESS]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter(false)->vote($this->token($user), null, [AtelierVoter::ACCESS]));
    }

    public function testOnlyTheOwnerCanEditAnApplication(): void
    {
        $owner       = $this->userWithId(1);
        $application = new OpportunityApplication($owner);

        self::assertSame(VoterInterface::ACCESS_GRANTED, $this->voter(true)->vote($this->token($owner), $application, [AtelierVoter::EDIT]));
        self::assertSame(VoterInterface::ACCESS_DENIED, $this->voter(true)->vote($this->token($this->userWithId(2)), $application, [AtelierVoter::EDIT]));
    }

    public function testOtherAttributesAreIgnored(): void
    {
        self::assertSame(VoterInterface::ACCESS_ABSTAIN, $this->voter(true)->vote($this->token($this->userWithId(1)), null, ['PROJECT_EDIT']));
    }

    private function voter(bool $isArtist): AtelierVoter
    {
        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn($isArtist);

        return new AtelierVoter($security);
    }

    private function token(User $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }

    private function userWithId(int $id): User
    {
        $user = (new User())->setEmail('artiste' . $id . '@test.fr');
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $id);

        return $user;
    }
}
