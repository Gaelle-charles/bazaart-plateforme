<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ArtistProfile;
use App\Entity\OrganizationProfile;
use App\Entity\ResourceAlert;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\StructureType;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use SymfonyCasts\Bundle\VerifyEmail\Generator\VerifyEmailTokenGenerator;
use SymfonyCasts\Bundle\VerifyEmail\Util\VerifyEmailQueryUtility;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelper;

/**
 * AbstractE2ETestCase — Classe de base pour tous les tests fonctionnels E2E.
 *
 * Cette classe fournit :
 *   1. Des méthodes helper pour créer rapidement un utilisateur de test en BDD
 *   2. Des méthodes helper pour se connecter avec $client->loginUser()
 *   3. Un setUp() qui s'assure que la base de test est propre entre chaque test
 *
 * Pourquoi WebTestCase ?
 *   WebTestCase (from symfony/framework-bundle) fournit :
 *   - static::createClient() → un KernelBrowser qui simule des requêtes HTTP
 *   - $client->loginUser($user) → connexion sans passer par le formulaire HTML
 *   - accès au container de services Symfony (pour les repositories, etc.)
 *
 * Convention d'isolation des tests :
 *   Chaque test repart d'une base propre. On tronque les tables dans setUp()
 *   SANS recréer les migrations (trop lent). On insère uniquement les données
 *   nécessaires à chaque test via des méthodes helper.
 *
 * Pourquoi pas DAMA/DoctrineTestBundle (transactions) ?
 *   Le bundle n'est pas installé et son installation ajouterait une dépendance
 *   non triviale. L'approche par truncate + helpers est suffisante pour V1.
 */
abstract class AbstractE2ETestCase extends WebTestCase
{
    /**
     * Référence au browser HTTP Symfony.
     * Initialisé dans setUp() — partagé dans toute la sous-classe.
     */
    protected KernelBrowser $client;

    /**
     * EntityManager pour les assertions de BDD dans les tests.
     * Obtenu depuis le container Symfony du kernel de test.
     */
    protected EntityManagerInterface $em;

    // ─── Initialisation ───────────────────────────────────────────────────────

    /**
     * setUp() est appelé avant CHAQUE méthode de test.
     *
     * On crée un nouveau client à chaque test pour isoler les états de session.
     * On récupère aussi l'EntityManager pour pouvoir interroger la BDD dans les tests.
     *
     * Note : on ne tronque pas la base ici. Chaque classe de test qui crée des
     * données appelle purgeDatabase() dans son propre setUp(), donc avant chacun de
     * ses tests, puis crée ses données via createTestUser() etc. Les rares classes
     * qui ne l'appellent pas ne laissent rien en base : pages publiques, emails sans
     * compte, ou transaction annulée à la fin de chaque test (StructureRolesMigrationTest).
     */
    protected function setUp(): void
    {
        parent::setUp();

        // Crée le browser HTTP Symfony — c'est lui qui simule GET, POST, etc.
        // followRedirects(false) → on ne suit pas les redirections automatiquement
        // pour pouvoir asserter les status codes 302 et les headers Location.
        $this->client = static::createClient();
        $this->client->followRedirects(false);

        // Récupère l'EntityManager depuis le container du kernel de test.
        // Le container est accessible via static::getContainer() (Symfony 5.3+).
        $this->em = static::getContainer()->get('doctrine.orm.entity_manager');
    }

    // ─── Nettoyage de la base ─────────────────────────────────────────────────

