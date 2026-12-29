<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ResourceAlert;
use App\Entity\User;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\Query\Query;
use DoctrineMigrations\Version20261218100000;
use Psr\Log\NullLogger;

// Les migrations ne sont pas chargées par l'autoload (composer.json : seuls les espaces
// de noms App\ et App\Tests\ le sont) : on charge la classe à la main pour lire ses
// requêtes de données (constantes publiques).
require_once dirname(__DIR__, 2) . '/migrations/Version20261218100000.php';

/**
 * Requêtes de données de la migration ADR-0046 (D10) : normalisation des rôles,
 * ROLE_ARTIST pour les comptes sans étiquette, coupure des alertes, règle
 * « Structure seulement », et retour arrière de down().
 *
 * La base de test est déjà migrée : ce test ne rejoue pas la migration entière, mais
 * chacune de ses requêtes de données (Version20261218100000::SQL_*), sur des comptes
 * créés pour l'occasion.
 *
 * Isolation : tout se passe dans une transaction ouverte en setUp() et ANNULÉE en
 * tearDown() (même si une assertion échoue), suivie de $this->em->clear(). Les requêtes
 * touchent aussi les lignes laissées par d'autres tests : l'annulation les remet en état.
 * Les helpers (createTestUser()…) font leurs flush() dans cette transaction (points de
 * sauvegarde DBAL), et l'état est relu en SQL brut, pas par les entités en mémoire.
 */
class StructureRolesMigrationTest extends AbstractE2ETestCase
{
    /** Connexion DBAL de l'EntityManager, en transaction pendant tout le test. */
    private Connection $conn;

    protected function setUp(): void
    {
        parent::setUp();

        $this->conn = $this->em->getConnection();
        $this->conn->beginTransaction();
    }

    protected function tearDown(): void
    {
        // Annule tout ce que le test a écrit, y compris si une assertion a échoué.
        if ($this->conn->isTransactionActive()) {
            $this->conn->rollBack();
        }
        // Les entités en mémoire ne correspondent plus à la base.
        $this->em->clear();

        parent::tearDown();
    }

    // ─── a. Normalisation des rôles ─────────────────────────────────────────

    public function testRolesEnObjetJsonSontRemisEnListe(): void
    {
        $promoted = $this->createTestUser('migration-objet@test.fr', 'TestPass12!', ['ROLE_ARTIST', 'ROLE_ADMIN']);
        $empty    = $this->createTestUser('migration-objet-vide@test.fr', 'TestPass12!', []);
        $list     = $this->createArtistUser('migration-liste@test.fr');

        // Ce qu'écrivait l'ancien code de promotion admin (clés trouées après array_filter).
        $this->forceRawRoles($promoted, '{"0":"ROLE_ARTIST","2":"ROLE_ADMIN"}');
        $this->forceRawRoles($empty, '{}');
        self::assertSame('object', $this->rolesJsonType($promoted));

        $this->conn->executeStatement(Version20261218100000::SQL_NORMALISE_ROLES);

        // Liste JSON, mêmes valeurs, même ordre.
        self::assertSame('array', $this->rolesJsonType($promoted));
        self::assertSame(['ROLE_ARTIST', 'ROLE_ADMIN'], $this->rolesInDb($promoted));
        // Un objet vide devient une liste vide (COALESCE), pas NULL (colonne NOT NULL).
        self::assertSame('array', $this->rolesJsonType($empty));
        self::assertSame([], $this->rolesInDb($empty));
        // Une ligne déjà en liste n'est pas touchée.
        self::assertSame('array', $this->rolesJsonType($list));
        self::assertSame(['ROLE_ARTIST'], $this->rolesInDb($list));
    }

    // ─── b. ROLE_ARTIST pour les comptes sans étiquette (D10(a)) ────────────

