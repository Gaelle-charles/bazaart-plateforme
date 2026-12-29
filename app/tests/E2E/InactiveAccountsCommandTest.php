<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Subscription;
use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\AccountErasureService;
use App\Service\InactiveAccountService;
use App\Service\Project\ProjectDateFormatter;
use App\Service\RgpdService;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * InactiveAccountsCommandTest — comptes inactifs depuis 3 ans (ADR-0042), par
 * la commande de nuit app:rgpd:durees-de-conservation.
 *
 * Décision de Gaëlle du 21/12/2026 : au bout de 3 ans sans connexion, un
 * e-mail ; 30 jours plus tard sans connexion, le compte est supprimé comme une
 * suppression demandée. Les comptes de l'équipe et ceux qui ont un abonnement
 * en cours ne sont jamais concernés.
 *
 * SCÉNARIOS :
 *   1. Sans connexion depuis 3 ans : l'e-mail part, avec la date de suppression
 *      et le lien de connexion ; relancée, la commande ne le renvoie pas
 *   2. Jamais connecté et créé il y a plus de 3 ans : prévenu ; connecté ou créé
 *      il y a moins de 3 ans : rien
 *   3. Jamais concernés : équipe (ROLE_ADMIN, ROLE_PROJECT), abonnement en
 *      cours ; un abonnement terminé ne protège pas
 *   4. Prévenu il y a 30 jours, sans reconnexion : supprimé ; prévenu il y a
 *      28 jours : rien
 *   5. Jours limites, à dates fixes : 3 ans pile, puis le jour annoncé dans
 *      l'e-mail et pas la veille
 *   6. Prévenu, puis reconnecté par le formulaire : gardé, rien de renvoyé
 *   7. Prévenu, puis passé dans l'équipe : gardé, sort du circuit
 *   8. --dry-run : liste, n'envoie rien, ne modifie rien
 *   9. 50 e-mails au plus par nuit, les suivants la nuit d'après
 *  10. E-mail en échec : la date d'envoi reste vide, le compte est repris plus tard
 */