    /**
     * Vide les tables dans l'ordre inverse des dépendances FK.
     * Appelé manuellement dans les tests qui ont besoin d'un état connu.
     *
     * On utilise TRUNCATE ... CASCADE pour ne pas avoir à gérer l'ordre des FK.
     * PostgreSQL propage la troncature aux tables liées par les FK.
     *
     * ⚠️ DANGER : ne JAMAIS appeler sur la base de dev ou prod.
     *    Cette méthode est réservée à l'environnement de test.
     */
    protected function purgeDatabase(): void
    {
        // On désactive temporairement les contraintes FK pour le TRUNCATE
        // (PostgreSQL ne supporte pas TRUNCATE sans CASCADE pour les tables liées)
        $conn = $this->em->getConnection();

        // Tronque les tables dans l'ordre inverse des dépendances.
        // ⚠️ Mettre à jour cette liste si de nouvelles tables sont créées.
        //    Dernières mises à jour : scraped_resources (ScrapedOfferClosedLastYearTest) et
        //    scraping_sources (ArchivedScrapedOfferTest). Aucune autre table n'y est liée :
        //    CASCADE ne les vidait donc jamais.
        $conn->executeStatement('TRUNCATE TABLE
            association_project_documents,
            association_project_blocks,
            association_projects,
            project_opportunity_reviews,
            project_association_profile_disciplines,
            project_association_profiles,
            project_activities,
            project_attachments,
            project_task_comments,
            project_subtasks,
            project_task_labels,
            project_task_assignees,
            project_tasks,
            project_notes,
            project_labels,
            project_member_profiles,
            project_drive_connections,
            projects,
            match_consultations,
            subscriptions,
            lesson_progresses,
            course_enrollments,
            lesson_resources,
            lessons,
            course_modules,
            courses,
            live_attendees,
            lives,
            messages,
            conversation_participants,
            conversations,
            forum_replies,
            forum_threads,
            forum_categories,
            resource_alerts,
            resource_favorites,
            opportunity_applications,
            resources,
            resource_types,
            scraped_resources,
            scraping_sources,
            notifications,
            artist_disciplines,
            disciplines,
            organization_profiles,
            artist_profiles,
            users
            RESTART IDENTITY CASCADE
        ');

        // Vide l'identity map de Doctrine pour éviter les objets "fantômes"
        // (entités en mémoire qui ne correspondent plus à la BDD)
        $this->em->clear();
    }

    // ─── Helpers de création d'utilisateurs ──────────────────────────────────

    /**
     * Crée et persiste un utilisateur de test en BDD.
     *
     * @param string   $email    Email de l'utilisateur
     * @param string   $password Mot de passe EN CLAIR (sera haché avant persistance)
     * @param string[] $roles    Rôles Symfony (ex: ['ROLE_ARTIST'])
     * @param bool     $verified Compte vérifié ?
     *
     * @return User L'entité persistée (avec son ID)
     */
    protected function createTestUser(
        string $email,
        string $password,
        array $roles = [],
        bool $verified = true,
    ): User {
        // Récupère le service de hachage de mot de passe depuis le container
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);

        $user = new User();
        $user
            ->setEmail($email)
            ->setRoles($roles)
            ->setIsVerified($verified)
            ->setPassword(
                // Hache le mot de passe en clair avec bcrypt (cost: 4 en test = rapide)
                $hasher->hashPassword($user, $password)
            );

        $this->em->persist($user);
        $this->em->flush();

        // Recharge depuis la BDD pour avoir l'ID généré par la séquence PostgreSQL
        $this->em->refresh($user);

        return $user;
    }

    /**
     * Crée un utilisateur artiste avec les rôles appropriés.
     * Raccourci pour éviter de répéter les rôles dans chaque test.
     *
     * Note : le mot de passe respecte la politique CDC §9 (10 chars, 1 maj, 1 chiffre)
     * bien que ces utilisateurs soient créés directement en BDD (pas via le DTO).
     */
    protected function createArtistUser(string $email = 'artiste@test.fr'): User
    {
        return $this->createTestUser(
            email:    $email,
            // Conforme CDC §9 : 10 chars, majuscule, chiffre
            password: 'TestPass12!',
            roles:    ['ROLE_ARTIST'],
        );
    }

    /**
     * Crée un utilisateur admin.
     */
    protected function createAdminUser(string $email = 'admin@test.fr'): User
    {
        return $this->createTestUser(
            email:    $email,
            // Conforme CDC §9 : 10 chars, majuscule, chiffre
            password: 'Admin1234!',
            roles:    ['ROLE_ADMIN'],
        );
    }