    public function testComptesSansEtiquetteDeviennentArtistes(): void
    {
        // Deviennent artistes :
        $unlabelled = $this->createTestUser('migration-sans-etiquette@test.fr', 'TestPass12!', []);
        // ROLE_MODERATOR seul n'est pas une étiquette de profil (risque 5 de la spécification).
        $moderator = $this->createTestUser('migration-moderateur@test.fr', 'TestPass12!', ['ROLE_MODERATOR']);
        // Ancien refus : l'ancien code effaçait la date de demande (profil non partenaire, sans date).
        $oldRejection = $this->createTestUser('migration-ancien-refus@test.fr', 'TestPass12!', []);
        $this->createOrganizationProfile($oldRejection, 'Ancien refus E2E', false);
        // Refus enregistré (structure_rejected_at), sans choix « Structure » à l'inscription :
        // une demande refusée n'est pas « en cours ».
        $rejected = $this->createTestUser('migration-refus@test.fr', 'TestPass12!', []);
        $this->createApplication($rejected, rejected: true);

        // Ne bougent pas :
        $anonymized = $this->createTestUser('migration-anonymise@test.fr', 'TestPass12!', ['ROLE_USER']);
        $anonymized->setAnonymizedAt(new \DateTime());
        $this->em->flush();
        $project   = $this->createTestUser('migration-projet@test.fr', 'TestPass12!', ['ROLE_PROJECT']);
        $admin     = $this->createTestUser('migration-admin@test.fr', 'TestPass12!', ['ROLE_ADMIN']);
        $structure = $this->createStructureUser('migration-structure@test.fr');
        $toSend    = $this->createPendingOrganisationUser('migration-a-envoyer@test.fr');
        $pending   = $this->createTestUser('migration-en-attente@test.fr', 'TestPass12!', []);
        $this->createApplication($pending);
        // Structure validée dont le compte n'a pas (ou plus) de rôle stocké.
        $partner = $this->createTestUser('migration-partenaire@test.fr', 'TestPass12!', []);
        $this->createOrganizationProfile($partner, 'Partenaire sans rôle E2E', true);

        $this->conn->executeStatement(Version20261218100000::SQL_GRANT_ARTIST_TO_UNLABELLED);

        self::assertSame(['ROLE_ARTIST'], $this->rolesInDb($unlabelled));
        self::assertSame(['ROLE_MODERATOR', 'ROLE_ARTIST'], $this->rolesInDb($moderator));
        self::assertSame(['ROLE_ARTIST'], $this->rolesInDb($oldRejection));
        self::assertSame(['ROLE_ARTIST'], $this->rolesInDb($rejected));

        self::assertSame(['ROLE_USER'], $this->rolesInDb($anonymized), 'Un compte anonymisé ne reçoit aucun rôle.');
        self::assertSame(['ROLE_PROJECT'], $this->rolesInDb($project));
        self::assertSame(['ROLE_ADMIN'], $this->rolesInDb($admin), 'Un admin hérite déjà de ROLE_ARTIST.');
        self::assertSame(['ROLE_STRUCTURE'], $this->rolesInDb($structure));
        self::assertSame([], $this->rolesInDb($toSend), 'Une inscription « Structure » ne devient pas artiste.');
        self::assertSame([], $this->rolesInDb($pending), 'Une demande en cours ne devient pas artiste.');
        self::assertSame([], $this->rolesInDb($partner), 'Une structure validée ne devient pas artiste.');
    }

    // ─── c. Alertes email coupées avant le retrait du rôle ──────────────────

