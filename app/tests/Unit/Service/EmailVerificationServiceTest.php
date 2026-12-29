<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Entity\User;
use App\Service\EmailVerificationService;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\UriSigner;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use SymfonyCasts\Bundle\VerifyEmail\Exception\ExpiredSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\InvalidSignatureException;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\Exception\WrongEmailVerifyException;
use SymfonyCasts\Bundle\VerifyEmail\Generator\VerifyEmailTokenGenerator;
use SymfonyCasts\Bundle\VerifyEmail\Util\VerifyEmailQueryUtility;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelper;

/**
 * EmailVerificationService::isGenuineExpiredLink() : seul un VRAI lien expiré peut
 * montrer l'adresse du compte sur la page de confirmation (faille corrigée le
 * 28/12/2026, complément d'ADR-0043).
 *
 * Le vrai VerifyEmailHelper du bundle, réglé comme dans l'application (paramètre de
 * signature « signature », même route), avec une clé secrète de test. Seuls l'envoi
 * d'email, la base et le journal sont remplacés : ils ne servent pas à la validation.
 *
 * Ces tests fixent aussi l'ordre des contrôles du bundle installé (signature, puis
 * date, puis jeton de l'adresse), sur lequel repose la méthode : si une mise à jour
 * le changeait, ils le diraient.
 */
class EmailVerificationServiceTest extends TestCase
{
    private const string SECRET = 'cle-secrete-des-tests-unitaires';

    private User $user;

    protected function setUp(): void
    {
        $this->user = (new User())->setEmail('awa@test.fr');
        // Pas de setId() sur une entité Doctrine : réflexion, comme dans les autres tests.
        (new \ReflectionProperty(User::class, 'id'))->setValue($this->user, 42);
    }

    public function testVraiLienExpireEstReconnu(): void
    {
        $link    = $this->link(lifetime: -60);
        $failure = $this->failureOf($link);

        self::assertInstanceOf(ExpiredSignatureException::class, $failure);
        self::assertTrue($this->service()->isGenuineExpiredLink($failure, Request::create($link), $this->user));
    }

    public function testVraiLienExpireEnvoyeAUneAncienneAdresseNEstPasReconnu(): void
    {
        $link = $this->link(lifetime: -60);
        // Adresse changée depuis l'envoi (ici, anonymisation à la suppression du compte).
        $this->user->setEmail('anonymise_42@' . User::DELETED_ACCOUNT_EMAIL_DOMAIN);

        $failure = $this->failureOf($link);

        // Ordre du bundle : la date est contrôlée AVANT le jeton de l'adresse. Le lien
        // est refusé comme « expiré », pas comme « adresse changée »…
        self::assertInstanceOf(ExpiredSignatureException::class, $failure);
        // … d'où le contrôle du jeton refait par la méthode.
        self::assertFalse($this->service()->isGenuineExpiredLink($failure, Request::create($link), $this->user));
    }

    public function testLienTrafiqueNEstPasReconnu(): void
    {
        $realLink = $this->link(lifetime: -60);

        $tamperedLinks = [
            'jeton modifié'                   => $realLink . 'x',
            'numéro changé'                   => (string) preg_replace('/([?&]id=)\d+/', '${1}43', $realLink),
            'sans signature'                  => 'http://localhost/verifier-email?id=42',
            'signature inventée, date passée' => 'http://localhost/verifier-email?expires=1&id=42&signature=inventee&token=invente',
        ];

        foreach ($tamperedLinks as $label => $link) {
            $failure = $this->failureOf($link);

            // Ordre du bundle : la signature est contrôlée en premier, avant la date.
            self::assertInstanceOf(InvalidSignatureException::class, $failure, $label);
            self::assertFalse(
                $this->service()->isGenuineExpiredLink($failure, Request::create($link), $this->user),
                $label,
            );
        }
    }

    public function testLienValableEnvoyeAUneAncienneAdresseNEstPasReconnu(): void
    {
        $link = $this->link(lifetime: 3600);
        $this->user->setEmail('nouvelle@test.fr');

        $failure = $this->failureOf($link);

        self::assertInstanceOf(WrongEmailVerifyException::class, $failure);
        self::assertFalse($this->service()->isGenuineExpiredLink($failure, Request::create($link), $this->user));
    }

    /**
     * Défense en profondeur : même avec l'exception « expiré » (si une version future
     * du bundle contrôlait la date avant la signature), un jeton qui n'est pas celui
     * de l'adresse actuelle ne suffit pas. Le jeton est une empreinte faite avec la clé
     * secrète : impossible à fabriquer sans elle.
     */
    public function testExceptionDExpirationAvecUnFauxJetonNEstPasReconnue(): void
    {
        $expired = new ExpiredSignatureException();

        foreach ([
            'faux jeton'         => 'http://localhost/verifier-email?expires=1&id=42&signature=x&token=invente',
            'sans jeton'         => 'http://localhost/verifier-email?expires=1&id=42&signature=x',
            'jeton en tableau'   => 'http://localhost/verifier-email?expires=1&id=42&signature=x&token%5B%5D=invente',
        ] as $label => $link) {
            self::assertFalse($this->service()->isGenuineExpiredLink($expired, Request::create($link), $this->user), $label);
        }
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /** Le service, avec le vrai helper du bundle (durée de 24 heures, comme en production). */
    private function service(): EmailVerificationService
    {
        return new EmailVerificationService(
            $this->helper(lifetime: 86400),
            $this->createStub(MailerInterface::class),
            $this->createStub(EntityManagerInterface::class),
            new NullLogger(),
        );
    }

    /**
     * VerifyEmailHelper du bundle, avec les réglages de son service
     * (verify_email_services.php : signataire d'URL avec le paramètre « signature »,
     * générateur de jeton avec la même clé) et la durée de vie voulue.
     */
    private function helper(int $lifetime): VerifyEmailHelper
    {
        $routes = new RouteCollection();
        $routes->add('app_verify_email', new Route('/verifier-email'));

        return new VerifyEmailHelper(
            new UrlGenerator($routes, new RequestContext('', 'GET', 'localhost', 'http')),
            new UriSigner(self::SECRET, 'signature'),
            new VerifyEmailQueryUtility(),
            new VerifyEmailTokenGenerator(self::SECRET),
            $lifetime,
        );
    }

    /**
     * Lien envoyé au compte, comme EmailVerificationService::sendVerificationEmail()
     * le fabrique (identifiant en paramètre), valable $lifetime secondes (négatif :
     * déjà expiré).
     */
    private function link(int $lifetime): string
    {
        return $this->helper($lifetime)->generateSignature(
            'app_verify_email',
            (string) $this->user->getId(),
            $this->user->getEmail(),
            ['id' => (string) $this->user->getId()],
        )->getSignedUrl();
    }

    /** Exception levée par la vraie validation du clic sur ce lien. */
    private function failureOf(string $link): VerifyEmailExceptionInterface
    {
        try {
            $this->service()->handleVerification(Request::create($link), $this->user);
        } catch (VerifyEmailExceptionInterface $failure) {
            return $failure;
        }

        self::fail('Ce lien aurait dû être refusé : ' . $link);
    }
}
