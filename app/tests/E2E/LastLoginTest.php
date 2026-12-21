<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use App\Service\RgpdService;

/**
 * LastLoginTest — date de dernière connexion (ADR-0042).
 *
 * Elle sert à repérer les comptes inactifs depuis 3 ans. Se reconnecter annule
 * l'effacement annoncé par e-mail à un compte inactif.
 *
 * SCÉNARIOS :
 *   1. Connexion réussie : la date est enregistrée, l'effacement annoncé est annulé
 *   2. Mauvais mot de passe : rien ne change
 *   3. L'export RGPD contient la date ; la suppression du compte l'efface
 *
 * La connexion passe par le vrai formulaire : loginUser() ne déclenche pas les
 * écouteurs de connexion de Symfony.
 */
final class LastLoginTest extends AbstractE2ETestCase
{
    private const PASSWORD = 'TestPass12!';

    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $this->member = $this->createTestUser('nadia.connexion@test.fr', self::PASSWORD, ['ROLE_ARTIST']);
        // Compte prévenu il y a 10 jours qu'il serait supprimé faute de connexion.
        $this->member->setOnboardingCompleted(true)
            ->setLastLoginAt(new \DateTime('-3 years -1 month'))
            ->setInactivityWarningSentAt(new \DateTime('-10 days'));
        $this->em->flush();
    }

    // ─── 1. Connexion réussie ────────────────────────────────────────────────

    public function testConnexionReussie_EnregistreLaDateEtAnnuleLEffacementAnnonce(): void
    {
        $before = new \DateTime('-1 minute');

        $this->submitLogin(self::PASSWORD);

        $this->assertResponseRedirects();
        $this->assertStringNotContainsString('/login', (string) $this->client->getResponse()->headers->get('Location'));

        $user = $this->reload();
        $this->assertNotNull($user->getLastLoginAt());
        $this->assertGreaterThan($before, $user->getLastLoginAt());
        $this->assertNull($user->getInactivityWarningSentAt(), 'Se reconnecter doit annuler l\'effacement annoncé.');
    }

    // ─── 2. Mauvais mot de passe ─────────────────────────────────────────────

    public function testMauvaisMotDePasse_RienNeChange(): void
    {
        $this->submitLogin('MauvaisPass99!');

        $this->assertResponseRedirects('/login');

        $user = $this->reload();
        $this->assertLessThan(new \DateTime('-3 years'), $user->getLastLoginAt());
        $this->assertNotNull($user->getInactivityWarningSentAt());
    }

    // ─── 3. Export et suppression ────────────────────────────────────────────

    public function testExportContientLaDate_SuppressionLEfface(): void
    {
        /** @var RgpdService $rgpd */
        $rgpd = static::getContainer()->get(RgpdService::class);
        $user = $this->reload();

        $export = $rgpd->exportUserData($user);
        $this->assertSame($user->getLastLoginAt()?->format(\DateTimeInterface::ATOM), $export['user']['lastLoginAt']);
        $this->assertSame(
            $user->getInactivityWarningSentAt()?->format(\DateTimeInterface::ATOM),
            $export['user']['inactivityWarningSentAt'],
        );

        $rgpd->anonymizeUser($user);
        $this->em->clear();

        $erased = $this->reload();
        $this->assertTrue($erased->isAnonymized());
        $this->assertNull($erased->getLastLoginAt());
        $this->assertNull($erased->getInactivityWarningSentAt());
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    private function submitLogin(string $password): void
    {
        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/login', [
            'email'       => 'nadia.connexion@test.fr',
            'password'    => $password,
            '_csrf_token' => $csrfToken,
        ]);
    }

    /** Relit le compte en base, comme le ferait une autre requête. */
    private function reload(): User
    {
        $this->em->clear();
        $user = $this->em->find(User::class, $this->member->getId());
        $this->assertInstanceOf(User::class, $user);

        return $user;
    }
}