    public function testAlertesDesStructuresSontCoupeesAvantLeRetraitDuRole(): void
    {
        $structureArtist = $this->createTestUser('migration-alerte-structure@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST']);
        $artist          = $this->createArtistUser('migration-alerte-artiste@test.fr');
        $adminStructure  = $this->createTestUser('migration-alerte-admin@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);

        $structureAlert = $this->createResourceAlert($structureArtist);
        $artistAlert    = $this->createResourceAlert($artist);
        $adminAlert     = $this->createResourceAlert($adminStructure);
        // Date ancienne connue, pour voir si updated_at bouge.
        $this->conn->executeStatement(
            "UPDATE resource_alerts SET updated_at = TIMESTAMP '2020-01-01 00:00:00' WHERE id IN (:a, :b, :c)",
            ['a' => $structureAlert->getId(), 'b' => $artistAlert->getId(), 'c' => $adminAlert->getId()],
        );

        $this->conn->executeStatement(Version20261218100000::SQL_DISABLE_ALERTS_OF_STRUCTURES);

        // Seule l'alerte de la structure-artiste (non admin) est coupée, sans être supprimée.
        self::assertSame(1, $this->alertCount($structureAlert), 'La ligne d\'alerte est gardée.');
        self::assertFalse($this->alertIsActive($structureAlert));
        self::assertNotSame('2020-01-01 00:00:00', $this->alertUpdatedAt($structureAlert));
        self::assertGreaterThan(
            new \DateTimeImmutable('-1 day'),
            new \DateTimeImmutable($this->alertUpdatedAt($structureAlert)),
            'updated_at date la coupure.',
        );

        self::assertTrue($this->alertIsActive($artistAlert), 'Un artiste garde son alerte.');
        self::assertSame('2020-01-01 00:00:00', $this->alertUpdatedAt($artistAlert));
        self::assertTrue($this->alertIsActive($adminAlert), 'Un admin garde ROLE_ARTIST, donc son alerte.');
        self::assertSame('2020-01-01 00:00:00', $this->alertUpdatedAt($adminAlert));

        // Pourquoi l'étape c passe AVANT d : une fois ROLE_ARTIST retiré, la structure
        // n'est plus reconnaissable et son alerte resterait active.
        $late      = $this->createTestUser('migration-alerte-trop-tard@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST']);
        $lateAlert = $this->createResourceAlert($late);
        $this->conn->executeStatement(Version20261218100000::SQL_REMOVE_ARTIST_FROM_STRUCTURES);
        $this->conn->executeStatement(Version20261218100000::SQL_DISABLE_ALERTS_OF_STRUCTURES);
        self::assertTrue($this->alertIsActive($lateAlert));

