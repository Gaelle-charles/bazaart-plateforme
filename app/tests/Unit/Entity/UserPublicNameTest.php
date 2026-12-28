<?php

declare(strict_types=1);

namespace App\Tests\Unit\Entity;

use App\Entity\ArtistProfile;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * UserPublicNameTest — le nom sous lequel un membre apparaît au forum.
 *
 * Règle (décision de Gaëlle) : jamais l'e-mail, même en partie. On prend le
 * nom d'affichage de l'artiste, sinon le nom de la structure, sinon le prénom.
 * Un compte supprimé apparaît comme « Compte supprimé ».
 *
 * Tests unitaires purs : de vraies entités, ni base ni kernel.
 */
#[CoversClass(User::class)]
final class UserPublicNameTest extends TestCase
{
    public function testArtiste_AfficheSonNomDAffichage(): void
    {
        $user = $this->makeUser('kemi.adeola@exemple.test', 'Kemi');
        $user->setArtistProfile((new ArtistProfile())->setDisplayName('Kemi Adéola'));

        $this->assertSame('Kemi Adéola', $user->getPublicName());
    }

    public function testStructure_AfficheLeNomDeLOrganisation(): void
    {
        $user = $this->makeUser('contact@lakou.exemple.test', 'Awa');
        $organization = (new OrganizationProfile())->setUser($user)->setName('Collectif Lakou');
        $user->setOrganizationProfile($organization);

        $this->assertSame('Collectif Lakou', $user->getPublicName());
    }

    public function testMembreSansProfil_AfficheSonPrenom(): void
    {
        $user = $this->makeUser('awa.diallo@exemple.test', 'Awa');

        $this->assertSame('Awa', $user->getPublicName());
    }

    public function testNomDAffichageVide_PasseAuPrenom(): void
    {
        $user = $this->makeUser('sena@exemple.test', 'Sena');
        $user->setArtistProfile((new ArtistProfile())->setDisplayName('   '));

        $this->assertSame('Sena', $user->getPublicName());
    }

    public function testAncienCompteSansPrenom_AfficheMembre(): void
    {
        $user = $this->makeUser('ancien.compte@exemple.test', null);

        $this->assertSame('Membre', $user->getPublicName());
    }

    public function testCompteSupprime_AfficheCompteSupprime(): void
    {
        $user = $this->makeUser('anonymise_42@bazaart-deleted.fr', 'Kemi');
        $user->setArtistProfile((new ArtistProfile())->setDisplayName('Kemi Adéola'));
        $user->setAnonymizedAt(new \DateTime());

        $this->assertSame('Compte supprimé', $user->getPublicName());
    }

    /**
     * Dans aucun cas le nom public ne reprend l'e-mail, même la partie
     * avant le « @ ».
     */
    public function testNomPublic_NeReprendJamaisLEMail(): void
    {
        $user = $this->makeUser('awa.diallo@exemple.test', null);

        $this->assertStringNotContainsString('awa.diallo', $user->getPublicName());
        $this->assertStringNotContainsString('@', $user->getPublicName());
    }

    private function makeUser(string $email, ?string $firstName): User
    {
        return (new User())
            ->setEmail($email)
            ->setPassword('hash-de-test')
            ->setFirstName($firstName);
    }
}
