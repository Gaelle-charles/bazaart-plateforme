<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ArtistProfile;
use App\Entity\Notification;
use App\Entity\OpportunityApplication;
use App\Entity\Subscription;
use App\Entity\User;
use App\Enum\NotificationType;
use App\Tests\Support\FakeStripeHttpClient;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * EraseDeletedAccountsCommandTest — commande app:rgpd:effacer-comptes-supprimes.
 *
 * Les comptes supprimés avant le 21/12/2026 n'ont été qu'anonymisés : leur
 * prénom, leur profil, leur photo et leurs notifications sont restés. La commande
 * leur applique l'effacement d'aujourd'hui (ADR-0041). Elle est irréversible :
 * sans --force, elle ne fait que lister ; avec --force, elle demande encore
 * confirmation.
 *
 * SCÉNARIOS :
 *   1. Sans --force : liste les comptes à effacer, ne modifie rien ; ignore les
 *      comptes déjà effacés et les comptes actifs
 *   2. --force, réponse « oui » : efface, garde la date de suppression d'origine ;
 *      relancée, la commande n'a plus rien à faire
 *   3. --force, réponse « non » : rien n'est modifié
 *   4. --force, Stripe en panne pour un compte : ce compte reste intact, les
 *      autres sont effacés, la commande signale l'échec
 *   5. --force sans terminal (docker exec sans -it) : la question ne peut pas être
 *      posée, rien n'est modifié ; avec --no-interaction écrit en plus, on efface
 *
 * Stripe n'est jamais appelé pour de vrai (FakeStripeHttpClient).
 */
final class EraseDeletedAccountsCommandTest extends AbstractE2ETestCase
{
    private const AVATAR = 'uploads/avatars/test-nettoyage-kemi.jpg';

    /** Supprimé avant le 21/12/2026 : anonymisé, mais rien d'effacé. */
    private User $oldDeleted;

    /** Supprimé et déjà effacé : rien à faire. */
    private User $alreadyErased;

    /** Compte actif : jamais touché. */
    private User $active;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->oldDeleted = $this->createArtistUser('kemi.adeola@test.fr')
            ->setFirstName('Kemi')
            ->setLastName('Adéola');
        $this->oldDeleted->setArtistProfile(
            (new ArtistProfile())
                ->setDisplayName('Kemi Adéola')
                ->setBio('Peintre, entre Pointe-à-Pitre et Lagos.')
                ->setAvatarPath(self::AVATAR)
        );
        $this->em->persist($this->oldDeleted->getArtistProfile());
        $this->em->persist(
            (new Notification())->setRecipient($this->oldDeleted)->setType(NotificationType::NewLive)
        );
        // « Mon atelier » (ADR-0040) : la migration de l'atelier a recopié les favoris
        // de tous les comptes, y compris ceux déjà supprimés, en candidatures.
        $this->em->persist(
            (new OpportunityApplication($this->oldDeleted))->setExternalTitle('Résidence reprise des favoris')
        );

        $this->alreadyErased = $this->createRegularUser('deja.efface@test.fr');

        $this->active = $this->createRegularUser('lina.lectrice@test.fr')->setFirstName('Lina');
        $this->em->flush();

        // Anonymisation « à l'ancienne » : e-mail et rôles remplacés, le reste gardé.
        $this->simulateOldDeletion($this->oldDeleted, '2026-11-03 10:00:00');
        $this->simulateOldDeletion($this->alreadyErased, '2026-12-01 09:00:00');
        $this->em->flush();

        $path = $this->publicPath(self::AVATAR);
        if (!is_dir(dirname($path))) {
            mkdir(dirname($path), 0777, true);
        }
        file_put_contents($path, 'image de test');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();
        if (is_file($this->publicPath(self::AVATAR))) {
            unlink($this->publicPath(self::AVATAR));
        }

