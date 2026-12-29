<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Inscription des structures et règle « Structure seulement » (ADR-0046).
 *
 *   1. Schéma : users.structure_requested_at, organization_profiles.structure_type et
 *      organization_profiles.structure_rejected_at (toutes nullables).
 *   2. Données (D10), dans cet ordre :
 *      a. remet en LISTE JSON les rôles stockés en OBJET JSON ({"0":"ROLE_ARTIST",
 *         "2":"ROLE_ADMIN"}) par l'ancien code de promotion admin. Sans cette étape,
 *         l'opérateur @> ne les reconnaît pas et les étapes b, c et d les rateraient ;
 *      b. donne ROLE_ARTIST aux comptes « sans étiquette » (D10(a), filet d'ADR-0029) ;
 *      c. coupe l'alerte email de ressources des comptes que l'étape d va toucher :
 *         l'alerte sert le matching artiste et sa page de réglage est réservée aux
 *         abonnés, donc une structure sans abonnement ne pourrait plus l'arrêter (même
 *         règle qu'à la validation, StructureService::activateStructure) ;
 *      d. retire ROLE_ARTIST à tous les comptes ROLE_STRUCTURE, sauf les admins (D10(b)).
 *
 * users.roles est de type json (pas jsonb, cf. Version20260307121932) : chaque test passe
 * par CAST(roles AS jsonb). Seuls @>, || et - sont utilisés, pas les opérateurs ? ni ?|
 * (DBAL pourrait les prendre pour des paramètres).
 * Chaque UPDATE est idempotent : ses conditions excluent les lignes déjà traitées.
 *
 * Les requêtes de données sont des constantes PUBLIQUES : StructureRolesMigrationTest les
 * rejoue une à une dans une transaction annulée (la base de test est déjà migrée).
 *
 * ⚠️ Avant de migrer en production : lancer les requêtes de contrôle d'ADR-0046
 * (section « Mise en service »). La requête 4 (ROLE_STRUCTURE stocké sans profil
 * partenaire) doit renvoyer 0 ligne : l'étape d retirerait ROLE_ARTIST à ces comptes,
 * qui n'ont pas accès à l'espace structure (StructureVoter exige le profil partenaire)
 * et n'auraient donc plus rien.
 *
 * ⚠️ Effet visible : les comptes dont les rôles changent sont déconnectés une fois
 * (Symfony compare les rôles de la session à ceux de la base à chaque requête).
 *
 * down() : remet ROLE_ARTIST aux comptes structure (ancien double rôle), remet les
 * demandes refusées dans l'ancien état (date de demande effacée), puis supprime les
 * colonnes. Limites assumées, faute de savoir ce qu'était chaque compte avant up() :
 *   - l'étape b n'est PAS annulée (ADR-0029 voulait déjà ces comptes artistes) ;
 *   - l'étape c n'est PAS annulée : les alertes coupées restent coupées ;
 *   - ROLE_ARTIST est donné à TOUTES les structures, y compris celles qui ne l'ont
 *     jamais eu (compte de démonstration structure@bazaart.fr, inscriptions
 *     « Structure » validées après le déploiement) ;
 *   - les comptes inscrits comme « Structure » dont la demande n'est pas envoyée perdent
 *     leur marqueur (colonne supprimée) et redeviennent de simples membres : l'ancien code
 *     leur montre le formulaire de matching ;
 *   - le type de structure déclaré est perdu (colonne supprimée).
 *
 * Migration transactionnelle (PostgreSQL) : si une étape échoue, rien n'est appliqué.
 * Le DDL est transactionnel en PostgreSQL : les colonnes sont ajoutées dans la même
 * transaction que les UPDATE qui les lisent.
 */
final class Version20261218100000 extends AbstractMigration
{
    /**
     * a. Rôles stockés en objet JSON → liste JSON. Public : rejoué par StructureRolesMigrationTest.
     *
     * json_each_text() lit chaque valeur de l'objet ; WITH ORDINALITY et ORDER BY gardent
     * l'ordre d'origine des rôles. COALESCE : un objet vide {} devient une liste vide [].
     */
    public const string SQL_NORMALISE_ROLES = <<<'SQL'
        UPDATE users
        SET roles = COALESCE(
            (
                SELECT json_agg(r.role_value ORDER BY r.ord)
                FROM json_each_text(users.roles) WITH ORDINALITY AS r(role_key, role_value, ord)
            ),
            '[]'::json
        )
        WHERE json_typeof(roles) = 'object'
        SQL;

    /**
     * b. D10(a) : ROLE_ARTIST pour les comptes sans étiquette.
     *
     * « Sans étiquette » : compte non anonymisé, sans choix « Structure » à l'inscription
     * (structure_requested_at), sans ROLE_ARTIST, ROLE_ADMIN, ROLE_PROJECT ni
     * ROLE_STRUCTURE, et sans demande en cours ni structure validée. Une demande refusée
     * ne protège pas le compte : il redevient artiste (ancien refus, ADR-0029).
     */
    public const string SQL_GRANT_ARTIST_TO_UNLABELLED = <<<'SQL'
        UPDATE users
        SET roles = CAST(CAST(roles AS jsonb) || '["ROLE_ARTIST"]'::jsonb AS json)
        WHERE anonymized_at IS NULL
          AND structure_requested_at IS NULL
          AND json_typeof(roles) = 'array'
          AND NOT (CAST(roles AS jsonb) @> '["ROLE_ARTIST"]'::jsonb)
          AND NOT (CAST(roles AS jsonb) @> '["ROLE_ADMIN"]'::jsonb)
          AND NOT (CAST(roles AS jsonb) @> '["ROLE_PROJECT"]'::jsonb)
          AND NOT (CAST(roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb)
          AND NOT EXISTS (
              SELECT 1
              FROM organization_profiles op
              WHERE op.user_id = users.id
                AND (
                    op.is_structure_partner = true
                    OR (op.structure_application_at IS NOT NULL AND op.structure_rejected_at IS NULL)
                )
          )
        SQL;

    /**
     * c. Alerte email coupée pour les comptes que l'étape d va toucher (mêmes conditions).
     * Doit passer AVANT d : après d, ces comptes n'ont plus ROLE_ARTIST et ne sont plus
     * reconnaissables.
     *
     * La ligne resource_alerts est gardée (notify_on_new_resource = false) : rien n'est
     * supprimé, et updated_at date la coupure.
     */
    public const string SQL_DISABLE_ALERTS_OF_STRUCTURES = <<<'SQL'
        UPDATE resource_alerts
        SET notify_on_new_resource = false,
            updated_at = LOCALTIMESTAMP(0)
        WHERE notify_on_new_resource = true
          AND user_id IN (
              SELECT u.id
              FROM users u
              WHERE json_typeof(u.roles) = 'array'
                AND CAST(u.roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb
                AND CAST(u.roles AS jsonb) @> '["ROLE_ARTIST"]'::jsonb
                AND NOT (CAST(u.roles AS jsonb) @> '["ROLE_ADMIN"]'::jsonb)
          )
        SQL;

    /**
     * d. D10(b), règle « Structure seulement » : jamais ROLE_ARTIST avec ROLE_STRUCTURE, sauf admin.
     *
     * L'opérateur jsonb « - 'ROLE_ARTIST' » retire toutes les occurrences de cette chaîne
     * de la liste ; les autres rôles (ROLE_MODERATOR, ROLE_PROJECT…) sont gardés.
     */
    public const string SQL_REMOVE_ARTIST_FROM_STRUCTURES = <<<'SQL'
        UPDATE users
        SET roles = CAST(CAST(roles AS jsonb) - 'ROLE_ARTIST' AS json)
        WHERE json_typeof(roles) = 'array'
          AND CAST(roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb
          AND CAST(roles AS jsonb) @> '["ROLE_ARTIST"]'::jsonb
          AND NOT (CAST(roles AS jsonb) @> '["ROLE_ADMIN"]'::jsonb)
        SQL;

    /**
     * down() : ancien double rôle, les structures redeviennent aussi artistes.
     * Voir les limites dans le docblock de la classe (toutes les structures sont visées).
     */
    public const string SQL_RESTORE_ARTIST_ON_STRUCTURES = <<<'SQL'
        UPDATE users
        SET roles = CAST(CAST(roles AS jsonb) || '["ROLE_ARTIST"]'::jsonb AS json)
        WHERE json_typeof(roles) = 'array'
          AND CAST(roles AS jsonb) @> '["ROLE_STRUCTURE"]'::jsonb
          AND NOT (CAST(roles AS jsonb) @> '["ROLE_ARTIST"]'::jsonb)
        SQL;

    public function getDescription(): string
    {
        return 'Structures : type, refus, demande à l\'inscription ; règle « Structure seulement » sur les rôles (ADR-0046)';
    }

    /**
     * Ajoute les trois colonnes, puis applique les quatre étapes de données (a à d).
     */
    public function up(Schema $schema): void
    {
        // ── 1. Schéma ────────────────────────────────────────────────────────
        // Types alignés sur le mapping : datetime_immutable donne TIMESTAMP(0) WITHOUT
        // TIME ZONE (comme users.atelier_tour_seen_at), l'enum StructureType une
        // VARCHAR(30). Après migration, doctrine:schema:validate ne propose rien.
        // IF NOT EXISTS : rejouer le fichier à la main ne casse rien.
        $this->addSql('ALTER TABLE users ADD COLUMN IF NOT EXISTS structure_requested_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE organization_profiles ADD COLUMN IF NOT EXISTS structure_type VARCHAR(30) DEFAULT NULL');
        $this->addSql('ALTER TABLE organization_profiles ADD COLUMN IF NOT EXISTS structure_rejected_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');

        // ── 2. Données (D10) : l'ordre compte (a d'abord, c avant d) ──────────
        // a. objets JSON → listes, pour que @> reconnaisse ces lignes aux étapes b à d.
        $this->addSql(self::SQL_NORMALISE_ROLES);
        // b. comptes sans étiquette → ROLE_ARTIST.
        $this->addSql(self::SQL_GRANT_ARTIST_TO_UNLABELLED);
        // c. alertes email des structures-artistes coupées, tant qu'on les reconnaît encore.
        $this->addSql(self::SQL_DISABLE_ALERTS_OF_STRUCTURES);
        // d. ROLE_ARTIST retiré aux structures (sauf admins).
        $this->addSql(self::SQL_REMOVE_ARTIST_FROM_STRUCTURES);
    }

    /**
     * Retour arrière partiel : voir le docblock de la classe.
     */
    public function down(Schema $schema): void
    {
        // Voir le docblock de la classe : down() ne restitue pas l'état exact d'avant up().
        $this->addSql(self::SQL_RESTORE_ARTIST_ON_STRUCTURES);

        // Ancien refus : la date de demande était effacée. Sans ça, l'ancienne liste admin
        // remontrerait les demandes refusées comme « en attente ».
        $this->addSql('UPDATE organization_profiles SET structure_application_at = NULL WHERE structure_rejected_at IS NOT NULL AND is_structure_partner = false');

        $this->addSql('ALTER TABLE organization_profiles DROP COLUMN IF EXISTS structure_rejected_at');
        $this->addSql('ALTER TABLE organization_profiles DROP COLUMN IF EXISTS structure_type');
        $this->addSql('ALTER TABLE users DROP COLUMN IF EXISTS structure_requested_at');
    }
}
