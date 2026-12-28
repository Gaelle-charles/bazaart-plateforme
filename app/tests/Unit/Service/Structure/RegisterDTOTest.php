<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\DTO\RegisterDTO;
use App\Enum\SignupProfileType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * RegisterDTO : choix « Artiste » ou « Structure » sur la page d'inscription
 * (champ caché profile_type, ADR-0044, D1).
 *
 * Le libellé affiché dit « Structure », la valeur envoyée reste 'organisation'.
 * Liste blanche : seule la valeur exacte 'organisation' donne le choix structure.
 * Tout le reste (absence, 'artiste', valeur inconnue, tableau…) donne « Artiste »,
 * le défaut d'ADR-0029 : une erreur ici créerait un compte sans ROLE_ARTIST.
 */
class RegisterDTOTest extends TestCase
{
    /**
     * @param array<string, mixed> $extra champs ajoutés au formulaire valide
     */
    #[DataProvider('artistProvider')]
    public function testChoixArtisteParDefaut(array $extra): void
    {
        $dto = RegisterDTO::fromArray($extra + self::validForm());

        self::assertNotNull($dto);
        self::assertSame(SignupProfileType::Artist, $dto->profileType);
        // Le nom d'artiste saisi est gardé pour un artiste.
        self::assertSame('Camille M.', $dto->displayName);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function artistProvider(): iterable
    {
        yield 'profile_type absent'                 => [[]];
        yield 'artiste'                             => [['profile_type' => 'artiste']];
        yield 'valeur inconnue'                     => [['profile_type' => 'admin']];
        yield 'majuscule (pas la valeur exacte)'    => [['profile_type' => 'Organisation']];
        yield 'chaîne vide'                         => [['profile_type' => '']];
        yield 'null'                                => [['profile_type' => null]];
        yield 'tableau (profile_type[]=organisation)' => [['profile_type' => ['organisation']]];
        yield 'nombre'                              => [['profile_type' => 1]];
    }

    public function testChoixOrganisationIgnoreLeNomDArtiste(): void
    {
        $dto = RegisterDTO::fromArray(['profile_type' => 'organisation'] + self::validForm());

        self::assertNotNull($dto);
        self::assertSame(SignupProfileType::Organisation, $dto->profileType);
        // Champ masqué pour une structure : une valeur envoyée quand même est ignorée.
        self::assertNull($dto->displayName);

        // Les autres champs sont lus comme pour un artiste.
        self::assertSame('Camille', $dto->firstName);
        self::assertSame('Martin', $dto->lastName);
        self::assertSame('camille@test.fr', $dto->email);
        self::assertTrue($dto->isEmailValid());
        self::assertTrue($dto->isPasswordStrong());
        self::assertTrue($dto->doPasswordsMatch());
    }

    public function testChoixOrganisationNeDispensePasDesChampsObligatoires(): void
    {
        $form = ['profile_type' => 'organisation'] + self::validForm();
        unset($form['first_name']);

        self::assertNull(RegisterDTO::fromArray($form));
    }

    public function testConstructeurDonneArtisteParDefaut(): void
    {
        // Les appels existants (sans le nouvel argument) gardent le comportement d'avant.
        $dto = new RegisterDTO('Camille', 'Martin', 'camille@test.fr', 'TestPass12!', 'TestPass12!');

        self::assertSame(SignupProfileType::Artist, $dto->profileType);
    }

    /**
     * Formulaire d'inscription complet et valide, sans profile_type.
     *
     * @return array<string, mixed>
     */
    private static function validForm(): array
    {
        return [
            'first_name'       => 'Camille',
            'last_name'        => 'Martin',
            'email'            => 'camille@test.fr',
            'password'         => 'TestPass12!',
            'confirm_password' => 'TestPass12!',
            'display_name'     => ' Camille M. ',
        ];
    }
}
