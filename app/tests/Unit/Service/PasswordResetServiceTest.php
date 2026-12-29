<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Repository\UserRepository;
use App\Service\PasswordResetService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * PasswordResetService::resetPassword() : le lien de réinitialisation confirme aussi
 * l'adresse email (relecture du 28/12/2026).
 *
 * POURQUOI : un compte créé par le formulaire et jamais confirmé est refusé à la
 * connexion, avec Google aussi. GoogleAuthenticator envoie alors la personne vers
 * « Mot de passe oublié » : le lien, parti à l'adresse du compte, prouve l'accès à la
 * boîte, comme le lien de confirmation. Il remplace le mot de passe choisi à la
 * création et confirme l'adresse : le compte s'ouvre ensuite.
 *
 * Doubles : dépôt qui renvoie le compte du jeton, hacheur qui renvoie une valeur
 * fixe ; EntityManager, mailer et routeur sans effet (rien n'est envoyé ici).
 */
class PasswordResetServiceTest extends TestCase
{
    private const string TOKEN = 'jeton-de-reinitialisation-en-clair';

    public function testReinitialisationConfirmeLAdresse(): void
    {
        $user = $this->userWithValidToken();

        self::assertTrue($this->service($user)->resetPassword(self::TOKEN, 'NouveauMotDePasse12!'));

        self::assertTrue($user->isVerified(), 'Le lien prouve l\'accès à la boîte : l\'adresse est confirmée.');
        self::assertSame('nouveau-mot-de-passe-hache', $user->getPassword());
        // Usage unique, comme avant.
        self::assertNull($user->getResetTokenHash());
        self::assertNull($user->getResetTokenExpiresAt());
    }

    public function testCompteAnonymiseResteNonConfirme(): void
    {
        // Lien demandé juste avant l'anonymisation (valable une heure) : le compte
        // anonymisé doit rester non confirmé (RgpdService::anonymizeUser()).
        $user = $this->userWithValidToken()->setAnonymizedAt(new \DateTime('-5 minutes'));

        self::assertTrue($this->service($user)->resetPassword(self::TOKEN, 'NouveauMotDePasse12!'));

        self::assertFalse($user->isVerified());
    }

    public function testJetonExpireNeChangeRien(): void
    {
        $user = $this->userWithValidToken()->setResetTokenExpiresAt(new \DateTime('-1 minute'));

        self::assertFalse($this->service($user)->resetPassword(self::TOKEN, 'NouveauMotDePasse12!'));

        self::assertFalse($user->isVerified());
        self::assertSame('ancien-mot-de-passe-hache', $user->getPassword());
    }

    // ─── Outils ─────────────────────────────────────────────────────────────

    /** Compte pas encore confirmé, avec un jeton de réinitialisation valable 30 minutes. */
    private function userWithValidToken(): User
    {
        return (new User())
            ->setEmail('awa@test.fr')
            ->setPassword('ancien-mot-de-passe-hache')
            ->setIsVerified(false)
            ->setResetTokenHash(hash('sha256', self::TOKEN))
            ->setResetTokenExpiresAt(new \DateTime('+30 minutes'));
    }

    private function service(User $user): PasswordResetService
    {
        $userRepository = $this->createStub(UserRepository::class);
        // Le service cherche le compte par l'empreinte SHA-256 du jeton.
        $userRepository->method('findByResetTokenHash')->willReturnCallback(
            static fn (string $tokenHash): ?User => $tokenHash === $user->getResetTokenHash() ? $user : null,
        );

        $hasher = $this->createStub(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturn('nouveau-mot-de-passe-hache');

        return new PasswordResetService(
            $userRepository,
            $this->createStub(EntityManagerInterface::class),
            $hasher,
            $this->createStub(MailerInterface::class),
            $this->createStub(UrlGeneratorInterface::class),
            new NullLogger(),
        );
    }
}
