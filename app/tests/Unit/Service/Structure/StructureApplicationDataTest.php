<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\DTO\Structure\StructureApplicationData;
use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Enum\StructureType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * StructureApplicationData (ADR-0044, §9, D8) : lecture et validation du
 * formulaire de demande de compte structure, et de la modification du profil
 * d'une structure validée.
 *
 * Une règle par test, avec le message exact affiché à la personne : un message
 * changé par erreur, ou une règle qui laisse passer une saisie trop longue
 * (erreur 500 au flush), doit faire échouer ces tests.
 */
class StructureApplicationDataTest extends TestCase
{
    /** Message d'une saisie qui n'est pas de l'UTF-8 valide (requête fabriquée). */
    private const string UNREADABLE_INPUT_ERROR = 'Le formulaire contient des caractères non reconnus. Merci de corriger votre saisie.';

    // ─── Formulaire complet ─────────────────────────────────────────────────

    public function testFormulaireCompletEstLuEtValide(): void
    {
        $data = $this->form([
            'name'         => '  Association Les Arts Vivants  ',
            'contactEmail' => ' contact@arts-vivants.fr ',
            'siret'        => ' 123 456 789 01234 ',
            'description'  => '  Résidences et ateliers pour les artistes de la Caraïbe.  ',
            'websiteUrl'   => ' https://www.arts-vivants.fr ',
            'location'     => ' Fort-de-France ',
        ]);

        self::assertSame([], $data->validate(false));
        self::assertSame('Association Les Arts Vivants', $data->name);
        self::assertSame(StructureType::Association, $data->structureType);
        self::assertSame('contact@arts-vivants.fr', $data->contactEmail);
        self::assertSame('123 456 789 01234', $data->siret, 'Le SIRET est gardé tel que saisi : setSiret() le nettoie.');
        self::assertSame('Résidences et ateliers pour les artistes de la Caraïbe.', $data->description);
        self::assertSame('https://www.arts-vivants.fr', $data->websiteUrl);
        self::assertSame('Fort-de-France', $data->location);
        self::assertFalse($data->conversionConsent);
    }

    public function testChampsFacultatifsVidesDeviennentNull(): void
    {
        $data = $this->form(['siret' => '   ', 'description' => '', 'websiteUrl' => '  ', 'location' => '']);

        self::assertSame([], $data->validate(false));
        self::assertNull($data->siret);
        self::assertNull($data->description);
        self::assertNull($data->websiteUrl);
        self::assertNull($data->location);
    }

    // ─── Nom ────────────────────────────────────────────────────────────────

    public function testNomVideEstRefuse(): void
    {
        // Un nom fait seulement d'espaces compte comme vide (trim).
        self::assertSame(['Le nom de la structure est obligatoire.'], $this->form(['name' => '   '])->validate(false));
    }

    public function testNomDePlusDe200CaracteresEstRefuse(): void
    {
        self::assertSame(
            ['Le nom de la structure ne peut pas dépasser 200 caractères.'],
            $this->form(['name' => str_repeat('a', 201)])->validate(false),
        );

        // La limite compte des caractères, pas des octets : 200 « é » passent (400 octets).
        self::assertSame([], $this->form(['name' => str_repeat('é', 200)])->validate(false));
    }

    // ─── Type de structure ──────────────────────────────────────────────────

    public function testTypeAbsentEstRefuse(): void
    {
        $data = $this->form(['structureType' => '']);

        self::assertNull($data->structureType);
        self::assertSame(['Choisissez le type de votre structure.'], $data->validate(false));
    }

    public function testTypeInconnuEstRefuse(): void
    {
        // Formulaire trafiqué : un message précis, et pas « Choisissez… » en plus.
        $data = $this->form(['structureType' => 'banque']);

        self::assertNull($data->structureType);
        self::assertSame(['Ce type de structure n\'existe pas.'], $data->validate(false));
    }

    public function testChaqueTypeDeLaListeEstAccepte(): void
    {
        foreach (StructureType::cases() as $type) {
            $data = $this->form(['structureType' => $type->value]);

            self::assertSame($type, $data->structureType);
            self::assertSame([], $data->validate(false), $type->value);
        }
    }

    // ─── Email de contact ───────────────────────────────────────────────────

    public function testEmailDeContactVideEstRefuse(): void
    {
        self::assertSame(
            ['L\'adresse email de contact est obligatoire.'],
            $this->form(['contactEmail' => '  '])->validate(false),
        );
    }