    /**
     * Crée un utilisateur standard (ROLE_USER seulement).
     */
    protected function createRegularUser(string $email = 'user@test.fr'): User
    {
        return $this->createTestUser(
            email:    $email,
            // Conforme CDC §9 : 10 chars, majuscule, chiffre
            password: 'TestPass12!',
            roles:    [],
        );
    }

    // ─── Helper de création de profil organisation ────────────────────────

    /**
     * Crée et persiste un OrganizationProfile pour un utilisateur donné.
     *
     * Nécessaire pour les tests de soumission de ressources, car le formulaire
     * /resources/submit affiche un message d'erreur si l'utilisateur n'a pas
     * d'OrganizationProfile (comportement du template submit.html.twig).
     *
     * @param User   $user             L'utilisateur propriétaire du profil
     * @param string $name             Nom de l'organisation
     * @param bool   $isStructure      L'organisation est-elle partenaire structure ?
     *
     * @return \App\Entity\OrganizationProfile Le profil persisté
     */
    protected function createOrganizationProfile(
        User $user,
        string $name = 'Organisation Test E2E',
        bool $isStructure = false,
    ): \App\Entity\OrganizationProfile {
        $org = new \App\Entity\OrganizationProfile();
        $org
            ->setUser($user)
            ->setName($name)
            ->setDescription('Organisation créée pour les tests E2E automatisés.')
            ->setIsVerified(true)
            ->setIsStructurePartner($isStructure);

        $this->em->persist($org);
        $this->em->flush();

        return $org;
    }

    // ─── Helpers « structures » (ADR-0046) ───────────────────────────────────
    //
    // Les quatre états d'un compte (ADR-0046, §2) :
    //   A. artiste ................................ createArtistUser()
    //   B. structure en attente (inscription « Structure ») :
    //        'to_send', 'pending' ou 'rejected' ... createPendingOrganisationUser()
    //   C. artiste qui demande à devenir structure  createArtistUser() + createApplication()
    //   D. structure validée ...................... createStructureUser()
    //
    // Tous ces comptes ont le mot de passe « TestPass12! » (conforme CDC §9), pour
    // pouvoir passer par loginThroughForm() quand le test vérifie la redirection
    // après connexion. Leur onboarding n'est PAS marqué comme fait (valeur par défaut),
    // pour que les gardes d'onboarding soient réellement testées.
    //
    // Les helpers qui reçoivent un compte (createApplication(), createArtistProfile(),
    // createActiveSubscription(), createResourceAlert()) acceptent aussi un compte créé
    // avant une requête HTTP : il est relu en base s'il a été détaché (managedUser()).

    /**
     * Crée un compte inscrit comme « Structure » (choix « organisation » sur /register,
     * état B) : rôles stockés [], marqueur structureRequestedAt = maintenant, compte
     * vérifié, mot de passe « TestPass12! ».
     *
     * Le marqueur reste posé quelle que soit l'étape, comme en vrai : il n'est effacé
     * qu'à la validation ou par « Je suis finalement artiste ».
     *
     * @param string $status état voulu de User::getStructureRequestStatus() :
     *                       - 'to_send'  : demande pas encore envoyée (aucun profil) ;
     *                       - 'pending'  : demande envoyée (profil de createApplication()) ;
     *                       - 'rejected' : demande refusée (createApplication($user, true)).
     *
     * @throws \InvalidArgumentException pour un autre état (faute de frappe dans un test)
     */
    protected function createPendingOrganisationUser(string $email, string $status = 'to_send'): User
    {
        if (!in_array($status, ['to_send', 'pending', 'rejected'], true)) {
            throw new \InvalidArgumentException(sprintf(
                'État de demande inconnu « %s » : attendu to_send, pending ou rejected.',
                $status,
            ));
        }

        $user = $this->createTestUser(
            email:    $email,
            password: 'TestPass12!',
            roles:    [],
        );
        $user->setStructureRequestedAt(new \DateTimeImmutable());
        $this->em->flush();

        if ($status !== 'to_send') {
            $this->createApplication($user, rejected: $status === 'rejected');
        }

        return $user;
    }