final class InactiveAccountsCommandTest extends AbstractE2ETestCase
{
    private const PASSWORD = 'TestPass12!';

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();
    }

    // ─── 1. L'e-mail ─────────────────────────────────────────────────────────

    public function testSansConnexionDepuis3Ans_LEmailPart_UneSeuleFois(): void
    {
        $member = $this->member('kemi.adeola@test.fr', '-3 years -2 days')->setFirstName('Kemi');
        $this->em->flush();

        [$code, $display] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString(sprintf('Prévenu(s) par e-mail : n°%d', $member->getId()), $display);
        $this->assertStringNotContainsString('kemi.adeola', $display, 'Le journal ne contient jamais d\'e-mail.');

        $warnedAt = $this->reload($member)->getInactivityWarningSentAt();
        $this->assertNotNull($warnedAt);
        $erasureDate = ProjectDateFormatter::long(InactiveAccountService::erasureDay($warnedAt));

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', 'kemi.adeola@test.fr');
        $this->assertEmailHeaderSame(
            $email,
            'subject',
            sprintf('Connectez-vous avant le %s pour garder votre compte Bazaart', $erasureDate),
        );
        $this->assertEmailTextBodyContains($email, 'Bonjour Kemi,');
        $this->assertEmailTextBodyContains($email, sprintf('il suffit de vous connecter avant le %s', $erasureDate));
        $this->assertEmailTextBodyContains($email, 'http://localhost/login');
        $this->assertEmailHtmlBodyContains($email, 'href="http://localhost/login"');
        $this->assertEmailHtmlBodyContains($email, 'http://localhost/profil/rgpd');
        // Ce qui sera effacé : les candidatures de « Mon atelier » (ADR-0040) en font
        // partie (RgpdService::anonymizeUser()). Avant le 28/12/2026, l'e-mail ne les
        // citait pas.
        $this->assertEmailTextBodyContains($email, 'vos favoris et vos candidatures de « Mon atelier »');
        $this->assertEmailHtmlBodyContains($email, 'vos candidatures de « Mon atelier » (avec leurs notes) seront effacés');

        // Relancée (la nuit suivante, ou deux fois le même jour) : pas de deuxième e-mail.
        [$code] = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertEmailCount(1);
        $this->assertEquals($warnedAt, $this->reload($member)->getInactivityWarningSentAt());
    }

    // ─── 2. Qui est inactif ──────────────────────────────────────────────────

    public function testJamaisConnecte_CompteDepuisLaCreation(): void
    {
        $neverLoggedIn = $this->createRegularUser('jamais.connecte@test.fr');
        $this->setCreatedAt($neverLoggedIn, '-3 years -2 days');
        $recentLogin = $this->member('awa.recente@test.fr', '-3 years +2 days');
        $recentlyCreated = $this->createRegularUser('nouveau.membre@test.fr');
        $this->em->flush();

        [$code] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertNotNull($this->reload($neverLoggedIn)->getInactivityWarningSentAt());
        $this->assertNull($this->reload($recentLogin)->getInactivityWarningSentAt());
        $this->assertNull($this->reload($recentlyCreated)->getInactivityWarningSentAt());

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', 'jamais.connecte@test.fr');
        // Sans prénom ni nom : « Bonjour, » seul, jamais le début de l'e-mail.
        $this->assertEmailTextBodyContains($email, 'Bonjour,');
        $this->assertEmailTextBodyNotContains($email, 'jamais.connecte');
    }

    // ─── 3. Jamais concernés ─────────────────────────────────────────────────

    public function testEquipeEtAbonnementEnCours_JamaisConcernes(): void
    {
        $admin = $this->createAdminUser('admin.equipe@test.fr')->setLastLoginAt(new \DateTime('-4 years'));
        $projectMember = $this->createTestUser('espace.projets@test.fr', self::PASSWORD, ['ROLE_PROJECT'])
            ->setLastLoginAt(new \DateTime('-4 years'));
        $subscriber = $this->member('abonnee@test.fr', '-4 years');
        $this->subscribe($subscriber, 'active');
        $formerSubscriber = $this->member('ancienne.abonnee@test.fr', '-4 years');
        $this->subscribe($formerSubscriber, 'canceled');
        $this->em->flush();

        [$code] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertNull($this->reload($admin)->getInactivityWarningSentAt(), 'Équipe : jamais concernée.');
        $this->assertNull($this->reload($projectMember)->getInactivityWarningSentAt(), 'Espace projets : équipe.');
        $this->assertNull($this->reload($subscriber)->getInactivityWarningSentAt(), 'Abonnement en cours : jamais concerné.');
        $this->assertNotNull(
            $this->reload($formerSubscriber)->getInactivityWarningSentAt(),
            'Un abonnement terminé ne protège pas le compte.',
        );
        $this->assertEmailCount(1);
    }

    // ─── 4. La suppression ───────────────────────────────────────────────────

    public function testPrevenuIlYa30Jours_SansReconnexion_CompteSupprime(): void
    {
        $warned = $this->member('ines.partie@test.fr', '-3 years -30 days')
            ->setFirstName('Inès')
            ->setLastName('Bellanger')
            ->setInactivityWarningSentAt(new \DateTime('-30 days'));
        $notYet = $this->member('pas.encore@test.fr', '-3 years -28 days')
            ->setInactivityWarningSentAt(new \DateTime('-28 days'));
        $this->em->flush();

        [$code, $display] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString(sprintf('Supprimé(s) : n°%d', $warned->getId()), $display);

        // Même effacement qu'une suppression demandée (ADR-0041).
        $erased = $this->reload($warned);
        $this->assertTrue($erased->isAnonymized());
        $this->assertSame(sprintf('anonymise_%d@bazaart-deleted.fr', $erased->getId()), $erased->getEmail());
        $this->assertNull($erased->getFirstName());
        $this->assertNull($erased->getLastName());
        $this->assertNull($erased->getLastLoginAt());
        $this->assertNull($erased->getInactivityWarningSentAt());
        $this->assertSame('Compte supprimé', $erased->getPublicName());

        $kept = $this->reload($notYet);
        $this->assertFalse($kept->isAnonymized());
        $this->assertNotNull($kept->getInactivityWarningSentAt());

        $this->assertEmailCount(0);
    }

    // ─── 5. Jours limites ────────────────────────────────────────────────────

    public function testJoursLimites_TroisAnsPile_PuisLeJourAnnonceEtPasLaVeille(): void
    {
        $service = $this->service();
        $member = $this->member('date.limite@test.fr', '2026-12-21 12:00:00');
        $this->em->flush();

        $this->assertSame([], $service->accountsToWarn(new \DateTimeImmutable('2029-12-21 11:59:59')));
        $this->assertSame([$member], $service->accountsToWarn(new \DateTimeImmutable('2029-12-21 12:00:00')));

        // E-mail parti le 21/12/2029 à 12 h : il annonce le 20 janvier 2030.
        $member->setInactivityWarningSentAt(new \DateTime('2029-12-21 12:00:03'));
        $this->em->flush();
        $this->assertSame(
            'dimanche 20 janvier 2030',
            ProjectDateFormatter::long(InactiveAccountService::erasureDay(new \DateTime('2029-12-21 12:00:03'))),
        );

        $this->assertSame([], $service->accountsToErase(new \DateTimeImmutable('2030-01-19 23:59:59')), 'La veille : rien.');
        $this->assertSame([$member], $service->accountsToErase(new \DateTimeImmutable('2030-01-20 00:00:00')));
        $this->assertSame([$member], $service->accountsToErase(new \DateTimeImmutable('2030-01-20 12:00:00')));
    }

    // ─── 6. Reconnexion ──────────────────────────────────────────────────────

    public function testPrevenuPuisReconnecte_CompteGarde(): void
    {
        $member = $this->createTestUser('nadia.revient@test.fr', self::PASSWORD, ['ROLE_ARTIST'])
            ->setOnboardingCompleted(true)
            ->setLastLoginAt(new \DateTime('-3 years -31 days'))
            ->setInactivityWarningSentAt(new \DateTime('-31 days'));
        $this->em->flush();

        // Connexion par le vrai formulaire : loginUser() ne déclenche pas
        // l'enregistrement de la date de connexion.
        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $this->client->request('POST', '/login', [
            'email'       => 'nadia.revient@test.fr',
            'password'    => self::PASSWORD,
            '_csrf_token' => $this->getCsrfTokenFromHtml('input[name="_csrf_token"]'),
        ]);
        $this->assertResponseRedirects();

        [$code] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $kept = $this->reload($member);
        $this->assertFalse($kept->isAnonymized());
        $this->assertNull($kept->getInactivityWarningSentAt());
        $this->assertEmailCount(0);
    }

    // ─── 7. Devenu jamais concerné ───────────────────────────────────────────

    public function testPrevenuPuisPasseDansLEquipe_GardeEtSortDuCircuit(): void
    {
        $member = $this->member('nouvelle.equipiere@test.fr', '-3 years -31 days')
            ->setInactivityWarningSentAt(new \DateTime('-31 days'));
        $this->em->flush();
        $member->setRoles(['ROLE_ADMIN']);
        $this->em->flush();

        [$code, $display] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString(sprintf('Gardé(s), plus concerné(s) : n°%d', $member->getId()), $display);
        $kept = $this->reload($member);
        $this->assertFalse($kept->isAnonymized());
        $this->assertNull($kept->getInactivityWarningSentAt());
    }

    // ─── 8. Simulation ───────────────────────────────────────────────────────

    public function testDryRun_ListeSansRienEnvoyerNiModifier(): void
    {
        $toWarn = $this->member('a.prevenir@test.fr', '-3 years -2 days');
        $toErase = $this->member('a.supprimer@test.fr', '-3 years -31 days')
            ->setInactivityWarningSentAt(new \DateTime('-31 days'));
        $this->em->flush();

        [$code, $display] = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('SIMULATION', $display);
        $this->assertMatchesRegularExpression(sprintf('/^\s*%d\s/m', $toWarn->getId()), $display);
        $this->assertMatchesRegularExpression(sprintf('/^\s*%d\s/m', $toErase->getId()), $display);
        $this->assertStringNotContainsString('@test.fr', $display);

        $this->assertEmailCount(0);
        $this->assertNull($this->reload($toWarn)->getInactivityWarningSentAt());
        $this->assertFalse($this->reload($toErase)->isAnonymized());
    }

    // ─── 9. Quota d'e-mails ──────────────────────────────────────────────────

    public function testAuPlus50EmailsParNuit(): void
    {
        $count = InactiveAccountService::MAX_WARNINGS_PER_RUN + 1;
        // Mot de passe haché une seule fois : le hachage prend une demi-seconde
        // par compte en test.
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertInstanceOf(UserPasswordHasherInterface::class, $hasher);
        $hash = $hasher->hashPassword(new User(), self::PASSWORD);
        for ($i = 1; $i <= $count; ++$i) {
            $this->em->persist(
                (new User())
                    ->setEmail(sprintf('inactif.%02d@test.fr', $i))
                    ->setRoles(['ROLE_ARTIST'])
                    ->setIsVerified(true)
                    ->setPassword($hash)
                    ->setLastLoginAt(new \DateTime('-4 years'))
            );
        }
        $this->em->flush();

        $this->runCommand();
        $this->assertEmailCount(InactiveAccountService::MAX_WARNINGS_PER_RUN);
        $this->assertSame(1, $this->notWarnedCount());

        // La nuit suivante : le dernier part à son tour.
        $this->runCommand();
        $this->assertEmailCount($count);
        $this->assertSame(0, $this->notWarnedCount());
    }

    // ─── 10. E-mail en échec ─────────────────────────────────────────────────

    public function testEmailEnEchec_DateDEnvoiVide_RepriseLaNuitSuivante(): void
    {
        $member = $this->member('boite.injoignable@test.fr', '-3 years -2 days');
        $this->em->flush();

        $failingMailer = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('Serveur d\'e-mails injoignable');
            }
        };

        $result = $this->service($failingMailer)->warnInactiveAccounts(new \DateTimeImmutable());

        $this->assertSame([], $result['warned']);
        $this->assertSame([$member], $result['failed']);
        $this->em->clear();
        $this->assertNull(
            $this->reload($member)->getInactivityWarningSentAt(),
            'Sans e-mail parti, les 30 jours ne commencent pas.',
        );

        // La nuit suivante, le service d'e-mails répond : l'e-mail part.
        [$code] = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertEmailCount(1);
        $this->assertNotNull($this->reload($member)->getInactivityWarningSentAt());
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /** Membre (artiste) dont la dernière connexion date de $lastLogin. */
    private function member(string $email, string $lastLogin): User
    {
        return $this->createTestUser($email, self::PASSWORD, ['ROLE_ARTIST'])
            ->setLastLoginAt(new \DateTime($lastLogin));
    }

    private function subscribe(User $user, string $status): void
    {
        $this->em->persist(
            (new Subscription())
                ->setUser($user)
                ->setStripeSubscriptionId('sub_test_' . $user->getId())
                ->setStripeCustomerId('cus_test_' . $user->getId())
                ->setPlan('monthly')
                ->setStatus($status)
                ->setCurrentPeriodEnd(new \DateTime($status === 'active' ? '+20 days' : '-3 years'))
        );
    }

    /** La date de création n'a pas de setter : elle est posée à l'enregistrement. */
    private function setCreatedAt(User $user, string $createdAt): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE users SET created_at = :createdAt WHERE id = :id',
            ['createdAt' => (new \DateTime($createdAt))->format('Y-m-d H:i:s'), 'id' => $user->getId()],
        );
    }

    private function notWarnedCount(): int
    {
        return (int) $this->em->getConnection()->fetchOne(
            'SELECT COUNT(*) FROM users WHERE inactivity_warning_sent_at IS NULL',
        );
    }

    /** Le vrai service, avec au besoin un autre service d'e-mails. */
    private function service(?MailerInterface $mailer = null): InactiveAccountService
    {
        $container = static::getContainer();
        if ($mailer === null) {
            $service = $container->get(InactiveAccountService::class);
            $this->assertInstanceOf(InactiveAccountService::class, $service);

            return $service;
        }

        $userRepository = $container->get(UserRepository::class);
        $accountErasureService = $container->get(AccountErasureService::class);
        $rgpdService = $container->get(RgpdService::class);
        $this->assertInstanceOf(UserRepository::class, $userRepository);
        $this->assertInstanceOf(AccountErasureService::class, $accountErasureService);
        $this->assertInstanceOf(RgpdService::class, $rgpdService);

        return new InactiveAccountService(
            $userRepository,
            $accountErasureService,
            $rgpdService,
            $mailer,
            $this->em,
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $options
     *
     * @return array{0: int, 1: string}
     */
    private function runCommand(array $options = []): array
    {
        $application = new Application(self::$kernel);
        $tester = new CommandTester($application->find('app:rgpd:durees-de-conservation'));
        $code = $tester->execute($options, ['interactive' => false]);
        // Relire la base comme le ferait une autre requête.
        $this->em->clear();

        return [$code, $tester->getDisplay()];
    }

    private function reload(User $user): User
    {
        $this->em->clear();
        $fresh = $this->em->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $fresh);

        return $fresh;
    }
}
