<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * État d'une demande de compte structure et stockage des rôles (ADR-0046, §2).
 *
 * Calculs purs sur les entités (aucune base de données) :
 *   - User::getStructureRequestStatus() : null, 'to_send', 'pending' ou 'rejected' ;
 *   - User::isAddressedAsStructure() : « vous » ou « tu » dans les emails envoyés
 *     sans compte connecté (confirmation d'adresse) ;
 *   - OrganizationProfile::getStructureApplicationStatus() : null, 'pending',
 *     'rejected' ou 'approved' ;
 *   - User::setRoles() / getRoles() / getStoredRoles() : toujours des listes, et
 *     jamais ROLE_USER dans les rôles stockés renvoyés.
 *
 * Ces états pilotent les voters, les redirections après connexion et les écrans
 * de /structure/register : une erreur ici enverrait un compte au mauvais endroit.
 */
class StructureRequestStatusTest extends TestCase
{
    // ─── User::getStructureRequestStatus() ──────────────────────────────────

    public function testSansDemandeNiMarqueurLEtatEstNull(): void
    {
        $user = $this->user();

        self::assertNull($user->getStructureRequestStatus());
        self::assertFalse($user->isAwaitingStructureApplication());
    }

    public function testMarqueurSeulDonneToSend(): void
    {
        // Inscription « Structure » (?profil=organisation), formulaire pas encore envoyé.
        $user = $this->user()->setStructureRequestedAt(new \DateTimeImmutable());

        self::assertSame('to_send', $user->getStructureRequestStatus());
        self::assertTrue($user->isAwaitingStructureApplication());
    }

    public function testDemandeEnvoyeeDonnePendingMemeAvecLeMarqueur(): void
    {
        // Le marqueur reste posé jusqu'à la validation : la demande envoyée passe devant.
        $user = $this->user()->setStructureRequestedAt(new \DateTimeImmutable());
        $this->application($user);

        self::assertSame('pending', $user->getStructureRequestStatus());
        self::assertFalse($user->isAwaitingStructureApplication());

        // Même état pour un artiste qui demande à devenir structure (état C, sans marqueur).
        $artist = $this->user(['ROLE_ARTIST']);
        $this->application($artist);

        self::assertSame('pending', $artist->getStructureRequestStatus());
    }

    public function testDemandeRefuseeDonneRejected(): void
    {
        $user = $this->user()->setStructureRequestedAt(new \DateTimeImmutable());
        $this->application($user, rejectedAt: new \DateTimeImmutable('-1 day'));

        self::assertSame('rejected', $user->getStructureRequestStatus());
        self::assertFalse($user->isAwaitingStructureApplication());

        // Sans marqueur (artiste refusé) : même état.
        $artist = $this->user(['ROLE_ARTIST']);
        $this->application($artist, rejectedAt: new \DateTimeImmutable('-1 day'));

        self::assertSame('rejected', $artist->getStructureRequestStatus());
    }

    public function testStructureValideeDonneNull(): void
    {
        // Structure validée : plus aucune demande en cours, même si un marqueur ou une
        // date de refus traînait (la validation passe avant tout le reste).
        $user    = $this->user(['ROLE_STRUCTURE'])->setStructureRequestedAt(new \DateTimeImmutable());
        $profile = $this->application($user, rejectedAt: new \DateTimeImmutable('-2 days'));
        $profile->setIsStructurePartner(true);

        self::assertNull($user->getStructureRequestStatus());
        self::assertFalse($user->isAwaitingStructureApplication());
    }

    public function testCompteAnonymiseDonneNull(): void
    {
        // Compte supprimé (RGPD) : personne ne recevrait la décision.
        $user = $this->user()->setStructureRequestedAt(new \DateTimeImmutable());
        $this->application($user);
        $user->setAnonymizedAt(new \DateTime());

        self::assertNull($user->getStructureRequestStatus());

        // Même chose avec le marqueur seul.
        $toSend = $this->user()->setStructureRequestedAt(new \DateTimeImmutable());
        $toSend->setAnonymizedAt(new \DateTime());

        self::assertNull($toSend->getStructureRequestStatus());
        self::assertFalse($toSend->isAwaitingStructureApplication());
    }

    // ─── User::isAddressedAsStructure() ─────────────────────────────────────

    /**
     * « Vous » pour les structures, « tu » pour les artistes et les admins, y compris
     * dans l'email de confirmation d'adresse (décision de Gaëlle du 19/12/2026).
     *
     * @param list<string> $roles   rôles stockés
     * @param 'none'|'to_send'|'pending'|'rejected'|'approved' $request état de la demande
     */
    #[DataProvider('addressedAsStructureProvider')]
    public function testVouvoiementSuitLeCompte(array $roles, string $request, bool $expected): void
    {
        $user = $this->user($roles);
        if ($request === 'to_send') {
            $user->setStructureRequestedAt(new \DateTimeImmutable());
        } elseif ($request !== 'none') {
            $profile = $this->application($user, rejectedAt: $request === 'rejected' ? new \DateTimeImmutable('-1 day') : null);
            $profile->setIsStructurePartner($request === 'approved');
        }

        self::assertSame($expected, $user->isAddressedAsStructure());
    }

    /**
     * @return iterable<string, array{list<string>, 'none'|'to_send'|'pending'|'rejected'|'approved', bool}>
     */
    public static function addressedAsStructureProvider(): iterable
    {
        yield 'inscription « Structure », demande à envoyer'  => [[], 'to_send', true];
        yield 'demande envoyée'                               => [[], 'pending', true];
        yield 'demande refusée'                               => [[], 'rejected', true];
        yield 'structure validée'                             => [['ROLE_STRUCTURE'], 'approved', true];
        yield 'inscription « Artiste »'                       => [['ROLE_ARTIST'], 'none', false];
        // État C : un artiste qui demande à devenir structure garde son espace en « tu ».
        yield 'artiste qui demande un compte structure'       => [['ROLE_ARTIST'], 'pending', false];
        yield 'admin'                                         => [['ROLE_ADMIN'], 'none', false];
        // Un admin structure garde l'espace artiste tant qu'il est admin (ADR-0046, §1).
        yield 'admin structure'                               => [['ROLE_STRUCTURE', 'ROLE_ADMIN'], 'approved', false];
        // Compte sans rôle ni demande (compte supprimé, par exemple) : rien ne dit « structure ».
        yield 'aucun rôle, aucune demande'                    => [[], 'none', false];
        // ROLE_USER stocké seul (ancienne commande, anonymisation) : ignoré, comme partout.
        yield 'ROLE_USER stocké seul'                         => [['ROLE_USER'], 'none', false];
    }

    public function testCompteAnonymiseNEstPlusVouvoyeCommeStructure(): void
    {
        // Après une suppression, la demande disparaît (getStructureRequestStatus() null).
        $user = $this->user()->setStructureRequestedAt(new \DateTimeImmutable());
        $user->setAnonymizedAt(new \DateTime());

        self::assertFalse($user->isAddressedAsStructure());
    }

    // ─── OrganizationProfile::getStructureApplicationStatus() ───────────────

    /**
     * Les quatre valeurs, avec les raccourcis hasPendingStructureApplication() et
     * isStructureApplicationRejected().
     *
     * @param 'approved'|'pending'|'rejected'|null $expected
     */
    #[DataProvider('profileStatusProvider')]
    public function testEtatDuProfilOrganisationPrendQuatreValeurs(
        ?\DateTimeInterface $applicationAt,
        ?\DateTimeImmutable $rejectedAt,
        bool $partner,
        ?string $expected,
    ): void {
        $profile = (new OrganizationProfile())
            ->setStructureApplicationAt($applicationAt)
            ->setStructureRejectedAt($rejectedAt)
            ->setIsStructurePartner($partner);

        self::assertSame($expected, $profile->getStructureApplicationStatus());
        self::assertSame($expected === 'pending', $profile->hasPendingStructureApplication());
        self::assertSame($expected === 'rejected', $profile->isStructureApplicationRejected());
    }

    /**
     * @return iterable<string, array{?\DateTimeInterface, ?\DateTimeImmutable, bool, 'approved'|'pending'|'rejected'|null}>
     */
    public static function profileStatusProvider(): iterable
    {
        $applied  = new \DateTime('-3 days');
        $rejected = new \DateTimeImmutable('-1 day');

        // Aussi l'état d'un ancien refus (avant ADR-0046), qui effaçait la date de demande.
        yield 'aucune demande envoyée'                            => [null, null, false, null];
        yield 'demande en attente'                                => [$applied, null, false, 'pending'];
        yield 'demande refusée, pas encore renvoyée'              => [$applied, $rejected, false, 'rejected'];
        yield 'structure validée'                                 => [$applied, null, true, 'approved'];
        // La validation passe avant les dates : historique gardé, état « validée ».
        yield 'structure validée avec une ancienne date de refus' => [$applied, $rejected, true, 'approved'];
        yield 'structure validée sans date de demande'            => [null, null, true, 'approved'];
    }

    // ─── Rôles stockés ──────────────────────────────────────────────────────

    public function testSetRolesStockeToujoursUneListe(): void
    {
        // Tableau aux clés trouées, comme après array_filter() dans
        // StructureService::demoteAdmin() : il partirait en base comme un objet JSON.
        $user = $this->user()->setRoles([0 => 'A', 2 => 'B']);

        self::assertSame(['A', 'B'], $user->getStoredRoles());
        self::assertSame(['A', 'B', 'ROLE_USER'], $user->getRoles());
        self::assertSame(['A', 'B'], $this->rawRoles($user), 'La propriété stockée doit être une liste.');

        // Doublons retirés (array_unique()), liste toujours propre.
        $user->setRoles(['ROLE_ARTIST', 'ROLE_ADMIN', 'ROLE_ARTIST']);

        self::assertSame(['ROLE_ARTIST', 'ROLE_ADMIN'], $this->rawRoles($user));
    }

    public function testGetStoredRolesNeContientJamaisRoleUser(): void
    {
        // ROLE_USER peut être stocké en base (anonymisation RGPD, app:promote-admin).
        $user = $this->user()->setRoles(['ROLE_USER', 'ROLE_ARTIST', 'ROLE_USER']);

        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        // getRoles() le garde, une seule fois : c'est ce que voit Symfony.
        self::assertSame(['ROLE_USER', 'ROLE_ARTIST'], $user->getRoles());

        // Compte anonymisé : rôles stockés ["ROLE_USER"], donc aucun rôle à recopier.
        $user->setRoles(['ROLE_USER']);

        self::assertSame([], $user->getStoredRoles());
        self::assertSame(['ROLE_USER'], $user->getRoles());

        // Compte sans rôle (inscription « Structure ») : ROLE_USER ajouté par getRoles() seulement.
        $user->setRoles([]);

        self::assertSame([], $user->getStoredRoles());
        self::assertSame(['ROLE_USER'], $user->getRoles());
    }

    public function testRolesRelusDepuisUnAncienObjetJsonRestentDesListes(): void
    {
        // Doctrine hydrate un ancien objet JSON {"0":"ROLE_ARTIST","2":"ROLE_ADMIN"}
        // (pas encore normalisé par la migration) en tableau aux clés trouées.
        $user = $this->user();
        (new \ReflectionProperty(User::class, 'roles'))->setValue($user, [0 => 'ROLE_ARTIST', 2 => 'ROLE_ADMIN']);

        self::assertSame(['ROLE_ARTIST', 'ROLE_ADMIN', 'ROLE_USER'], $user->getRoles());
        self::assertSame(['ROLE_ARTIST', 'ROLE_ADMIN'], $user->getStoredRoles());
    }

    // ─── Fabriques ──────────────────────────────────────────────────────────

    /**
     * @param list<string> $roles rôles stockés
     */
    private function user(array $roles = []): User
    {
        return (new User())->setEmail('compte@test.fr')->setRoles($roles);
    }

    /**
     * Demande envoyée (date de demande il y a 3 jours), refusée si $rejectedAt est donné.
     * Les deux côtés de la relation sont posés : setUser() d'abord, puis
     * User::setOrganizationProfile() (qui lit getUser()).
     */
    private function application(User $user, ?\DateTimeImmutable $rejectedAt = null): OrganizationProfile
    {
        $profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Structure test')
            ->setStructureApplicationAt(new \DateTime('-3 days'))
            ->setStructureRejectedAt($rejectedAt);
        $user->setOrganizationProfile($profile);

        return $profile;
    }

    /**
     * Contenu brut de la propriété User::$roles, tel qu'il partirait en base.
     *
     * @return array<int|string, string>
     */
    private function rawRoles(User $user): array
    {
        /** @var array<int|string, string> $roles */
        $roles = (new \ReflectionProperty(User::class, 'roles'))->getValue($user);

        return $roles;
    }
}