    /**
     * Crée une structure validée (état D) : rôles stockés ['ROLE_STRUCTURE'], sans
     * ROLE_ARTIST (règle « Structure seulement »), compte vérifié, mot de passe
     * « TestPass12! », et profil partenaire tel que le laisse la validation :
     * isStructurePartner = true, structureActivatedAt (la veille), date de demande
     * gardée (il y a 3 jours), type Association, email de contact « contact.<email> ».
     *
     * Les deux côtés de la relation sont posés (setUser() puis
     * User::setOrganizationProfile()), puis refresh() relit le compte en base.
     * Pour une structure qui était artiste, ajouter createArtistProfile() (ancien
     * profil gardé en base).
     */
    protected function createStructureUser(string $email, string $name = 'Structure Test E2E'): User
    {
        $user = $this->createTestUser(
            email:    $email,
            password: 'TestPass12!',
            roles:    ['ROLE_STRUCTURE'],
        );

        $profile = new OrganizationProfile();
        // setUser() AVANT User::setOrganizationProfile() : cette dernière lit getUser(),
        // et OrganizationProfile::$user est une propriété typée sans valeur par défaut.
        $profile
            ->setUser($user)
            ->setName($name)
            ->setStructureType(StructureType::Association)
            ->setContactEmail('contact.' . $email)
            ->setIsStructurePartner(true)
            ->setStructureApplicationAt(new \DateTime('-3 days'))
            ->setStructureActivatedAt(new \DateTime('-1 day'));
        $user->setOrganizationProfile($profile);

        $this->em->persist($profile);
        $this->em->flush();
        $this->em->refresh($user);

        return $user;
    }

    /**
     * Enregistre une demande de compte structure envoyée (ou refusée) pour un compte
     * existant, sans toucher à ses rôles : par exemple un artiste qui demande à devenir
     * structure (état C), ou un compte inscrit comme « Structure » (état B).
     *
     * Le profil d'organisation du compte est réutilisé s'il existe (relation OneToOne,
     * user_id unique) ; sinon un profil est créé : nom « Structure candidate E2E »,
     * email de contact « contact.<email de connexion> » (distinct de l'email de
     * connexion, auquel partent les emails de décision).
     *
     * Dates : demande envoyée la veille. Si $rejected : demande il y a 3 jours et refus
     * la veille. Ces dates passées garantissent qu'un renvoi fait pendant le test donne
     * une date de demande plus récente, même dans la même seconde.
     */
    protected function createApplication(User $user, bool $rejected = false): OrganizationProfile
    {
        // Compte relu en base s'il a été détaché par une requête HTTP (voir managedUser()).
        $user    = $this->managedUser($user);
        $profile = $user->getOrganizationProfile();
        if ($profile === null) {
            $profile = new OrganizationProfile();
            // Même ordre que createStructureUser() : setUser() d'abord.
            $profile
                ->setUser($user)
                ->setName('Structure candidate E2E');
            $user->setOrganizationProfile($profile);
        }

        if ($profile->getContactEmail() === null) {
            $profile->setContactEmail('contact.' . $user->getEmail());
        }

        $profile
            ->setStructureType(StructureType::Association)
            ->setStructureApplicationAt(new \DateTime($rejected ? '-3 days' : '-1 day'))
            ->setStructureRejectedAt($rejected ? new \DateTimeImmutable('-1 day') : null);

        $this->em->persist($profile);
        $this->em->flush();

        return $profile;
    }

    // ─── Helpers de profil artiste, d'abonnement et d'alerte ─────────────────

    /**
     * Crée un profil artiste minimal (nom d'artiste seulement) pour un compte existant.
     * Sert aussi à simuler l'ANCIEN profil artiste d'une structure validée, que la règle
     * « Structure seulement » garde en base (ADR-0046). Même forme que
     * SwipeLotCTest::createArtistProfileForUser().
     */
    protected function createArtistProfile(User $user, string $displayName): ArtistProfile
    {
        $user    = $this->managedUser($user);
        $profile = new ArtistProfile();
        // User::setArtistProfile() appelle setUser() : les deux côtés de la relation
        // sont posés, et $user->getArtistProfile() répond tout de suite.
        $user->setArtistProfile($profile);
        $profile->setDisplayName($displayName);

        $this->em->persist($profile);
        $this->em->flush();

        return $profile;
    }

