<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\OrganizationProfile;
use App\Entity\ResourceAlert;
use App\Entity\User;
use App\Enum\StructureType;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Décisions de l'équipe Bazaart sur les demandes de compte structure (ADR-0046) :
 *   - D4 : validation (règle « Structure seulement » : ROLE_STRUCTURE ajouté,
 *     ROLE_ARTIST retiré sauf pour un admin, alerte email coupée, email à l'adresse
 *     de connexion) ;
 *   - D5 : refus (date de refus enregistrée, date de demande gardée, rôles inchangés,
 *     email qui propose « Je suis finalement artiste » seulement à un compte sans rôle) ;
 *   - D3 : puces des demandes sur la page admin Utilisateurs, type de structure et
 *     puce « Compte artiste » dans la liste des demandes ;
 *   - règle des admins (ADR-0046, §1) : la rétrogradation ne rend pas ROLE_ARTIST à une
 *     structure ni à une demande de structure, et les rôles restent une liste JSON.
 *
 * Les jetons CSRF sont lus dans le HTML des pages admin, comme un vrai clic :
 *   - /admin/structures/pending : form[action$="/structures/{id}/activate"] et
 *     form[action$="/structures/{id}/reject"] (jetons 'structure_activate_{id}' et
 *     'structure_reject_{id}') ;
 *   - /admin/users : form[action$="/users/{id}/toggle-admin"] (jeton 'user_toggle_{id}').
 *
 * Emails de décision (StructureNotifier) : lus juste après la requête qui les envoie
 * (le journal des emails est vidé à la requête suivante). Seul l'email réellement
 * envoyé compte : Symfony journalise aussi une copie « mise en file » quand le mailer
 * passe par Messenger (voir sentEmail()). Les phrases sont cherchées dans les deux
 * versions de l'email, texte et HTML.
 *
 * Conventions des E2E (spécification, section 7) : redirections non suivies, emails
 * propres à chaque test (préfixe « decision- »), comptes et profils relus en base après
 * une requête HTTP (le noyau a redémarré et l'EntityManager a été vidé).
 */
class StructureAdminDecisionTest extends AbstractE2ETestCase
{
    /** Liste des demandes en attente : les deux décisions y renvoient. */
    private const string PENDING_URL = '/admin/structures/pending';

    /** Page admin Utilisateurs (puces de rôle, bouton « Admin »). */
    private const string USERS_URL = '/admin/users';

    /** Admin qui décide (createAdminUser(), mot de passe « Admin1234! »). */
    private const string ADMIN_EMAIL = 'decision-admin@test.fr';

    /** Objets exacts des deux emails de décision (StructureNotifier). */
    private const string APPROVED_SUBJECT = '[Bazaart] Votre structure est validée';
    private const string REJECTED_SUBJECT = '[Bazaart] Votre demande de compte structure';

    /** Phrases présentes dans TOUT email de validation, ou de refus (témoins du rendu). */
    private const string APPROVED_SENTENCE = 'est validée sur Bazaart.';
    private const string REJECTED_SENTENCE = 'Vous pouvez corriger les informations de votre structure et renvoyer votre demande.';

    /** Email de validation : phrase réservée à un compte qui perd ROLE_ARTIST. */
    private const string NO_LONGER_ARTIST = 'n\'est plus un compte artiste';

    /** Email de validation : phrase réservée à un compte dont l'alerte a été coupée. */
    private const string ALERT_DISABLED = 'alerte email sur les nouvelles opportunités est coupée';

    /** Email de refus : phrase réservée à un compte sans rôle (« Je suis finalement artiste »). */
    private const string CAN_BECOME_ARTIST = 'passer ce compte en compte artiste';

    /** Message des deux décisions quand la demande n'est plus en attente. */
    private const string ALREADY_PROCESSED = 'Cette demande a déjà été traitée.';

    protected function setUp(): void
    {
        parent::setUp();

        // Comme les autres E2E du dépôt : base vidée avant chaque test (emails uniques en plus).
        $this->purgeDatabase();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Validation (D4)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Artiste modératrice qui demande un compte structure, avec une alerte email active.
     * La validation retire ROLE_ARTIST (règle « Structure seulement ») mais garde
     * ROLE_MODERATOR, coupe l'alerte (la ligne reste en base), enregistre l'admin qui a
     * validé, puis envoie UN email à l'adresse de connexion qui annonce ces deux
     * changements. Le message flash donne cette adresse, et la demande quitte la liste.
     */
    public function testValidationRetireRoleArtisteEtEnvoieUnEmail(): void
    {
        $email  = 'decision-artiste-validee@test.fr';
        $artist = $this->createTestUser($email, 'TestPass12!', ['ROLE_ARTIST', 'ROLE_MODERATOR']);
        $profileId = $this->profileId($this->createApplication($artist));
        $this->createResourceAlert($artist);
        $admin = $this->loginAsAdmin();

        $this->openPendingPage();
        $token = $this->decisionToken($profileId, 'activate');
        $this->decide($profileId, 'activate', $token);

        // ── Email : un seul, à l'adresse de connexion (jamais à l'email de contact) ──
        $sent = $this->sentEmail();
        self::assertEmailAddressContains($sent, 'To', $email);
        self::assertEmailAddressNotContains($sent, 'To', 'contact.' . $email);
        self::assertEmailHeaderSame($sent, 'Subject', self::APPROVED_SUBJECT);
        $this->assertEmailBodiesContain($sent, self::NO_LONGER_ARTIST);
        $this->assertEmailBodiesContain($sent, self::ALERT_DISABLED);

        // ── Base : rôles, profil partenaire, validateur, alerte ──────────────────
        $user = $this->reloadUser($email);
        self::assertEqualsCanonicalizing(['ROLE_MODERATOR', 'ROLE_STRUCTURE'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestStatus(), 'Une structure validée n\'a plus de demande en cours.');
        $profile = $user->getOrganizationProfile();
        self::assertNotNull($profile);
        self::assertTrue($profile->isStructurePartner());
        self::assertNotNull($profile->getStructureActivatedAt());
        self::assertSame($admin->getId(), $profile->getStructureActivationValidatedBy()?->getId());
        self::assertNull($profile->getStructureRejectedAt());
        self::assertNotNull($profile->getStructureApplicationAt(), 'La date de la demande est gardée (historique).');

        $alert = $this->em->getRepository(ResourceAlert::class)->findOneBy(['user' => $user]);
        self::assertNotNull($alert, 'La ligne d\'alerte est gardée : seule la notification est coupée.');
        self::assertFalse($alert->isNotifyOnNewResource());

        // ── Message flash et liste des demandes ──────────────────────────────────
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--success', 'est validée. Un email a été envoyé à ' . $email);
        self::assertCount(0, $this->applicationForms($crawler, $profileId), 'La demande validée quitte la liste.');
    }

    /**
     * Admin qui demande un compte structure (rôles stockés ROLE_ADMIN et ROLE_ARTIST,
     * alerte active). Règle unique des admins : il garde ROLE_ARTIST tant qu'il est
     * admin, son alerte n'est pas touchée, et l'email ne lui annonce ni la perte du
     * compte artiste ni la coupure de l'alerte.
     */
    public function testValidationDUnAdminGardeSesRoles(): void
    {
        $email     = 'decision-admin-candidat@test.fr';
        $candidate = $this->createTestUser($email, 'TestPass12!', ['ROLE_ADMIN', 'ROLE_ARTIST']);
        $profileId = $this->profileId($this->createApplication($candidate));
        $this->createResourceAlert($candidate);
        $this->loginAsAdmin();

        $this->openPendingPage();
        $this->decide($profileId, 'activate', $this->decisionToken($profileId, 'activate'));

        $sent = $this->sentEmail();
        self::assertEmailAddressContains($sent, 'To', $email);
        self::assertEmailHeaderSame($sent, 'Subject', self::APPROVED_SUBJECT);
        // Témoin : le corps est bien rendu (sinon les « ne contient pas » seraient vides de sens).
        $this->assertEmailBodiesContain($sent, self::APPROVED_SENTENCE);
        $this->assertEmailBodiesNotContain($sent, self::NO_LONGER_ARTIST);
        $this->assertEmailBodiesNotContain($sent, 'alerte email');

        $user = $this->reloadUser($email);
        self::assertEqualsCanonicalizing(['ROLE_ADMIN', 'ROLE_ARTIST', 'ROLE_STRUCTURE'], $user->getStoredRoles());
        self::assertTrue($user->getOrganizationProfile()?->isStructurePartner());

        $alert = $this->em->getRepository(ResourceAlert::class)->findOneBy(['user' => $user]);
        self::assertNotNull($alert);
        self::assertTrue($alert->isNotifyOnNewResource(), 'L\'alerte d\'un admin n\'est pas coupée.');
    }

    /**
     * Inscription « Structure » (sans rôle) dont la demande est validée : ROLE_STRUCTURE
     * seul, choix d'inscription effacé (la connexion ne renvoie plus vers le formulaire
     * de demande), et un email sans phrase sur le compte artiste ni sur l'alerte (ce
     * compte n'en avait pas).
     */
    public function testValidationDUneOrganisationEnvoieUnEmailSansMentionArtiste(): void
    {
        $email     = 'decision-organisation-validee@test.fr';
        $profileId = $this->profileId($this->createPendingOrganisationUser($email, 'pending')->getOrganizationProfile());
        $this->loginAsAdmin();

        $this->openPendingPage();
        $this->decide($profileId, 'activate', $this->decisionToken($profileId, 'activate'));

        $sent = $this->sentEmail();
        self::assertEmailAddressContains($sent, 'To', $email);
        self::assertEmailHeaderSame($sent, 'Subject', self::APPROVED_SUBJECT);
        // Le nom de la structure figure dans l'email (version texte, non échappée).
        self::assertEmailTextBodyContains($sent, '« Structure candidate E2E »');
        $this->assertEmailBodiesContain($sent, self::APPROVED_SENTENCE);
        $this->assertEmailBodiesNotContain($sent, self::NO_LONGER_ARTIST);
        $this->assertEmailBodiesNotContain($sent, 'alerte email');

        $user = $this->reloadUser($email);
        self::assertSame(['ROLE_STRUCTURE'], $user->getStoredRoles());
        self::assertNull($user->getStructureRequestedAt(), 'La validation efface le choix fait à l\'inscription.');
        self::assertNull($user->getStructureRequestStatus());
        self::assertTrue($user->getOrganizationProfile()?->isStructurePartner());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Refus (D5)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Refus d'une inscription « Structure » : date de refus enregistrée, date de demande
     * gardée, rôles inchangés (toujours aucun), email de refus à l'adresse de connexion
     * qui propose de passer le compte en compte artiste. La demande quitte la liste
     * « Demandes de compte structure » (et donc le badge du menu admin, qui compte cette liste).
     */
    public function testRefusEnregistreLeRefusEtEnvoieUnEmail(): void
    {
        $email   = 'decision-organisation-refusee@test.fr';
        $profile = $this->createPendingOrganisationUser($email, 'pending')->getOrganizationProfile();
        $profileId = $this->profileId($profile);
        $sentAt    = $profile?->getStructureApplicationAt()?->format('Y-m-d H:i:s');
        self::assertNotNull($sentAt);
        $this->loginAsAdmin();

        $this->openPendingPage();
        $this->decide($profileId, 'reject', $this->decisionToken($profileId, 'reject'));

        $sent = $this->sentEmail();
        self::assertEmailAddressContains($sent, 'To', $email);
        self::assertEmailHeaderSame($sent, 'Subject', self::REJECTED_SUBJECT);
        $this->assertEmailBodiesContain($sent, self::CAN_BECOME_ARTIST);

        $user    = $this->reloadUser($email);
        $profile = $user->getOrganizationProfile();
        self::assertNotNull($profile);
        self::assertNotNull($profile->getStructureRejectedAt(), 'Le refus est daté.');
        self::assertSame($sentAt, $profile->getStructureApplicationAt()?->format('Y-m-d H:i:s'), 'La date de demande est gardée.');
        self::assertFalse($profile->isStructurePartner());
        self::assertSame([], $user->getStoredRoles(), 'Un refus ne change pas les rôles.');
        self::assertNotNull($user->getStructureRequestedAt(), 'Le choix d\'inscription reste posé.');
        self::assertSame('rejected', $user->getStructureRequestStatus());

        // Message flash, et la carte disparaît de la liste des demandes en attente.
        $crawler = $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--info', 'est refusée. Un email a été envoyé à ' . $email);
        self::assertCount(0, $this->applicationForms($crawler, $profileId));
        self::assertCount(0, $crawler->filter('article.adm-struct-card'));
        $this->assertSelectorTextContains('.ak-empty', 'Aucune demande en attente.');
        // Même mot que sur les cartes (« Demande envoyée le ») : « demande », jamais
        // « candidature » (mot des candidatures de Mon atelier).
        $this->assertSelectorTextSame('h2.kit-title', 'Demandes de compte structure');
        $this->assertSelectorTextContains('.ak-head .ak-status', '0 demande en attente');
        $this->assertPageTitleSame('Demandes de compte structure — Admin Bazaart');
    }

    /**
     * Refus de la demande d'un artiste : il reste artiste (rôles inchangés), et l'email
     * ne lui propose pas de « passer ce compte en compte artiste » (il l'est déjà).
     */
    public function testRefusDUnArtisteNeProposePasDeDevenirArtiste(): void
    {
        $email     = 'decision-artiste-refusee@test.fr';
        $profileId = $this->profileId($this->createApplication($this->createArtistUser($email)));
        $this->loginAsAdmin();

        $this->openPendingPage();
        $this->decide($profileId, 'reject', $this->decisionToken($profileId, 'reject'));

        $sent = $this->sentEmail();
        self::assertEmailAddressContains($sent, 'To', $email);
        self::assertEmailHeaderSame($sent, 'Subject', self::REJECTED_SUBJECT);
        // Témoin : le corps est bien rendu, avec la phrase commune à tous les refus.
        $this->assertEmailBodiesContain($sent, self::REJECTED_SENTENCE);
        $this->assertEmailBodiesNotContain($sent, self::CAN_BECOME_ARTIST);

        $user = $this->reloadUser($email);
        self::assertSame(['ROLE_ARTIST'], $user->getStoredRoles());
        self::assertSame('rejected', $user->getStructureRequestStatus());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Demande déjà traitée (D4)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Double clic, ou deux onglets : la même validation envoyée deux fois avec le même
     * jeton (toujours valide) ne fait rien la seconde fois : message « déjà traitée »,
     * aucun email, profil inchangé. Un refus envoyé après la validation (jeton lu sur la
     * même page, avant la validation) est refusé de la même façon.
     */
    public function testValidationDUneDemandeDejaTraiteeEstRefusee(): void
    {
        $email     = 'decision-deja-traitee@test.fr';
        $profileId = $this->profileId($this->createPendingOrganisationUser($email, 'pending')->getOrganizationProfile());
        $this->loginAsAdmin();

        // Les deux jetons de la carte, lus avant toute décision.
        $this->openPendingPage();
        $activateToken = $this->decisionToken($profileId, 'activate');
        $rejectToken   = $this->decisionToken($profileId, 'reject');

        // 1. Première validation : faite, un email.
        $this->decide($profileId, 'activate', $activateToken);
        self::assertEmailCount(1);
        $activatedAt = $this->reloadProfile($email)->getStructureActivatedAt()?->format('Y-m-d H:i:s');
        self::assertNotNull($activatedAt);
        // Affiche (et consomme) le message de succès de cette première validation.
        $this->client->followRedirect();
        $this->assertSelectorExists('.flash--success');

        // 2. Même validation, même jeton : refusée, aucun email.
        $this->decide($profileId, 'activate', $activateToken);
        self::assertEmailCount(0);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--error', self::ALREADY_PROCESSED);
        $this->assertSelectorNotExists('.flash--success');

        // 3. Refus après la validation : refusé aussi, aucun email.
        $this->decide($profileId, 'reject', $rejectToken);
        self::assertEmailCount(0);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--error', self::ALREADY_PROCESSED);

        // Rien n'a bougé depuis la première validation.
        $user    = $this->reloadUser($email);
        $profile = $user->getOrganizationProfile();
        self::assertNotNull($profile);
        self::assertTrue($profile->isStructurePartner());
        self::assertNull($profile->getStructureRejectedAt(), 'Le refus tardif n\'a rien enregistré.');
        self::assertSame($activatedAt, $profile->getStructureActivatedAt()?->format('Y-m-d H:i:s'));
        self::assertSame(['ROLE_STRUCTURE'], $user->getStoredRoles());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Pages admin (D3, D8)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Page Utilisateurs : puces de la colonne « Rôles » selon l'état de la demande.
     *   - inscription « Structure », demande à envoyer ou envoyée : « Structure en attente » ;
     *   - artiste qui candidate (état C) : « Artiste » et « Structure en attente » ;
     *   - demande refusée : « Structure refusée » ;
     *   - aucun de ces comptes n'a la puce « User », qui reste celle d'un membre sans
     *     rôle ni demande (témoin : un tel compte l'a bien).
     * Le type de structure s'affiche aussi dans la colonne « Organisation » (D8).
     */
    public function testPageUtilisateursAfficheLesPucesDeDemande(): void
    {
        $toSend   = 'decision-puces-a-envoyer@test.fr';
        $pending  = 'decision-puces-en-attente@test.fr';
        $artist   = 'decision-puces-artiste@test.fr';
        $rejected = 'decision-puces-refusee@test.fr';
        $member   = 'decision-puces-membre@test.fr';
        $this->createPendingOrganisationUser($toSend);
        $this->createPendingOrganisationUser($pending, 'pending');
        $this->createApplication($this->createArtistUser($artist));
        $this->createPendingOrganisationUser($rejected, 'rejected');
        $this->createRegularUser($member);
        $this->loginAsAdmin();

        $crawler = $this->client->request('GET', self::USERS_URL);
        $this->assertResponseIsSuccessful();

        self::assertSame(['Structure en attente'], $this->roleChips($crawler, $toSend));
        self::assertSame(['Structure en attente'], $this->roleChips($crawler, $pending));
        self::assertSame(['Artiste', 'Structure en attente'], $this->roleChips($crawler, $artist));
        self::assertSame(['Structure refusée'], $this->roleChips($crawler, $rejected));
        self::assertSame(['User'], $this->roleChips($crawler, $member), 'Témoin : la puce « User » existe bien.');

        // Infobulle de la demande à envoyer : le choix s'appelle « Structure » sur /register.
        self::assertSame(
            'Inscription « Structure » : formulaire structure pas encore envoyé',
            $this->userRow($crawler, $toSend)->filter('.adm-role-chip--pending')->attr('title'),
        );

        // Colonne « Organisation » : nom et type de la structure demandée (D8).
        $organisationCell = $this->userRow($crawler, $pending)->filter('td')->eq(3)->text();
        self::assertStringContainsString('Structure candidate E2E', $organisationCell);
        self::assertStringContainsString(StructureType::Association->label(), $organisationCell);
    }

    /**
     * Liste « Demandes de compte structure » : chaque carte montre le type de structure (D8),
     * et la puce « Compte artiste » signale un artiste que la validation fera passer en
     * compte structure. Une adresse web « javascript: » enregistrée directement en base
     * (demande antérieure à la validation serveur) s'affiche en texte, jamais en lien ;
     * une adresse https:// reste un vrai lien (témoin).
     */
    public function testListeDesDemandesAfficheLeTypeEtLeCompteArtiste(): void
    {
        // Artiste candidat : type Association (createApplication()), site en https://.
        $artistEmail   = 'decision-liste-artiste@test.fr';
        $artistProfile = $this->createApplication($this->createArtistUser($artistEmail));
        $artistProfile->setWebsiteUrl('https://www.collectif-e2e.fr');

        // Inscription « Structure » : type Galerie, adresse javascript: écrite en base.
        $organisationEmail   = 'decision-liste-organisation@test.fr';
        $organisationProfile = $this->createPendingOrganisationUser($organisationEmail, 'pending')->getOrganizationProfile();
        self::assertNotNull($organisationProfile);
        $organisationProfile
            ->setStructureType(StructureType::Gallery)
            ->setWebsiteUrl('javascript:alert(1)');
        $this->em->flush();
        $this->loginAsAdmin();

        $crawler = $this->openPendingPage();

        // Carte de l'artiste : type, puce « Compte artiste », lien vers son site.
        $artistCard = $this->applicationCard($crawler, $artistEmail);
        self::assertSame(StructureType::Association->label(), trim($this->infoValue($artistCard, 'Type de structure')->text()));
        self::assertSame('Compte artiste', trim($artistCard->filter('.adm-role-chip--artist')->text()));
        self::assertCount(1, $this->infoValue($artistCard, 'Site web')->filter('a[href="https://www.collectif-e2e.fr"]'));

        // Carte de l'inscription « Structure » : son type, pas de puce « Compte artiste ».
        $organisationCard = $this->applicationCard($crawler, $organisationEmail);
        self::assertSame(StructureType::Gallery->label(), trim($this->infoValue($organisationCard, 'Type de structure')->text()));
        self::assertCount(0, $organisationCard->filter('.adm-role-chip--artist'));

        // Adresse javascript: affichée telle quelle, sans aucun lien.
        $website = $this->infoValue($organisationCard, 'Site web');
        self::assertSame('javascript:alert(1)', trim($website->text()));
        self::assertCount(0, $website->filter('a'), 'Une adresse javascript: ne devient jamais un lien.');
        self::assertCount(0, $crawler->filter('a[href*="javascript:"]'));
    }

    // ═════════════════════════════════════════════════════════════════════
    // Bouton « Admin » de la page Utilisateurs (ADR-0046, §1)
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Rétrogradation (POST /admin/users/{id}/toggle-admin sur un admin), calculée sur
     * les rôles stockés :
     *   - structure validée et admin : redevient structure seule ;
     *   - admin validé comme structure (il gardait ROLE_ARTIST tant qu'il était admin) :
     *     perd aussi ROLE_ARTIST (règle « Structure seulement ») ;
     *   - admin qui a une demande de compte structure en cours : aucun rôle (il n'est
     *     pas artiste, la décision de l'équipe tranchera) ;
     *   - admin sans demande : ROLE_ARTIST, comme avant (ADR-0029).
     * Dans tous les cas, la colonne users.roles reste une liste JSON (array_filter()
     * laisse des trous dans les clés : setRoles() doit les retirer).
     *
     * Alerte email des nouvelles opportunités (créée quand le compte avait le matching,
     * par la hiérarchie de ROLE_ADMIN) : coupée pour les trois comptes qui finissent
     * sans ROLE_ARTIST (ils perdent le matching), gardée pour l'admin qui redevient
     * artiste. Même règle qu'à la validation (ADR-0046, D4) : sans abonnement, la
     * page de réglage des alertes leur serait fermée.
     */
    public function testRetrogradationAdminNeDonnePasRoleArtisteAUneStructure(): void
    {
        $structureAdmin = $this->createStructureUser('decision-retro-structure-admin@test.fr');
        $structureAdmin->setRoles(['ROLE_STRUCTURE', 'ROLE_ADMIN']);
        $validatedAdmin = $this->createStructureUser('decision-retro-admin-valide@test.fr');
        $validatedAdmin->setRoles(['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);
        $this->em->flush();
        $candidateAdmin = $this->createTestUser('decision-retro-admin-demande@test.fr', 'TestPass12!', ['ROLE_ADMIN']);
        $this->createApplication($candidateAdmin);
        $plainAdmin = $this->createTestUser('decision-retro-admin-simple@test.fr', 'TestPass12!', ['ROLE_ADMIN']);
        foreach ([$structureAdmin, $validatedAdmin, $candidateAdmin, $plainAdmin] as $admin) {
            $this->createResourceAlert($admin);
        }

        // Rôles attendus après la rétrogradation, et alerte encore active ou non, par compte.
        $cases = [
            [$this->userId($structureAdmin), ['ROLE_STRUCTURE'], false],
            [$this->userId($validatedAdmin), ['ROLE_STRUCTURE'], false],
            [$this->userId($candidateAdmin), [], false],
            [$this->userId($plainAdmin), ['ROLE_ARTIST'], true],
        ];
        $this->loginAsAdmin();

        // Jetons lus sur la page Utilisateurs (un par compte), avant toute action.
        $this->client->request('GET', self::USERS_URL);
        $this->assertResponseIsSuccessful();
        $tokens = [];
        foreach ($cases as [$userId]) {
            $tokens[$userId] = $this->toggleToken($userId);
        }

        foreach ($cases as [$userId, $expectedRoles, $alertStillActive]) {
            $this->client->request('POST', sprintf('/admin/users/%d/toggle-admin', $userId), ['_token' => $tokens[$userId]]);
            $this->assertResponseRedirects(self::USERS_URL);

            $user = $this->reloadUserById($userId);
            self::assertEqualsCanonicalizing($expectedRoles, $user->getStoredRoles(), sprintf('Rôles de %s après la rétrogradation.', $user->getEmail()));
            self::assertSame('array', $this->storedRolesJsonType($userId), sprintf('Rôles de %s stockés en liste JSON.', $user->getEmail()));

            // Coupée, pas supprimée : la ligne de réglage reste en base.
            $alert = $this->em->getRepository(ResourceAlert::class)->findOneBy(['user' => $user]);
            self::assertNotNull($alert, sprintf('L\'alerte de %s ne doit pas être supprimée.', $user->getEmail()));
            self::assertSame($alertStillActive, $alert->isNotifyOnNewResource(), sprintf('Alerte de %s après la rétrogradation.', $user->getEmail()));
        }

        // La demande de l'admin candidat est toujours là : elle sera tranchée par l'équipe.
        self::assertSame('pending', $this->reloadUserById($cases[2][0])->getStructureRequestStatus());

        // Les quatre messages s'affichent ensemble (aucune redirection n'a été suivie) :
        // le premier est celui du premier compte traité.
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--success', '"decision-retro-structure-admin@test.fr" n\'est plus administrateur.');
    }

    /**
     * Message affiché à l'admin quand la rétrogradation coupe l'alerte email d'un
     * compte (ici une structure validée qui était admin) : il le dit, pour que
     * l'équipe puisse répondre si la personne s'étonne de ne plus rien recevoir.
     * Un admin qui redevient artiste garde son alerte : le message n'en parle pas.
     */
    public function testRetrogradationDUneStructureDitQueLAlerteEstCoupee(): void
    {
        $structureAdmin = $this->createStructureUser('decision-retro-alerte@test.fr');
        $structureAdmin->setRoles(['ROLE_STRUCTURE', 'ROLE_ARTIST', 'ROLE_ADMIN']);
        $this->em->flush();
        $this->createResourceAlert($structureAdmin);
        $plainAdmin = $this->createTestUser('decision-retro-alerte-artiste@test.fr', 'TestPass12!', ['ROLE_ADMIN']);
        $this->createResourceAlert($plainAdmin);
        $structureId = $this->userId($structureAdmin);
        $plainId     = $this->userId($plainAdmin);
        $this->loginAsAdmin();

        $this->client->request('GET', self::USERS_URL);
        $this->assertResponseIsSuccessful();
        $structureToken = $this->toggleToken($structureId);
        $plainToken     = $this->toggleToken($plainId);

        // Structure : le message dit que l'alerte est coupée.
        $this->client->request('POST', sprintf('/admin/users/%d/toggle-admin', $structureId), ['_token' => $structureToken]);
        $this->assertResponseRedirects(self::USERS_URL);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--success', '"decision-retro-alerte@test.fr" n\'est plus administrateur.');
        $this->assertSelectorTextContains('.flash--success', 'Son alerte email sur les nouvelles opportunités est coupée : ce compte n\'a plus accès au matching.');

        // Ancien admin redevenu artiste : rien sur l'alerte, qui reste active.
        $this->client->request('POST', sprintf('/admin/users/%d/toggle-admin', $plainId), ['_token' => $plainToken]);
        $this->assertResponseRedirects(self::USERS_URL);
        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--success', '"decision-retro-alerte-artiste@test.fr" n\'est plus administrateur.');
        $this->assertSelectorTextNotContains('.flash--success', 'Son alerte email');
    }

    /**
     * Promotion d'un artiste : ROLE_ADMIN s'ajoute à ses rôles stockés, et la colonne
     * users.roles reste une liste JSON (json_typeof = 'array'). L'ancien calcul pouvait
     * écrire un objet {"0":…,"2":…}, que l'opérateur @> et la migration ne voient pas.
     */
    public function testPromotionAdminStockeUneListeJson(): void
    {
        $email  = 'decision-promotion@test.fr';
        $userId = $this->userId($this->createArtistUser($email));
        $this->loginAsAdmin();

        $this->client->request('GET', self::USERS_URL);
        $this->assertResponseIsSuccessful();
        $token = $this->toggleToken($userId);

        $this->client->request('POST', sprintf('/admin/users/%d/toggle-admin', $userId), ['_token' => $token]);
        $this->assertResponseRedirects(self::USERS_URL);

        self::assertEqualsCanonicalizing(['ROLE_ARTIST', 'ROLE_ADMIN'], $this->reloadUser($email)->getStoredRoles());
        self::assertSame('array', $this->storedRolesJsonType($userId));

        $this->client->followRedirect();
        $this->assertSelectorTextContains('.flash--success', '"' . $email . '" est maintenant administrateur.');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Helpers
    // ═════════════════════════════════════════════════════════════════════

    /** Crée l'admin qui décide et le connecte (loginAs()) ; renvoie son compte. */
    private function loginAsAdmin(): User
    {
        $admin = $this->createAdminUser(self::ADMIN_EMAIL);
        $this->loginAs($admin);

        return $admin;
    }

    /** Ouvre la liste des demandes en attente (le compte connecté doit être admin). */
    private function openPendingPage(): Crawler
    {
        $crawler = $this->client->request('GET', self::PENDING_URL);
        $this->assertResponseIsSuccessful();

        return $crawler;
    }

    /**
     * Jeton CSRF d'une décision, lu dans la page des demandes en attente déjà ouverte
     * (openPendingPage()). $action : 'activate' (valider) ou 'reject' (refuser).
     */
    private function decisionToken(int $profileId, string $action): string
    {
        $token = $this->getCsrfTokenFromHtml(sprintf(
            'form[action$="/structures/%d/%s"] input[name="_token"]',
            $profileId,
            $action,
        ));
        self::assertNotSame('', $token, sprintf('La carte de la demande %d doit proposer « %s ».', $profileId, $action));

        return $token;
    }

    /** Envoie une décision ; les deux routes renvoient toujours vers la liste des demandes. */
    private function decide(int $profileId, string $action, string $token): void
    {
        $this->client->request('POST', sprintf('/admin/structures/%d/%s', $profileId, $action), ['_token' => $token]);
        $this->assertResponseRedirects(self::PENDING_URL);
    }

    /** Formulaires de décision (valider et refuser) d'une demande dans la liste affichée. */
    private function applicationForms(Crawler $crawler, int $profileId): Crawler
    {
        return $crawler->filter(sprintf(
            'form[action$="/structures/%1$d/activate"], form[action$="/structures/%1$d/reject"]',
            $profileId,
        ));
    }

    /** Carte de la liste des demandes, retrouvée par l'email de connexion du compte. */
    private function applicationCard(Crawler $crawler, string $email): Crawler
    {
        $card = $crawler->filterXPath(sprintf(
            '//article[contains(concat(" ", normalize-space(@class), " "), " adm-struct-card ")]'
            . '[.//div[contains(@class, "adm-struct-card__user")]/span[normalize-space(.) = "%s"]]',
            $email,
        ));
        self::assertCount(1, $card, sprintf('Une carte de demande doit exister pour %s.', $email));

        return $card;
    }

    /** Valeur d'une information de la carte (« Type de structure », « Site web »…). */
    private function infoValue(Crawler $card, string $label): Crawler
    {
        $value = $card->filterXPath(sprintf(
            './/div[div[contains(@class, "adm-info-item__label")][normalize-space(.) = "%s"]]'
            . '/div[contains(@class, "adm-info-item__value")]',
            $label,
        ));
        self::assertCount(1, $value, sprintf('La carte doit afficher « %s ».', $label));

        return $value;
    }

    /** Ligne du tableau de la page Utilisateurs, retrouvée par l'email (1re colonne). */
    private function userRow(Crawler $crawler, string $email): Crawler
    {
        $row = $crawler->filterXPath(sprintf('//tbody/tr[td[1]/strong[normalize-space(.) = "%s"]]', $email));
        self::assertCount(1, $row, sprintf('Le compte %s doit figurer dans la page Utilisateurs.', $email));

        return $row;
    }

    /**
     * Puces de la colonne « Rôles » d'un compte, dans l'ordre d'affichage.
     *
     * @return list<string>
     */
    private function roleChips(Crawler $crawler, string $email): array
    {
        return array_values($this->userRow($crawler, $email)
            ->filter('td')->eq(1)
            ->filter('.ak-status')
            ->each(static fn (Crawler $chip): string => trim($chip->text())));
    }

    /** Jeton du bouton « Admin » d'un compte, lu dans la page Utilisateurs déjà ouverte. */
    private function toggleToken(int $userId): string
    {
        $token = $this->getCsrfTokenFromHtml(sprintf('form[action$="/users/%d/toggle-admin"] input[name="_token"]', $userId));
        self::assertNotSame('', $token, sprintf('Le compte %d doit avoir le bouton « Admin ».', $userId));

        return $token;
    }

    /** Type JSON de la colonne users.roles en base : 'array' pour une liste, 'object' sinon. */
    private function storedRolesJsonType(int $userId): string
    {
        $type = $this->em->getConnection()->fetchOne('SELECT json_typeof(roles) FROM users WHERE id = :id', ['id' => $userId]);
        self::assertIsString($type);

        return $type;
    }

    /**
     * Le seul email réellement envoyé par la dernière requête.
     *
     * Le mailer passe par Messenger (transport synchrone) : Symfony journalise d'abord
     * une copie « mise en file », puis l'email envoyé. assertEmailCount() ne compte que
     * le second ; on lit donc celui-là, et non simplement le premier message du journal.
     */
    private function sentEmail(): TemplatedEmail
    {
        self::assertEmailCount(1);
        $sent = array_values(array_filter(
            self::getMailerEvents(),
            static fn ($event): bool => !$event->isQueued(),
        ));
        $email = $sent[0]->getMessage();
        self::assertInstanceOf(TemplatedEmail::class, $email);

        return $email;
    }

    /** La phrase figure dans les deux versions de l'email (texte et HTML). */
    private function assertEmailBodiesContain(TemplatedEmail $email, string $text): void
    {
        self::assertEmailTextBodyContains($email, $text);
        self::assertEmailHtmlBodyContains($email, $text);
    }

    /** La phrase ne figure dans aucune des deux versions de l'email. */
    private function assertEmailBodiesNotContain(TemplatedEmail $email, string $text): void
    {
        self::assertEmailTextBodyNotContains($email, $text);
        self::assertEmailHtmlBodyNotContains($email, $text);
    }

    /** Identifiant d'un profil enregistré (il doit exister). */
    private function profileId(?OrganizationProfile $profile): int
    {
        self::assertNotNull($profile);
        $id = $profile->getId();
        self::assertNotNull($id);

        return $id;
    }

    /** Identifiant d'un compte enregistré. */
    private function userId(User $user): int
    {
        $id = $user->getId();
        self::assertNotNull($id);

        return $id;
    }

    /** Compte relu en base (identity map vidée : les requêtes HTTP l'ont modifié). */
    private function reloadUser(string $email): User
    {
        $this->em->clear();
        $user = $this->em->getRepository(User::class)->findOneBy(['email' => $email]);
        self::assertNotNull($user, sprintf('Le compte %s doit exister.', $email));

        return $user;
    }

    /** Comme reloadUser(), par identifiant. */
    private function reloadUserById(int $userId): User
    {
        $this->em->clear();
        $user = $this->em->find(User::class, $userId);
        self::assertNotNull($user, sprintf('Le compte %d doit exister.', $userId));

        return $user;
    }

    /** Profil d'organisation du compte, relu en base ; il doit exister. */
    private function reloadProfile(string $email): OrganizationProfile
    {
        $profile = $this->reloadUser($email)->getOrganizationProfile();
        self::assertNotNull($profile, sprintf('Le compte %s doit avoir un profil de structure.', $email));

        return $profile;
    }
}