        parent::tearDown();
    }

    // ─── 1. Sans --force ─────────────────────────────────────────────────────

    public function testSansForce_ListeSansRienModifier(): void
    {
        [$code, $display] = $this->runCommand([]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString((string) $this->oldDeleted->getId(), $display);
        $this->assertStringContainsString('03/11/2026', $display);
        $this->assertStringContainsString('prénom ou nom', $display);
        $this->assertStringContainsString('profil artiste', $display);
        $this->assertStringContainsString('1 notification(s) reçue(s)', $display);
        $this->assertStringContainsString('1 candidature(s) de Mon atelier', $display);
        $this->assertStringContainsString('1 compte(s) à effacer. Rien n\'a été modifié.', $display);

        $user = $this->find($this->oldDeleted);
        $this->assertSame('Kemi', $user->getFirstName());
        $this->assertSame('Kemi Adéola', $user->getArtistProfile()?->getDisplayName());
        $this->assertFileExists($this->publicPath(self::AVATAR));
        $this->assertSame(1, $this->em->getRepository(Notification::class)->count(['recipient' => $user]));
        $this->assertSame('Lina', $this->find($this->active)->getFirstName());
    }

    // ─── 2. --force, confirmé ────────────────────────────────────────────────

    public function testForceConfirme_EffaceEtGardeLaDateDOrigine(): void
    {
        [$code, $display] = $this->runCommand(['--force' => true], ['oui']);

        $this->assertSame(Command::SUCCESS, $code, $display);
        $this->assertStringContainsString('1 compte(s) effacé(s).', $display);

        $user = $this->find($this->oldDeleted);
        $this->assertNull($user->getFirstName());
        $this->assertNull($user->getLastName());
        $this->assertSame(User::DELETED_ACCOUNT_NAME, $user->getArtistProfile()?->getDisplayName());
        $this->assertNull($user->getArtistProfile()?->getBio());
        $this->assertFileDoesNotExist($this->publicPath(self::AVATAR));
        $this->assertSame(0, $this->em->getRepository(Notification::class)->count(['recipient' => $user]));
        $this->assertSame(0, $this->em->getRepository(OpportunityApplication::class)->count(['user' => $user]));
        $this->assertSame('2026-11-03 10:00', $user->getAnonymizedAt()?->format('Y-m-d H:i'), 'La date de la demande d\'origine est gardée.');
        $this->assertSame('Lina', $this->find($this->active)->getFirstName(), 'Un compte actif n\'est jamais touché.');

        // Relancée, elle n'a plus rien à faire.
        [$code, $display] = $this->runCommand([]);
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Rien à faire', $display);
    }

    // ─── 3. --force, refusé ──────────────────────────────────────────────────

    public function testForceRefuse_RienNestModifie(): void
    {
        [$code, $display] = $this->runCommand(['--force' => true], ['non']);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Abandon : rien n\'a été modifié.', $display);
        $this->assertSame('Kemi', $this->find($this->oldDeleted)->getFirstName());
        $this->assertFileExists($this->publicPath(self::AVATAR));
    }

    // ─── 4. Stripe en panne pour un compte ───────────────────────────────────

    public function testStripeEnPanne_CeCompteResteIntact_LesAutresSontEffaces(): void
    {
        // Un second compte ancien, abonné : Stripe ne répondra pas pour lui.
        $subscriber = $this->createRegularUser('awa.diallo@test.fr')->setFirstName('Awa');
        $this->em->persist(
            (new Subscription())
                ->setUser($subscriber)
                ->setStripeSubscriptionId('sub_test_awa')
                ->setStripeCustomerId('cus_test_awa')
                ->setPlan('monthly')
                ->setStatus('active')
                ->setCurrentPeriodEnd(new \DateTime('+20 days'))
        );
        $this->em->flush();
        $this->simulateOldDeletion($subscriber, '2026-12-10 18:00:00');
        $this->em->flush();

        FakeStripeHttpClient::install()->willRespond(500, ['error' => [
            'type'    => 'api_error',
            'message' => 'Erreur interne de Stripe',
        ]]);

        [$code, $display] = $this->runCommand(['--force' => true], ['oui']);

        $this->assertSame(Command::FAILURE, $code);
        $this->assertStringContainsString(sprintf('Compte n°%d : l\'abonnement n\'a pas pu être arrêté', $subscriber->getId()), $display);
        $this->assertStringContainsString('1 compte(s) effacé(s), 1 laissé(s) intact(s)', $display);

        $this->assertSame('Awa', $this->find($subscriber)->getFirstName(), 'Compte laissé intact.');
        $this->assertNull($this->find($this->oldDeleted)->getFirstName(), 'L\'autre compte est effacé.');
        $subscription = $this->em->getRepository(Subscription::class)->findOneBy(['stripeSubscriptionId' => 'sub_test_awa']);
        $this->assertSame('active', $subscription?->getStatus());
    }

    // ─── 5. Sans terminal ────────────────────────────────────────────────────

    public function testForceSansTerminal_RienNestModifie(): void
    {
        [$code, $display] = $this->runCommand(['--force' => true], [], interactive: false);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Abandon : rien n\'a été modifié.', $display);
        $this->assertSame('Kemi', $this->find($this->oldDeleted)->getFirstName());
        $this->assertFileExists($this->publicPath(self::AVATAR));
    }

    public function testForceEtNoInteraction_EffaceSansQuestion(): void
    {
        [$code, $display] = $this->runCommand(['--force' => true, '--no-interaction' => true], [], interactive: false);

        $this->assertSame(Command::SUCCESS, $code, $display);
        $this->assertStringContainsString('1 compte(s) effacé(s).', $display);
        $this->assertNull($this->find($this->oldDeleted)->getFirstName());
    }

    // ─── Aides ───────────────────────────────────────────────────────────────

    /**
     * Ce que faisait une suppression de compte avant le 21/12/2026.
     */
    private function simulateOldDeletion(User $user, string $deletedAt): void
    {
        $user->setEmail(sprintf('anonymise_%d@bazaart-deleted.fr', $user->getId()))
            ->setRoles(['ROLE_USER'])
            ->setIsVerified(false)
            ->setAnonymizedAt(new \DateTime($deletedAt));
    }

    /**
     * @param array<string, mixed> $options
     * @param list<string>         $answers     réponses aux questions de la commande
     * @param bool                 $interactive false = lancée sans terminal (docker exec sans -it)
     *
     * @return array{0: int, 1: string} code de retour et texte affiché
     */
    private function runCommand(array $options, array $answers = [], bool $interactive = true): array
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:rgpd:effacer-comptes-supprimes'));
        $tester->setInputs($answers);
        $code = $tester->execute($options, ['interactive' => $interactive]);
        // Relire la base comme le ferait une autre requête.
        $this->em->clear();

        return [$code, $tester->getDisplay()];
    }

    private function find(User $user): User
    {
        $fresh = $this->em->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $fresh);

        return $fresh;
    }

    private function publicPath(string $relativePath): string
    {
        return static::getContainer()->getParameter('kernel.project_dir') . '/public/' . $relativePath;
    }
}