    /**
     * Crée un abonnement Stripe actif : statut 'active', plan mensuel, fin de période
     * dans 30 jours (Subscription::isActive() vrai). Identifiants Stripe aléatoires :
     * stripe_subscription_id est unique en base. Même forme que
     * PaywallLotDTest::creerAbonnementActif().
     */
    protected function createActiveSubscription(User $user): Subscription
    {
        $subscription = new Subscription();
        $subscription
            ->setUser($this->managedUser($user))
            ->setStripeSubscriptionId('sub_test_' . bin2hex(random_bytes(8)))
            ->setStripeCustomerId('cus_test_' . bin2hex(random_bytes(8)))
            ->setPlan('monthly')
            ->setStatus('active')
            // currentPeriodEnd dans 30 jours : abonnement actif
            ->setCurrentPeriodEnd(new \DateTime('+30 days'));

        $this->em->persist($subscription);
        $this->em->flush();

        return $subscription;
    }

    /**
     * Crée le réglage d'alerte email des nouvelles opportunités d'un compte
     * (table resource_alerts, une ligne par compte). $active = false : ligne gardée
     * mais alerte coupée, comme après la validation d'une structure (ADR-0046, D4).
     * Même forme que SwipeLotCTest.
     */
    protected function createResourceAlert(User $user, bool $active = true): ResourceAlert
    {
        $alert = new ResourceAlert();
        $alert->setUser($this->managedUser($user));
        $alert->setNotifyOnNewResource($active);

        $this->em->persist($alert);
        $this->em->flush();

        return $alert;
    }

    /**
     * Version gérée par l'EntityManager d'un compte passé à un helper.
     *
     * Après une requête HTTP, le KernelBrowser redémarre le noyau avant la requête
     * suivante, ce qui vide l'EntityManager : un compte créé AVANT une requête est
     * alors détaché, et Doctrine refuserait de le relier à une nouvelle ligne
     * (« A new entity was found through the relationship… »). On le relit en base.
     *
     * ⚠️ Dans ce cas, l'objet du test n'est pas mis à jour (ex. son profil
     * d'organisation) : comme ailleurs dans les E2E, relire le compte après une
     * requête ($this->em->clear() puis find()) avant d'asserter dessus.
     */
    private function managedUser(User $user): User
    {
        if ($this->em->contains($user)) {
            return $user;
        }

        $managed = $this->em->find(User::class, $user->getId());
        if ($managed === null) {
            throw new \LogicException(sprintf('Compte %s introuvable en base.', $user->getEmail()));
        }

        return $managed;
    }

    // ─── Helper de connexion ──────────────────────────────────────────────────

    /**
     * Connecte l'utilisateur dans le browser de test.
     *
     * Utilise $client->loginUser() introduit dans Symfony 5.1+.
     * Cette méthode injecte directement la session d'authentification SANS
     * passer par le formulaire de login — c'est beaucoup plus rapide.
     *
     * Pourquoi c'est mieux que simuler le formulaire ?
     *   - Le formulaire de login enverrait une requête POST /login qui déclenche
     *     le LoginThrottling, les listeners, etc.
     *   - loginUser() bypass tout ça et simule directement une session valide.
     *   - Les tests de connexion réelle (RegistrationTest) font exception et
     *     testent le formulaire explicitement.
     *
     * ⚠️ Plusieurs comptes dans un même test : loginUser() écrit le jeton dans la
     *    session du PREMIER cookie de session du navigateur. Une fois que l'application
     *    a renouvelé l'identifiant de session (Security::login(), connexion par le
     *    formulaire), le navigateur garde deux cookies et envoie le plus récent : le
     *    compte connecté ne changerait pas. Appeler $this->client->restart() (autre
     *    navigateur, cookies vidés) avant de connecter le compte suivant.
     */
    protected function loginAs(User $user): void
    {
        // loginUser() place l'utilisateur dans la session du firewall "main"
        // (défini dans security.yaml). La requête suivante sera authentifiée.
        $this->client->loginUser($user);
    }

