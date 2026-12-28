<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\CreatorPayoutProfile;
use App\Entity\User;
use App\Enum\CreatorVerificationStatus;
use App\Repository\CreatorPayoutProfileRepository;
use App\Service\CreatorDocumentStorage;
use App\Service\CreatorPayoutRetentionService;
use App\Service\CreatorPayoutService;
use App\Service\Project\ProjectDateFormatter;
use App\Service\RgpdService;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * CreatorPayoutRetentionTest — coordonnées de versement effacées 6 mois après le
 * dernier versement (ADR-0044, décision de Gaëlle du 28/12/2026).
 *
 * La page « Mes coordonnées de versement » promet : « Elles seront supprimées sur
 * ta demande ou 6 mois après le dernier versement. » L'équipe note chaque
 * virement (« Noter le versement ») ; la tâche de nuit efface le dossier 6 mois
 * après ; « Effacer ce dossier » l'efface tout de suite, sur demande.
 *
 * SCÉNARIOS :
 *   1. « Noter le versement » sur un dossier validé : le jour est noté, l'admin et
 *      l'artiste voient le jour d'effacement prévu
 *   2. Refusés : jour dans le futur, avant le dépôt du dossier, jour qui n'existe
 *      pas, jeton invalide, compte hors de l'équipe, dossier pas validé
 *   3. Un jour plus ancien que le dernier versement noté ne recule pas la date
 *   4. Tâche de nuit : effacé 6 mois après (ligne et pièce d'identité), e-mail à
 *      l'artiste ; moins de 6 mois ou aucun versement noté : gardé
 *   5. Jours limites, à dates fixes : le jour même, pas la veille ; fin de mois
 *   6. --dry-run : liste, n'efface rien, n'envoie rien
 *   7. Pièce d'identité impossible à supprimer : rien n'est effacé, échec signalé
 *   8. E-mail en échec : le dossier est quand même effacé
 *   9. Export « Mes données » : le jour du dernier versement y figure
 *  10. « Effacer ce dossier » depuis l'admin, sur demande de l'artiste
 */
final class CreatorPayoutRetentionTest extends AbstractE2ETestCase
{
    /** @var list<string> Pièces d'identité de test écrites sur le disque, supprimées à la fin. */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }

        parent::tearDown();
    }

    // ─── 1. Noter un versement ───────────────────────────────────────────────

    public function testNoterLeVersement_JourNote_DateDEffacementAnnoncee(): void
    {
        $admin = $this->createAdminUser();
        $creator = $this->createArtistUser('awa.diallo@test.fr');
        $profile = $this->dossier($creator);
        $today = new \DateTimeImmutable('today');
        $erasureDay = CreatorPayoutRetentionService::erasureDay($today)->format('d/m/Y');

        $this->loginAs($admin);
        $crawler = $this->client->request('GET', '/admin/versements');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString('Aucun versement noté', $crawler->filter('body')->text());

        // Le jour proposé par défaut est aujourd'hui : un clic suffit.
        $this->client->submit($this->recordForm($crawler, $profile));
        $this->assertResponseRedirects('/admin/versements');
        $crawler = $this->client->followRedirect();

        $text = $crawler->filter('body')->text();
        $this->assertStringContainsString(sprintf(
            'Versement noté. Dernier versement : le %s. Sans nouveau versement, le dossier sera effacé le %s.',
            $today->format('d/m/Y'),
            $erasureDay,
        ), $text);
        $this->assertStringContainsString(sprintf('Dernier versement le %s', $today->format('d/m/Y')), $text);
        $this->assertSame($today->format('Y-m-d'), $this->reload($profile)->getLastPayoutAt()?->format('Y-m-d'));

        // L'artiste voit la même chose sur sa page.
        $this->loginAs($creator);
        $crawler = $this->client->request('GET', '/compte/versement');
        $this->assertResponseIsSuccessful();
        $this->assertStringContainsString(sprintf(
            'Dernier versement le %s. Sans nouveau versement, tes coordonnées seront effacées le %s.',
            $today->format('d/m/Y'),
            $erasureDay,
        ), $crawler->filter('.pf-status-card')->text());
    }

    // ─── 2. Refusés ──────────────────────────────────────────────────────────

    public function testNoterLeVersement_JoursImpossiblesRefuses(): void
    {
        $profile = $this->dossier($this->createArtistUser());
        $this->loginAs($this->createAdminUser());

        $refused = [
            (new \DateTimeImmutable('tomorrow'))->format('Y-m-d') => 'Le jour du versement ne peut pas être dans le futur.',
            (new \DateTimeImmutable('-1 day'))->format('Y-m-d') => 'Le jour du versement ne peut pas être avant le dépôt du dossier',
            '2026-02-30' => 'Indique le jour du versement.',
            '' => 'Indique le jour du versement.',
        ];

        foreach ($refused as $paidOn => $message) {
            $crawler = $this->client->request('GET', '/admin/versements');
            $this->client->submit($this->recordForm($crawler, $profile), ['paidOn' => (string) $paidOn]);
            $crawler = $this->client->followRedirect();

            $this->assertStringContainsString($message, $crawler->filter('body')->text(), 'Jour : ' . $paidOn);
            $this->assertNull($this->reload($profile)->getLastPayoutAt(), 'Rien n\'est noté pour : ' . $paidOn);
        }
    }

    public function testNoterLeVersement_JetonInvalideOuHorsEquipe_Refuse(): void
    {
        $profile = $this->dossier($this->createArtistUser());
        $url = sprintf('/admin/versements/%d/versement', $profile->getId());
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');

        $this->loginAs($this->createRegularUser());
        $this->client->request('POST', $url, ['paidOn' => $today]);
        $this->assertResponseStatusCodeSame(403);

        $this->loginAs($this->createAdminUser());
        $this->client->request('POST', $url, ['paidOn' => $today, '_token' => 'faux']);
        $this->assertResponseRedirects('/admin/versements');

        $this->assertNull($this->reload($profile)->getLastPayoutAt());
    }

    public function testNoterLeVersement_DossierPasValide_PasDeBoutonEtRefuse(): void
    {
        $pending = $this->dossier($this->createArtistUser('attente@test.fr'), CreatorVerificationStatus::Pending);
        $rejected = $this->dossier($this->createArtistUser('refuse@test.fr'), CreatorVerificationStatus::Rejected);

        $this->loginAs($this->createAdminUser());
        $crawler = $this->client->request('GET', '/admin/versements');
        $this->assertCount(0, $crawler->filter('form[action$="/versement"]'), 'Pas de bouton sans dossier validé.');

        foreach ([$pending, $rejected] as $profile) {
            $this->assertSame(
                'Ce dossier n\'est pas validé : on ne note un versement que sur un dossier validé.',
                $this->payoutService()->recordPayout($profile, (new \DateTimeImmutable('today'))->format('Y-m-d')),
            );
            $this->assertNull($this->reload($profile)->getLastPayoutAt());
        }
    }

    // ─── 3. Un versement plus ancien ne recule pas la date ──────────────────

    public function testUnVersementPlusAncien_NeReculePasLeDernierVersement(): void
    {
        $profile = $this->dossier($this->createArtistUser(), lastPayoutAt: '-10 days');
        $this->setSubmittedAt($profile, '-3 months');
        $lastPayout = (new \DateTimeImmutable('-10 days'))->format('Y-m-d');

        $error = $this->payoutService()->recordPayout(
            $this->reload($profile),
            (new \DateTimeImmutable('-40 days'))->format('Y-m-d'),
        );

        $this->assertNull($error, 'Un versement plus ancien est accepté…');
        $this->assertSame(
            $lastPayout,
            $this->reload($profile)->getLastPayoutAt()?->format('Y-m-d'),
            '… mais les 6 mois partent toujours du plus récent.',
        );
    }

    // ─── 4. La tâche de nuit ─────────────────────────────────────────────────

    public function testTacheDeNuit_Efface6MoisApres_EtPrevientLArtiste(): void
    {
        $paidLongAgo = $this->createArtistUser('ancien.versement@test.fr')->setFirstName('Awa');
        $paidRecently = $this->createArtistUser('versement.recent@test.fr');
        $neverPaid = $this->createArtistUser('jamais.paye@test.fr');
        $this->em->flush();

        $erased = $this->dossier($paidLongAgo, lastPayoutAt: '-7 months', withDocument: true);
        $document = $this->storage()->getAbsolutePath((string) $erased->getIdentityDocumentPath());
        $lastPayout = $erased->getLastPayoutAt();
        $this->assertNotNull($lastPayout);
        $this->dossier($paidRecently, lastPayoutAt: '-5 months', withDocument: true);
        $this->dossier($neverPaid, withDocument: true);
        $this->assertFileExists($document);

        [$code, $display] = $this->runCommand();

        $this->assertSame(Command::SUCCESS, $code, $display);
        $this->assertStringContainsString(sprintf('Effacé(s), compte(s) : n°%d', $paidLongAgo->getId()), $display);
        $this->assertStringNotContainsString('ancien.versement', $display, 'Le journal ne contient jamais d\'e-mail.');
        $this->assertStringNotContainsString('FR76', $display, 'Ni d\'IBAN.');

        $this->assertSame(
            [$paidRecently->getId(), $neverPaid->getId()],
            $this->remainingOwnerIds(),
            'Moins de 6 mois ou aucun versement noté : le dossier reste.',
        );
        $this->assertFileDoesNotExist($document, 'La pièce d\'identité est supprimée du disque.');
        $this->assertNotNull($this->em->find(User::class, $paidLongAgo->getId()), 'Le compte, lui, reste.');

        $this->assertEmailCount(1);
        $email = $this->getMailerMessage();
        $this->assertNotNull($email);
        $this->assertEmailAddressContains($email, 'to', 'ancien.versement@test.fr');
        $this->assertEmailSubjectContains($email, 'Tes coordonnées de versement ont été effacées');
        foreach (['assertEmailHtmlBodyContains', 'assertEmailTextBodyContains'] as $assertion) {
            $this->{$assertion}($email, 'Bonjour Awa,');
            $this->{$assertion}($email, sprintf('Ton dernier versement de Bazaart date du %s.', ProjectDateFormatter::long($lastPayout)));
            $this->{$assertion}($email, 'http://localhost/compte/versement');
        }

        // La nuit suivante, plus rien à faire. Le compteur d'e-mails s'additionne
        // d'une commande à l'autre : il reste à 1, aucun nouvel e-mail.
        [$code, $display] = $this->runCommand();
        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('Effacé(s), compte(s) : aucun', $display);
        $this->assertEmailCount(1);
    }

    // ─── 5. Jours limites, à dates fixes ─────────────────────────────────────

    public function testJoursLimites_LeJourMemePasLaVeille_EtFinDeMois(): void
    {
        $january = $this->dossier($this->createArtistUser('janvier@test.fr'), lastPayoutAt: '2027-01-15');
        $august = $this->dossier($this->createArtistUser('aout@test.fr'), lastPayoutAt: '2027-08-31');
        $service = $this->retentionService();

        // Versement du 15 janvier : effacé le 15 juillet à minuit, pas la veille au soir.
        $this->assertSame([], $service->profilesToErase(new \DateTimeImmutable('2027-07-14 23:59:59')));
        $this->assertSame(
            [$january->getId()],
            $this->ids($service->profilesToErase(new \DateTimeImmutable('2027-07-15 00:00:00'))),
        );

        // Versement du 31 août : 2028 est bissextile, effacé le 29 février, jamais en mars.
        $this->assertSame(
            [$january->getId()],
            $this->ids($service->profilesToErase(new \DateTimeImmutable('2028-02-28 23:59:59'))),
        );
        $this->assertSame(
            [$january->getId(), $august->getId()],
            $this->ids($service->profilesToErase(new \DateTimeImmutable('2028-02-29 00:00:00'))),
        );
    }

    // ─── 6. Simulation ───────────────────────────────────────────────────────

    public function testDryRun_ListeSansRienEffacerNiEnvoyer(): void
    {
        $creator = $this->createArtistUser();
        $profile = $this->dossier($creator, lastPayoutAt: '-7 months', withDocument: true);
        $lastPayout = $profile->getLastPayoutAt();
        $this->assertNotNull($lastPayout);
        $document = $this->storage()->getAbsolutePath((string) $profile->getIdentityDocumentPath());

        [$code, $display] = $this->runCommand(['--dry-run' => true]);

        $this->assertSame(Command::SUCCESS, $code);
        $this->assertStringContainsString('4. Dossiers de versement à effacer (6 mois après le dernier versement)', $display);
        $this->assertMatchesRegularExpression(sprintf(
            '/\b%d\s+%s\s+%s\b/',
            $creator->getId(),
            preg_quote($lastPayout->format('d/m/Y'), '/'),
            preg_quote(CreatorPayoutRetentionService::erasureDay($lastPayout)->format('d/m/Y'), '/'),
        ), $display);
        $this->assertSame([$creator->getId()], $this->remainingOwnerIds());
        $this->assertFileExists($document);
        $this->assertEmailCount(0);
    }

    // ─── 7. Pièce d'identité impossible à supprimer ──────────────────────────

    public function testPieceDIdentiteImpossibleASupprimer_RienNEstEfface(): void
    {
        $creator = $this->createArtistUser();
        $profile = $this->dossier($creator, lastPayoutAt: '-7 months', withDocument: true);
        $document = $this->storage()->getAbsolutePath((string) $profile->getIdentityDocumentPath());

        // Un disque qui refuse de supprimer le fichier.
        $stuckStorage = new class ($this->secureUploadsDir()) extends CreatorDocumentStorage {
            public function delete(string $relativePath): void
            {
            }
        };
        $payoutService = new CreatorPayoutService(
            $this->em,
            $this->repository(),
            $stuckStorage,
            $this->mailer(),
            'equipe@test.fr',
        );
        $service = new CreatorPayoutRetentionService($this->repository(), $payoutService, $this->mailer(), new NullLogger());

        $result = $service->eraseExpired(new \DateTimeImmutable());

        $this->assertSame([], $result['erased']);
        $this->assertSame([$creator], $result['failed']);
        $this->assertSame([$creator->getId()], $this->remainingOwnerIds(), 'Le dossier reste, pour un nouvel essai.');
        $this->assertFileExists($document);
        $this->assertEmailCount(0);
    }

    // ─── 8. E-mail en échec ──────────────────────────────────────────────────

    public function testEmailEnEchec_LeDossierEstQuandMemeEfface(): void
    {
        $creator = $this->createArtistUser();
        $this->dossier($creator, lastPayoutAt: '-7 months');

        $failingMailer = new class implements MailerInterface {
            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                throw new TransportException('Serveur d\'e-mails injoignable');
            }
        };
        $service = new CreatorPayoutRetentionService(
            $this->repository(),
            $this->payoutService(),
            $failingMailer,
            new NullLogger(),
        );

        $result = $service->eraseExpired(new \DateTimeImmutable());

        $this->assertSame([$creator], $result['erased']);
        $this->assertSame([$creator], $result['notNotified']);
        $this->assertSame([], $result['failed']);
        $this->assertSame([], $this->remainingOwnerIds());
    }

    // ─── 9. Export « Mes données » ───────────────────────────────────────────

    public function testExportMesDonnees_JourDuDernierVersement(): void
    {
        $creator = $this->createArtistUser();
        $this->dossier($creator, lastPayoutAt: '2026-12-01');

        $rgpdService = static::getContainer()->get(RgpdService::class);
        $this->assertInstanceOf(RgpdService::class, $rgpdService);
        $export = $rgpdService->exportUserData($this->reloadUser($creator));

        $this->assertIsArray($export['creator_payout']);
        $this->assertSame('2026-12-01', $export['creator_payout']['dernier_versement_le']);
    }

    // ─── 10. « Effacer ce dossier » ──────────────────────────────────────────

    public function testEffacerCeDossier_DepuisLAdmin_SurDemandeDeLArtiste(): void
    {
        $creator = $this->createArtistUser();
        $other = $this->createArtistUser('autre@test.fr');
        $profile = $this->dossier($creator, withDocument: true);
        $this->dossier($other, CreatorVerificationStatus::Pending);
        $document = $this->storage()->getAbsolutePath((string) $profile->getIdentityDocumentPath());

        $this->loginAs($this->createAdminUser());
        $crawler = $this->client->request('GET', '/admin/versements');
        $this->assertCount(2, $crawler->filter('form[action$="/effacer"]'), 'Le bouton est sur chaque dossier, validé ou en attente.');

        $form = $crawler->filter(sprintf('form[action="/admin/versements/%d/effacer"]', $profile->getId()))->form();
        $this->client->submit($form);
        $this->assertResponseRedirects('/admin/versements');
        $crawler = $this->client->followRedirect();

        $this->assertStringContainsString('Dossier effacé : pièce d\'identité, titulaire, IBAN, BIC et SIRET.', $crawler->filter('body')->text());
        $this->assertSame([$other->getId()], $this->remainingOwnerIds(), 'Seul ce dossier est effacé.');
        $this->assertFileDoesNotExist($document);

        // L'artiste retrouve une page vide, prête pour un nouveau dossier.
        $this->loginAs($creator);
        $crawler = $this->client->request('GET', '/compte/versement');
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $crawler->filter('.pf-status-card'));
    }

    public function testEffacerCeDossier_JetonInvalide_RienNEstEfface(): void
    {
        $creator = $this->createArtistUser();
        $profile = $this->dossier($creator);

        $this->loginAs($this->createAdminUser());
        $this->client->request('POST', sprintf('/admin/versements/%d/effacer', $profile->getId()), ['_token' => 'faux']);

        $this->assertResponseRedirects('/admin/versements');
        $this->assertSame([$creator->getId()], $this->remainingOwnerIds());
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /** Dossier de versement d'un artiste ; au besoin un versement et une vraie pièce d'identité sur le disque. */
    private function dossier(
        User $creator,
        CreatorVerificationStatus $status = CreatorVerificationStatus::Verified,
        ?string $lastPayoutAt = null,
        bool $withDocument = false,
    ): CreatorPayoutProfile {
        $profile = (new CreatorPayoutProfile())
            ->setUser($creator)
            ->setIban('FR7630006000011234567890189')
            ->setSiret('12345678901234')
            ->setAccountHolderName('Awa Diallo')
            ->setStatus($status)
            ->setLastPayoutAt($lastPayoutAt !== null ? new \DateTime($lastPayoutAt) : null);

        if ($withDocument) {
            $relativePath = sprintf('creator-docs/test_user%d_%s.pdf', $creator->getId() ?? 0, bin2hex(random_bytes(6)));
            $absolutePath = $this->storage()->getAbsolutePath($relativePath);
            if (!is_dir(\dirname($absolutePath))) {
                mkdir(\dirname($absolutePath), 0750, true);
            }
            file_put_contents($absolutePath, "%PDF-1.4\n% pièce d'identité de test\n");
            $this->files[] = $absolutePath;
            $profile->setIdentityDocumentPath($relativePath)->setIdentityDocumentOriginalName('cni.pdf');
        }

        $this->em->persist($profile);
        $this->em->flush();

        return $profile;
    }

    /** Le formulaire « Noter le versement » d'un dossier, tel que la page admin le montre. */
    private function recordForm(Crawler $crawler, CreatorPayoutProfile $profile): \Symfony\Component\DomCrawler\Form
    {
        $form = $crawler->filter(sprintf('form[action="/admin/versements/%d/versement"]', $profile->getId()));
        $this->assertCount(1, $form, 'Le bouton « Noter le versement » est sur le dossier validé.');

        return $form->form();
    }

    /** La date de dépôt n'a pas de setter : elle est posée au premier enregistrement. */
    private function setSubmittedAt(CreatorPayoutProfile $profile, string $submittedAt): void
    {
        $this->em->getConnection()->executeStatement(
            'UPDATE creator_payout_profiles SET submitted_at = :submittedAt WHERE id = :id',
            ['submittedAt' => (new \DateTime($submittedAt))->format('Y-m-d H:i:s'), 'id' => $profile->getId()],
        );
    }

    /** @return list<int|null> Comptes dont le dossier existe encore, par numéro. */
    private function remainingOwnerIds(): array
    {
        $this->em->clear();

        return array_map(
            static fn (mixed $id): int => (int) $id,
            $this->em->getConnection()->fetchFirstColumn('SELECT user_id FROM creator_payout_profiles ORDER BY user_id'),
        );
    }

    /**
     * @param list<CreatorPayoutProfile> $profiles
     *
     * @return list<int|null>
     */
    private function ids(array $profiles): array
    {
        return array_map(static fn (CreatorPayoutProfile $profile): ?int => $profile->getId(), $profiles);
    }

    private function reload(CreatorPayoutProfile $profile): CreatorPayoutProfile
    {
        $this->em->clear();
        $fresh = $this->em->find(CreatorPayoutProfile::class, $profile->getId());
        $this->assertInstanceOf(CreatorPayoutProfile::class, $fresh);

        return $fresh;
    }

    private function reloadUser(User $user): User
    {
        $this->em->clear();
        $fresh = $this->em->find(User::class, $user->getId());
        $this->assertInstanceOf(User::class, $fresh);

        return $fresh;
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

    private function retentionService(): CreatorPayoutRetentionService
    {
        $service = static::getContainer()->get(CreatorPayoutRetentionService::class);
        $this->assertInstanceOf(CreatorPayoutRetentionService::class, $service);

        return $service;
    }

    private function payoutService(): CreatorPayoutService
    {
        $service = static::getContainer()->get(CreatorPayoutService::class);
        $this->assertInstanceOf(CreatorPayoutService::class, $service);

        return $service;
    }

    private function repository(): CreatorPayoutProfileRepository
    {
        $repository = static::getContainer()->get(CreatorPayoutProfileRepository::class);
        $this->assertInstanceOf(CreatorPayoutProfileRepository::class, $repository);

        return $repository;
    }

    private function storage(): CreatorDocumentStorage
    {
        $storage = static::getContainer()->get(CreatorDocumentStorage::class);
        $this->assertInstanceOf(CreatorDocumentStorage::class, $storage);

        return $storage;
    }

    private function mailer(): MailerInterface
    {
        $mailer = static::getContainer()->get(MailerInterface::class);
        $this->assertInstanceOf(MailerInterface::class, $mailer);

        return $mailer;
    }

    private function secureUploadsDir(): string
    {
        $projectDir = static::getContainer()->getParameter('kernel.project_dir');
        $this->assertIsString($projectDir);

        return $projectDir . '/var/secure_uploads';
    }
}