    #[DataProvider('invalidEmailProvider')]
    public function testEmailDeContactInvalideEstRefuse(string $email): void
    {
        self::assertSame(
            ['L\'adresse email de contact n\'est pas valide.'],
            $this->form(['contactEmail' => $email])->validate(false),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidEmailProvider(): iterable
    {
        yield 'sans domaine'     => ['contact@'];
        yield 'sans arobase'     => ['contact.arts-vivants.fr'];
        yield 'domaine sans point' => ['contact@arts-vivants'];
    }

    public function testEmailDeContactDePlusDe180CaracteresEstRefuse(): void
    {
        // Adresse au bon format (étiquettes de domaine de 60 caractères), mais trop
        // longue pour la colonne VARCHAR(180) : 187 caractères.
        $email = 'a@' . str_repeat('b', 60) . '.' . str_repeat('c', 60) . '.' . str_repeat('d', 60) . '.fr';
        self::assertSame(187, mb_strlen($email));
        self::assertNotFalse(filter_var($email, FILTER_VALIDATE_EMAIL), 'Le format seul doit être accepté : c\'est la longueur qui est refusée.');

        self::assertSame(['L\'adresse email de contact n\'est pas valide.'], $this->form(['contactEmail' => $email])->validate(false));
    }

    // ─── SIRET ──────────────────────────────────────────────────────────────

    public function testSiretAvecEspacesEstAccepte(): void
    {
        self::assertSame([], $this->form(['siret' => '123 456 789 01234'])->validate(false));
        self::assertSame([], $this->form(['siret' => '123-456-789-01234'])->validate(false));
    }

    public function testSiretTropCourtEstRefuse(): void
    {
        self::assertSame(
            ['Le numéro SIRET doit contenir exactement 14 chiffres.'],
            $this->form(['siret' => '123'])->validate(false),
        );
        // 15 chiffres : refusé aussi (la colonne fait 14 caractères).
        self::assertSame(
            ['Le numéro SIRET doit contenir exactement 14 chiffres.'],
            $this->form(['siret' => '123456789012345'])->validate(false),
        );
    }

    // ─── Description ────────────────────────────────────────────────────────

    public function testDescriptionDePlusDe5000CaracteresEstRefusee(): void
    {
        self::assertSame(
            ['La description ne peut pas dépasser 5 000 caractères.'],
            $this->form(['description' => str_repeat('a', 5001)])->validate(false),
        );
        self::assertSame([], $this->form(['description' => str_repeat('a', 5000)])->validate(false));
    }

    // ─── Site web ───────────────────────────────────────────────────────────

    public function testUrlSansSchemaEstNormalisee(): void
    {
        $data = $this->form(['websiteUrl' => 'www.mastructure.fr']);

        self::assertSame('https://www.mastructure.fr', $data->websiteUrl);
        self::assertSame([], $data->validate(false));
    }

    #[DataProvider('dangerousUrlProvider')]
    public function testUrlDangereuseEstRefusee(string $url): void
    {
        // Le lien est affiché comme un <a href> : seuls http et https passent.
        self::assertSame(
            ['L\'adresse du site web ne ressemble pas à une adresse web (exemple : https://www.mastructure.fr).'],
            $this->form(['websiteUrl' => $url])->validate(false),
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function dangerousUrlProvider(): iterable
    {
        yield 'javascript:'                 => ['javascript:alert(1)'];
        yield 'javascript:// avec majuscules' => ['JavaScript://commentaire%0Aalert(1)'];
        yield 'data:'                       => ['data:text/html,<script>alert(1)</script>'];
        yield 'ftp://'                      => ['ftp://www.mastructure.fr'];
    }

    public function testUrlDePlusDe255CaracteresEstRefusee(): void
    {
        // Adresse valide de 256 caractères : un de trop pour la colonne VARCHAR(255).
        $url = 'https://www.mastructure.fr/' . str_repeat('a', 256 - 27);
        self::assertSame(256, mb_strlen($url));

        self::assertSame(
            ['L\'adresse du site web ne peut pas dépasser 255 caractères.'],
            $this->form(['websiteUrl' => $url])->validate(false),
        );
    }

    // ─── Localisation ───────────────────────────────────────────────────────

    public function testLocalisationDePlusDe150CaracteresEstRefusee(): void
    {
        self::assertSame(
            ['La localisation ne peut pas dépasser 150 caractères.'],
            $this->form(['location' => str_repeat('a', 151)])->validate(false),
        );
        self::assertSame([], $this->form(['location' => str_repeat('a', 150)])->validate(false));
    }

    // ─── Encodage de la saisie ──────────────────────────────────────────────

    /**
     * Une saisie qui n'est pas de l'UTF-8 valide (requête fabriquée : un navigateur
     * envoie toujours de l'UTF-8 depuis une page UTF-8) doit être refusée par
     * validate(). Sinon, PostgreSQL la refuse au flush() (SQLSTATE 22021, « invalid
     * byte sequence for encoding UTF8 ») : erreur 500 au lieu d'un message. L'octet
     * NUL est refusé aussi : pdo_pgsql couperait la valeur sans rien dire.
     *
     * @param array<string, string> $fields
     */
    #[DataProvider('unreadableInputProvider')]
    public function testSaisieIllisibleEstRefusee(array $fields): void
    {
        self::assertSame([self::UNREADABLE_INPUT_ERROR], $this->form($fields)->validate(false));
    }

    /**
     * @return iterable<string, array{array<string, string>}>
     */
    public static function unreadableInputProvider(): iterable
    {
        yield 'nom avec un octet 0xFF'           => [['name' => "Asso \xFF"]];
        yield 'description avec un octet 0xFE'   => [['description' => "x\xFE"]];
        // « à » coupé après son premier octet.
        yield 'localisation coupée'              => [['location' => "Pointe-\xC3"]];
        // « / » écrit sur deux octets : forme interdite par la norme UTF-8.
        yield 'nom avec une séquence trop longue' => [['name' => "Asso \xC0\xAF"]];
        // Demi-codet UTF-16 (U+D800), interdit en UTF-8.
        yield 'nom avec un demi-codet'           => [['name' => "Asso \xED\xA0\x80"]];
        yield 'nom avec un octet NUL'            => [['name' => "Asso\0Nom"]];
        // 14 chiffres une fois l'octet retiré : seul l'encodage est en cause.
        yield 'SIRET avec un octet NUL'          => [['siret' => "1234567\x008901234"]];
    }

    public function testSaisieIllisibleDansPlusieursChampsDonneUnSeulMessage(): void
    {
        // Le message n'apparaît qu'une fois, même si plusieurs champs sont touchés.
        self::assertSame(
            [self::UNREADABLE_INPUT_ERROR],
            $this->form(['name' => "Asso \xFF", 'description' => "x\xFE", 'location' => "Pointe-\xC3"])->validate(false),
        );
    }

    public function testSaisieIllisibleNEmpechePasLesAutresControles(): void
    {
        // Les autres règles continuent : toutes les erreurs sont rendues en une fois.
        self::assertSame(
            [
                self::UNREADABLE_INPUT_ERROR,
                'Choisissez le type de votre structure.',
                'L\'adresse email de contact est obligatoire.',
            ],
            $this->form(['name' => "Asso \xFF", 'structureType' => '', 'contactEmail' => ''])->validate(false),
        );
    }

    public function testAccentsEtEmojisSontAcceptes(): void
    {
        // Contrôle inverse : de l'UTF-8 valide, accents, créole et emoji compris, passe.
        $data = $this->form([
            'name'        => 'Lékòl Kréyòl 🎭',
            'description' => 'Ateliers de conte en créole, à Pointe-à-Pitre.',
            'location'    => 'Trois-Îlets',
        ]);

        self::assertSame([], $data->validate(false));
    }

    // ─── Case de conversion (D7) ────────────────────────────────────────────

    public function testCaseDeConversionExigeeSeulementSiDemandee(): void
    {
        $message = 'Cochez la case pour confirmer que ce compte ne sera plus un compte artiste si votre demande est acceptée.';

        // Compte artiste, case non cochée : refus.
        self::assertSame([$message], $this->form()->validate(true));

        // Compte sans rôle artiste (inscription « Structure ») : la case n'est pas demandée.
        self::assertSame([], $this->form()->validate(false));

        // Case cochée : accepté.
        $checked = $this->form(['conversionConsent' => '1']);

        self::assertTrue($checked->conversionConsent);
        self::assertSame([], $checked->validate(true));
    }

    // ─── Plusieurs erreurs à la fois ────────────────────────────────────────

    public function testToutesLesErreursSontRenduesEnUneFois(): void
    {
        $errors = $this->form(['name' => '', 'structureType' => '', 'contactEmail' => '', 'siret' => '12'])->validate(true);

        self::assertSame([
            'Le nom de la structure est obligatoire.',
            'Choisissez le type de votre structure.',
            'L\'adresse email de contact est obligatoire.',
            'Le numéro SIRET doit contenir exactement 14 chiffres.',
            'Cochez la case pour confirmer que ce compte ne sera plus un compte artiste si votre demande est acceptée.',
        ], $errors);
    }

    // ─── Pré-remplissage et recopie dans le profil ──────────────────────────

    public function testFromProfileNullDonneUnFormulaireVide(): void
    {
        $data = StructureApplicationData::fromProfile(null);

        self::assertSame('', $data->name);
        self::assertNull($data->structureType);
        self::assertSame('', $data->contactEmail);
        self::assertNull($data->siret);
        self::assertNull($data->description);
        self::assertNull($data->websiteUrl);
        self::assertNull($data->location);
        self::assertFalse($data->conversionConsent);
    }

    public function testFromProfileReprendLeProfilExistant(): void
    {
        // Renvoi après refus : le formulaire est prérempli avec la demande refusée.
        $profile = (new OrganizationProfile())
            ->setUser((new User())->setEmail('structure@test.fr'))
            ->setName('Galerie Moderna')
            ->setStructureType(StructureType::Gallery)
            ->setSiret('123 456 789 01234')
            ->setDescription('Galerie d\'art contemporain.')
            ->setWebsiteUrl('https://galerie-moderna.fr')
            ->setLocation('Pointe-à-Pitre');

        $data = StructureApplicationData::fromProfile($profile);

        self::assertSame('Galerie Moderna', $data->name);
        self::assertSame(StructureType::Gallery, $data->structureType);
        self::assertSame('', $data->contactEmail, 'Un email de contact absent devient une chaîne vide (champ obligatoire à remplir).');
        self::assertSame('12345678901234', $data->siret);
        self::assertSame('Galerie d\'art contemporain.', $data->description);
        self::assertSame('https://galerie-moderna.fr', $data->websiteUrl);
        self::assertSame('Pointe-à-Pitre', $data->location);
        self::assertFalse($data->conversionConsent, 'La case de conversion n\'est jamais pré-cochée.');
    }

    public function testApplyToRecopieLesChampsDansLeProfil(): void
    {
        $profile = (new OrganizationProfile())
            ->setUser((new User())->setEmail('structure@test.fr'))
            ->setName('Ancien nom')
            ->setLocation('Ancienne ville')
            ->setLogoPath('uploads/logos/logo_ancien.png')
            ->setStructureApplicationAt(new \DateTime('-3 days'));
        $applicationAt = $profile->getStructureApplicationAt();

        $data = $this->form([
            'name'          => 'Coopérative Kréyol',
            'structureType' => StructureType::Cooperative->value,
            'siret'         => '123 456 789 01234',
            'websiteUrl'    => 'kreyol.coop',
            'location'      => '',
        ]);
        self::assertSame([], $data->validate(false));

        $data->applyTo($profile);

        self::assertSame('Coopérative Kréyol', $profile->getName());
        self::assertSame(StructureType::Cooperative, $profile->getStructureType());
        self::assertSame('contact@arts-vivants.fr', $profile->getContactEmail());
        self::assertSame('12345678901234', $profile->getSiret(), 'setSiret() ne garde que les chiffres.');
        self::assertNull($profile->getDescription());
        self::assertSame('https://kreyol.coop', $profile->getWebsiteUrl());
        self::assertNull($profile->getLocation(), 'Un champ vidé efface l\'ancienne valeur.');

        // Ni le logo ni les dates de la demande : ces décisions restent dans les services.
        self::assertSame('uploads/logos/logo_ancien.png', $profile->getLogoPath());
        self::assertSame($applicationAt, $profile->getStructureApplicationAt());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertFalse($profile->isStructurePartner());
    }

    // ─── Fabrique ───────────────────────────────────────────────────────────

    /**
     * Formulaire envoyé en POST : un formulaire complet et valide, modifié par $fields.
     *
     * @param array<string, string> $fields
     */
    private function form(array $fields = []): StructureApplicationData
    {
        $post = $fields + [
            'name'          => 'Association Les Arts Vivants',
            'structureType' => StructureType::Association->value,
            'contactEmail'  => 'contact@arts-vivants.fr',
            'siret'         => '',
            'description'   => '',
            'websiteUrl'    => '',
            'location'      => '',
        ];

        return StructureApplicationData::fromRequest(new Request(request: $post));
    }
}