    /**
     * Se connecte par le VRAI formulaire : GET /login, lecture du jeton _csrf_token,
     * puis POST /login (champs email et password, cf. security.yaml form_login).
     *
     * À utiliser quand le test vérifie la redirection APRÈS connexion
     * (LoginSuccessHandler : page mémorisée, formulaire structure, espace structure…),
     * que loginAs() court-circuite. La redirection n'est pas suivie : le test vérifie
     * lui-même la réponse (assertResponseRedirects()).
     *
     * Une page demandée avant (ex. GET /atelier sans être connecté) reste mémorisée en
     * session : le GET /login de ce helper ne l'efface pas.
     *
     * ⚠️ login_throttling (security.yaml) : 5 échecs en 15 minutes bloquent la
     * connexion ; une connexion réussie remet le compteur à zéro.
     */
    protected function loginThroughForm(string $email, string $password): void
    {
        $this->client->request('GET', '/login');

        // Jeton « authenticate » (CSRF sans état, csrf.yaml) lu dans le HTML rendu.
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');
        self::assertNotSame(
            '',
            $csrfToken,
            'GET /login doit afficher le formulaire de connexion (compte déjà connecté ?).',
        );

        $this->client->request('POST', '/login', [
            'email'       => $email,
            'password'    => $password,
            '_csrf_token' => $csrfToken,
        ]);
    }

    // ─── Helper : vrai lien de confirmation expiré (ADR-0043) ────────────────

    /**
     * Vrai lien de confirmation d'adresse, déjà expiré.
     *
     * Les tests de la confirmation lisent le lien dans l'email envoyé (lastVerifyUrl())
     * et en font un lien trafiqué en lui ajoutant un caractère. Aucun ne fabriquait de
     * lien expiré : le lien de l'email est valable 24 heures, et changer son paramètre
     * « expires » casserait sa signature (il deviendrait un lien trafiqué).
     *
     * On le fabrique donc avec la classe du bundle elle-même (VerifyEmailHelper) et
     * les MÊMES collaborateurs que le service de l'application, lus dans le conteneur
     * de test : routeur, signataire d'URL (clé secrète, paramètre « signature ») et
     * générateur de jeton. Mêmes route, identifiant et adresse que
     * EmailVerificationService::sendVerificationEmail(). Seule la durée de vie change :
     * moins une minute, le lien est expiré dès sa création. Sa signature est valable,
     * et le bundle le refuse avec ExpiredSignatureException, comme le lien d'un email
     * ouvert plus de 24 heures après l'envoi.
     *
     * Le jeton est calculé avec l'adresse du compte AU MOMENT de l'appel : changer
     * l'adresse ensuite donne un vrai lien expiré envoyé à une ancienne adresse.
     */
    protected function expiredVerifyUrl(User $user): string
    {
        $container = static::getContainer();

        $router = $container->get('router');
        self::assertInstanceOf(UrlGeneratorInterface::class, $router);
        $uriSigner = $container->get('symfonycasts.verify_email.uri_signer');
        self::assertInstanceOf(UriSigner::class, $uriSigner);
        $queryUtility = $container->get('symfonycasts.verify_email.query_utility');
        self::assertInstanceOf(VerifyEmailQueryUtility::class, $queryUtility);
        $tokenGenerator = $container->get('symfonycasts.verify_email.token_generator');
        self::assertInstanceOf(VerifyEmailTokenGenerator::class, $tokenGenerator);

        $expiredLinkHelper = new VerifyEmailHelper($router, $uriSigner, $queryUtility, $tokenGenerator, -60);

        return $expiredLinkHelper->generateSignature(
            'app_verify_email',
            (string) $user->getId(),
            $user->getEmail(),
            ['id' => (string) $user->getId()],
        )->getSignedUrl();
    }

    // ─── Helpers CSRF ─────────────────────────────────────────────────────────