        // … et up() les exécute bien dans l'ordre a, b, c, d.
        self::assertSame(
            [
                Version20261218100000::SQL_NORMALISE_ROLES,
                Version20261218100000::SQL_GRANT_ARTIST_TO_UNLABELLED,
                Version20261218100000::SQL_DISABLE_ALERTS_OF_STRUCTURES,
                Version20261218100000::SQL_REMOVE_ARTIST_FROM_STRUCTURES,
            ],
            array_values(array_filter(
                $this->plannedStatements('up'),
                static fn (string $sql): bool => !str_starts_with($sql, 'ALTER TABLE'),
            )),
        );
    }

    // ─── d. Règle « Structure seulement » (D10(b)) ──────────────────────────

    public function testStructuresPerdentRoleArtisteSaufAdmin(): void
    {
        $structureArtist = $this->createStructureUser('migration-retrait-structure@test.fr');
        $this->forceRawRoles($structureArtist, '["ROLE_STRUCTURE","ROLE_ARTIST"]');
        $moderator = $this->createTestUser('migration-retrait-moderateur@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_MODERATOR']);
        $adminStructure = $this->createTestUser('migration-retrait-admin@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);
        $artist = $this->createArtistUser('migration-retrait-artiste@test.fr');
        // ROLE_STRUCTURE stocké sans profil partenaire (requête 4 de la section « Mise en service » d'ADR-0046).
        $withoutPartner = $this->createTestUser('migration-retrait-sans-profil@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST']);
        // Ligne restée en objet JSON (ancienne promotion admin, puis rétrogradation).
        $objectRow = $this->createTestUser('migration-retrait-objet@test.fr', 'TestPass12!', []);
        $this->forceRawRoles($objectRow, '{"0":"ROLE_STRUCTURE","3":"ROLE_ARTIST"}');

        // Sans normalisation, l'étape d ne reconnaît pas l'objet JSON (d'où l'étape a d'abord).
        $this->conn->executeStatement(Version20261218100000::SQL_REMOVE_ARTIST_FROM_STRUCTURES);
        self::assertSame('object', $this->rolesJsonType($objectRow));

        $this->conn->executeStatement(Version20261218100000::SQL_NORMALISE_ROLES);
        $this->conn->executeStatement(Version20261218100000::SQL_REMOVE_ARTIST_FROM_STRUCTURES);

        self::assertSame(['ROLE_STRUCTURE'], $this->rolesInDb($structureArtist));
        self::assertEqualsCanonicalizing(['ROLE_STRUCTURE', 'ROLE_MODERATOR'], $this->rolesInDb($moderator), 'Les autres rôles sont gardés.');
        self::assertSame(['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN'], $this->rolesInDb($adminStructure), 'Un admin garde ROLE_ARTIST.');
        self::assertSame(['ROLE_ARTIST'], $this->rolesInDb($artist));
        self::assertSame('array', $this->rolesJsonType($objectRow));
        self::assertSame(['ROLE_STRUCTURE'], $this->rolesInDb($objectRow));
        // Le cas à corriger à la main AVANT le déploiement : ce compte n'a pas accès à
        // l'espace structure (pas de profil partenaire) et perd quand même ROLE_ARTIST.
        self::assertSame(['ROLE_STRUCTURE'], $this->rolesInDb($withoutPartner));
    }

    // ─── Idempotence ────────────────────────────────────────────────────────

    public function testMigrationEstIdempotente(): void
    {
        // Un compte pour chaque étape, pour que le premier passage ait du travail.
        $objectRow = $this->createTestUser('migration-idem-objet@test.fr', 'TestPass12!', []);
        $this->forceRawRoles($objectRow, '{"0":"ROLE_ARTIST","2":"ROLE_ADMIN"}');
        $this->createTestUser('migration-idem-sans-etiquette@test.fr', 'TestPass12!', []);
        $structureArtist = $this->createTestUser('migration-idem-structure@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST']);
        $this->createResourceAlert($structureArtist);
        $this->createTestUser('migration-idem-admin@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);

        $dataStatements = [
            'a. normalisation'        => Version20261218100000::SQL_NORMALISE_ROLES,
            'b. comptes sans étiquette' => Version20261218100000::SQL_GRANT_ARTIST_TO_UNLABELLED,
            'c. alertes coupées'      => Version20261218100000::SQL_DISABLE_ALERTS_OF_STRUCTURES,
            'd. retrait de ROLE_ARTIST' => Version20261218100000::SQL_REMOVE_ARTIST_FROM_STRUCTURES,
        ];

        // Premier passage : chaque étape a au moins la ligne préparée ci-dessus.
        foreach ($dataStatements as $step => $sql) {
            self::assertGreaterThanOrEqual(1, (int) $this->conn->executeStatement($sql), $step . ' : premier passage.');
        }

        // Second passage : plus rien à faire (les conditions excluent les lignes traitées).
        foreach ($dataStatements as $step => $sql) {
            self::assertSame(0, (int) $this->conn->executeStatement($sql), $step . ' : le second passage ne doit rien modifier.');
        }
    }

    // ─── down() ─────────────────────────────────────────────────────────────

    public function testDownRemetRoleArtisteAuxStructures(): void
    {
        // Structure qui était artiste (ancien profil artiste gardé en base)…
        $formerArtist = $this->createStructureUser('migration-down-ancienne-artiste@test.fr');
        $this->createArtistProfile($formerArtist, 'Ancien Nom Artiste');
        $cutAlert = $this->createResourceAlert($formerArtist, active: false);
        // … et structure qui n'a JAMAIS été artiste : down() ne sait pas les distinguer.
        $neverArtist = $this->createStructureUser('migration-down-jamais-artiste@test.fr');
        $noRole      = $this->createTestUser('migration-down-sans-role@test.fr', 'TestPass12!', []);
        $toSend      = $this->createPendingOrganisationUser('migration-down-a-envoyer@test.fr');
        $admin       = $this->createTestUser('migration-down-admin@test.fr', 'TestPass12!', ['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);

        $this->conn->executeStatement(Version20261218100000::SQL_RESTORE_ARTIST_ON_STRUCTURES);

        self::assertSame(['ROLE_STRUCTURE', 'ROLE_ARTIST'], $this->rolesInDb($formerArtist));
        self::assertSame(['ROLE_STRUCTURE', 'ROLE_ARTIST'], $this->rolesInDb($neverArtist), 'Limite documentée : toutes les structures redeviennent artistes.');
        self::assertSame([], $this->rolesInDb($noRole));
        self::assertSame([], $this->rolesInDb($toSend));
        self::assertSame(['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN'], $this->rolesInDb($admin), 'Pas de doublon de ROLE_ARTIST.');
        // L'étape c n'est pas annulée : l'alerte coupée reste coupée.
        self::assertFalse($this->alertIsActive($cutAlert));

        // down() commence par ce retour des rôles, avant de supprimer les colonnes.
        $downStatements = $this->plannedStatements('down');
        self::assertSame(Version20261218100000::SQL_RESTORE_ARTIST_ON_STRUCTURES, $downStatements[0]);
        self::assertStringStartsWith('UPDATE organization_profiles', $downStatements[1]);
    }

    // ─── Outils ─────────────────────────────────────────────────────────────

    /**
     * Requêtes que la migration exécuterait pour up() ou down(), dans l'ordre (rien n'est
     * exécuté : AbstractMigration::addSql() ne fait que les planifier).
     *
     * @param 'up'|'down' $direction
     *
     * @return list<string>
     */
    private function plannedStatements(string $direction): array
    {
        $migration = new Version20261218100000($this->conn, new NullLogger());
        $migration->{$direction}(new Schema());

        return array_values(array_map(
            static fn (Query $query): string => $query->getStatement(),
            $migration->getSql(),
        ));
    }

    /** Remplace les rôles stockés par un JSON brut (ex. un ancien objet JSON). */
    private function forceRawRoles(User $user, string $json): void
    {
        $this->conn->executeStatement(
            'UPDATE users SET roles = CAST(:roles AS json) WHERE id = :id',
            ['roles' => $json, 'id' => $user->getId()],
        );
    }

    /**
     * Rôles stockés, relus en base (json_decode d'une liste JSON → liste PHP).
     *
     * @return array<int|string, mixed>
     */
    private function rolesInDb(User $user): array
    {
        $json = $this->conn->fetchOne('SELECT roles FROM users WHERE id = :id', ['id' => $user->getId()]);
        self::assertIsString($json, 'Compte introuvable en base.');

        $roles = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($roles);

        return $roles;
    }

    /** Type JSON de la colonne roles : 'array' attendu, 'object' pour l'ancien format. */
    private function rolesJsonType(User $user): string
    {
        return (string) $this->conn->fetchOne('SELECT json_typeof(roles) FROM users WHERE id = :id', ['id' => $user->getId()]);
    }

    private function alertIsActive(ResourceAlert $alert): bool
    {
        // CAST en entier : indépendant de la façon dont le pilote rend les booléens.
        return (int) $this->conn->fetchOne(
            'SELECT CAST(notify_on_new_resource AS int) FROM resource_alerts WHERE id = :id',
            ['id' => $alert->getId()],
        ) === 1;
    }

    private function alertUpdatedAt(ResourceAlert $alert): string
    {
        return (string) $this->conn->fetchOne(
            'SELECT updated_at FROM resource_alerts WHERE id = :id',
            ['id' => $alert->getId()],
        );
    }

    private function alertCount(ResourceAlert $alert): int
    {
        return (int) $this->conn->fetchOne('SELECT COUNT(*) FROM resource_alerts WHERE id = :id', ['id' => $alert->getId()]);
    }
}