    /**
     * Extrait le token CSRF depuis un champ caché dans le HTML d'une page.
     *
     * Utilisation type :
     *   $this->client->request('GET', '/ma-page'); // rend le formulaire
     *   $token = $this->getCsrfTokenFromHtml('input[name="_token"]');
     *   $this->client->request('POST', '/ma-page', ['_token' => $token, ...]);
     *
     * @param string $selector Sélecteur CSS du champ caché (ex: 'input[name="_token"]')
     *
     * @return string Le token CSRF extrait (ou '' si champ introuvable)
     */
    protected function getCsrfTokenFromHtml(string $selector = 'input[name="_token"]'): string
    {
        // getCrawler() retourne le DomCrawler de la dernière réponse.
        // On filtre sur le sélecteur CSS et on lit l'attribut "value".
        $crawler = $this->client->getCrawler();
        $input   = $crawler->filter($selector);

        // Si l'input n'existe pas dans le HTML (template conditionnel, etc.),
        // on retourne une chaîne vide — le test échouera proprement sur l'assertion suivante.
        if ($input->count() === 0) {
            return '';
        }

        return (string) $input->attr('value');
    }

    /**
     * Extrait un token CSRF depuis un attribut data- d'un élément HTML.
     *
     * Utile pour les endpoints AJAX où le token est exposé dans un data-attribute
     * plutôt que dans un champ input caché (pattern courant avec Stimulus/JS vanilla).
     *
     * Contexte Symfony 7 / SameOriginCsrfTokenManager :
     *   En Symfony 7, le CsrfTokenManager basé session n'a pas de contexte de requête
     *   disponible dans le container après la fin de la requête HTTP.
     *   Il faut donc extraire le token directement depuis le HTML rendu par Twig
     *   (où csrf_token() est appelé dans le contexte d'une requête active).
     *
     * Utilisation type :
     *   $this->client->request('GET', '/');
     *   $token = $this->getCsrfTokenFromDataAttribute('#swipe-section', 'record-view-csrf');
     *   $this->client->request('POST', '/swipe/record-view', ['_token' => $token]);
     *
     * @param string $elementSelector Sélecteur CSS de l'élément portant le data-attribute
     * @param string $dataAttributeName Nom du data-attribute SANS le préfixe "data-"
     *                                  (ex: 'record-view-csrf' pour data-record-view-csrf)
     *
     * @return string Le token CSRF extrait (ou '' si l'élément ou l'attribut est introuvable)
     */
    protected function getCsrfTokenFromDataAttribute(
        string $elementSelector,
        string $dataAttributeName,
    ): string {
        $crawler = $this->client->getCrawler();
        $element = $crawler->filter($elementSelector);

        if ($element->count() === 0) {
            return '';
        }

        // Les data-attributes sont accessibles via attr('data-nom-attribut')
        return (string) $element->attr('data-' . $dataAttributeName);
    }

    /**
     * Génère un token CSRF via le container de services Symfony.
     *
     * ⚠️ ATTENTION : cette méthode ne fonctionne que lorsqu'une requête HTTP
     * est en cours dans la RequestStack (sinon SessionNotFoundException).
     *
     * En pratique : appeler UNIQUEMENT dans le contexte d'une requête HTTP simulée
     * (par ex. depuis un controller de test via un callback), jamais directement
     * depuis le corps d'une méthode de test après createClient().
     *
     * Préférer getCsrfTokenFromDataAttribute() ou getCsrfTokenFromHtml() pour les
     * tokens exposés dans le HTML rendu.
     *
     * @deprecated Utiliser getCsrfTokenFromDataAttribute() ou getCsrfTokenFromHtml()
     *             sauf cas particulier nécessitant l'accès direct au container.
     */
    protected function getCsrfTokenFromContainer(string $tokenId): string
    {
        /** @var \Symfony\Component\Security\Csrf\CsrfTokenManagerInterface $manager */
        $manager = static::getContainer()->get('security.csrf.token_manager');

        return $manager->getToken($tokenId)->getValue();
    }

}

