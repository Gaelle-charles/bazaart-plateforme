<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Structure;

use App\Entity\OrganizationProfile;
use App\Entity\User;
use App\Service\StructureNotifier;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\MockObject\Stub;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\BodyRenderer;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Exception\RouteNotFoundException;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;

/**
 * StructureNotifier (ADR-0044, D4 et D5) : emails de validation et de refus.
 *
 * Le mailer est simulé : on vérifie l'email construit (destinataire, expéditeur,
 * objet, gabarits, variables). Les derniers tests rendent aussi les quatre gabarits
 * avec un vrai Twig (strict_variables, variable globale contact_email), sans noyau
 * Symfony : chaque variable utilisée doit être fournie par le service, et les
 * paragraphes conditionnels suivent les booléens.
 *
 * Règle centrale : un échec d'envoi, quelle qu'en soit la cause, ne lève jamais
 * d'exception (la décision est déjà enregistrée). Il renvoie false et écrit une
 * erreur dans le journal, avec les clés to, template, exception et message.
 */
class StructureNotifierTest extends TestCase
{
    private const string LOGIN_EMAIL   = 'connexion@lambi.fr';
    private const string CONTACT_EMAIL = 'contact@lambi.fr';

    private MailerInterface&MockObject $mailer;
    private LoggerInterface&MockObject $logger;
    private UrlGeneratorInterface&Stub $urlGenerator;
    private OrganizationProfile $profile;

    /** Email reçu par le faux mailer. */
    private ?TemplatedEmail $sentEmail = null;

    protected function setUp(): void
    {
        $this->mailer       = $this->createMock(MailerInterface::class);
        $this->logger       = $this->createMock(LoggerInterface::class);
        $this->urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        // Une URL absolue seulement si on la demande en ABSOLUTE_URL : un lien relatif
        // ne mènerait nulle part depuis une boîte mail, et le test le verrait.
        $this->urlGenerator->method('generate')->willReturnCallback(
            static fn (string $name, array $parameters = [], int $referenceType = UrlGeneratorInterface::ABSOLUTE_PATH): string =>
                ($referenceType === UrlGeneratorInterface::ABSOLUTE_URL ? 'https://app.bazaart.fr' : '') . '/route/' . $name,
        );

        $user = (new User())->setEmail(self::LOGIN_EMAIL)->setRoles([]);
        $this->profile = (new OrganizationProfile())
            ->setUser($user)
            ->setName('Compagnie du Lambi')
            ->setContactEmail(self::CONTACT_EMAIL);
        $user->setOrganizationProfile($this->profile);
        $this->sentEmail = null;
    }

    // ─── Envoi réussi ───────────────────────────────────────────────────────

    public function testEmailDeValidation(): void
    {
        $this->expectOneEmail();
        $this->logger->expects(self::never())->method('error');

        $sent = $this->notifier()->sendApproved($this->profile, true, true);

        self::assertTrue($sent);
        $email = $this->sentEmail();
        $this->assertSentToLoginEmailFromBazaart($email);
        self::assertSame('[Bazaart] Votre structure est validée', $email->getSubject());
        self::assertSame('emails/structure_approved.html.twig', $email->getHtmlTemplate());
        self::assertSame('emails/structure_approved.txt.twig', $email->getTextTemplate());
        self::assertSame([
            'structureName' => 'Compagnie du Lambi',
            'wasArtist'     => true,
            'alertDisabled' => true,
            'dashboardUrl'  => 'https://app.bazaart.fr/route/app_structure_dashboard',
        ], $email->getContext());
    }

    public function testEmailDeValidationSansConversionNiAlerte(): void
    {
        // Les deux booléens arrivent tels quels dans les gabarits (paragraphes conditionnels).
        $this->expectOneEmail();
        $this->logger->expects(self::never())->method('error');

        self::assertTrue($this->notifier()->sendApproved($this->profile, false, false));

        $context = $this->sentEmail()->getContext();
        self::assertFalse($context['wasArtist']);
        self::assertFalse($context['alertDisabled']);
    }

    public function testEmailDeRefus(): void
    {
        $this->expectOneEmail();
        $this->logger->expects(self::never())->method('error');

        $sent = $this->notifier()->sendRejected($this->profile, true);

        self::assertTrue($sent);
        $email = $this->sentEmail();
        $this->assertSentToLoginEmailFromBazaart($email);
        self::assertSame('[Bazaart] Votre demande de compte structure', $email->getSubject());
        self::assertSame('emails/structure_rejected.html.twig', $email->getHtmlTemplate());
        self::assertSame('emails/structure_rejected.txt.twig', $email->getTextTemplate());
        self::assertSame([
            'structureName'   => 'Compagnie du Lambi',
            'canBecomeArtist' => true,
            'registerUrl'     => 'https://app.bazaart.fr/route/app_structure_register',
        ], $email->getContext());
    }

    public function testEmailDeRefusSansRetourArtiste(): void
    {
        $this->expectOneEmail();
        $this->logger->expects(self::never())->method('error');

        self::assertTrue($this->notifier()->sendRejected($this->profile, false));

        self::assertFalse($this->sentEmail()->getContext()['canBecomeArtist']);
    }

    // ─── Échecs : jamais d'exception, false et une erreur journalisée ───────

    public function testErreurDeTransportDonneFalseEtUneErreurJournalisee(): void
    {
        $this->mailer->expects(self::once())->method('send')
            ->willThrowException(new TransportException('Connexion SMTP refusée'));
        $this->expectLoggedError('emails/structure_approved', TransportException::class, 'Connexion SMTP refusée');

        self::assertFalse($this->notifier()->sendApproved($this->profile, true, false));
    }

    public function testErreurDeRenduDuGabaritDonneFalseEtUneErreurJournalisee(): void
    {
        // Le mailer est synchrone : une erreur de rendu Twig est levée par send().
        $this->mailer->expects(self::once())->method('send')
            ->willThrowException(new \RuntimeException('Variable "structureName" does not exist.'));
        $this->expectLoggedError('emails/structure_rejected', \RuntimeException::class, 'Variable "structureName" does not exist.');

        self::assertFalse($this->notifier()->sendRejected($this->profile, true));
    }

    public function testAdresseRefuseeDonneFalseSansAppelerLeMailer(): void
    {
        // Address refuse l'adresse pendant la construction, avant tout envoi : la
        // construction est dans le try, l'erreur est donc capturée aussi.
        $user = (new User())->setEmail('adresse invalide')->setRoles([]);
        $profile = (new OrganizationProfile())->setUser($user)->setName('Compagnie du Lambi');
        $this->mailer->expects(self::never())->method('send');
        $this->logger->expects(self::once())->method('error')->with(
            '[Structures] Email de décision non envoyé',
            self::callback(static function (array $context): bool {
                self::assertSame('adresse invalide', $context['to']);
                self::assertSame('emails/structure_approved', $context['template']);
                self::assertIsString($context['exception']);
                self::assertIsString($context['message']);

                return true;
            }),
        );

        self::assertFalse($this->notifier()->sendApproved($profile, false, false));
    }

    public function testErreurDeGenerationDUrlDonneFalse(): void
    {
        // Les URL absolues sont générées dans le try : une route introuvable ne remonte
        // pas en erreur 500 après une décision déjà enregistrée.
        $urlGenerator = $this->createStub(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willThrowException(new RouteNotFoundException('Route "app_structure_register" introuvable.'));
        $this->mailer->expects(self::never())->method('send');
        $this->expectLoggedError('emails/structure_rejected', RouteNotFoundException::class, 'Route "app_structure_register" introuvable.');

        self::assertFalse($this->notifier($urlGenerator)->sendRejected($this->profile, false));
    }

    // ─── Rendu réel des quatre gabarits ─────────────────────────────────────

    public function testGabaritsDeValidationSeRendentAvecTousLesParagraphes(): void
    {
        $this->expectOneEmail();
        $this->logger->expects(self::never())->method('error');
        $this->profile->setName('Compagnie <Lambi> & Cie');

        self::assertTrue($this->notifier()->sendApproved($this->profile, true, true));
        [$text, $html] = $this->render($this->sentEmail());

        self::assertStringStartsWith("BAZAART : votre structure est validée\n", $text);
        // Version texte : rien n'est échappé.
        self::assertStringContainsString('la structure « Compagnie <Lambi> & Cie » est validée sur Bazaart.', $text);
        self::assertStringContainsString('Ce compte n\'est plus un compte artiste', $text);
        self::assertStringContainsString('Votre alerte email sur les nouvelles opportunités est coupée', $text);
        self::assertStringContainsString('Accéder à mon espace structure : https://app.bazaart.fr/route/app_structure_dashboard', $text);
        self::assertStringContainsString('Écrivez-nous à contact@bazaart.test.', $text);
        // Une seule ligne vide entre deux paragraphes, même autour des blocs {% if %}.
        self::assertStringNotContainsString("\n\n\n", $text);
        // Version HTML : le nom est échappé, le bouton mène à l'espace structure.
        self::assertStringContainsString('« Compagnie &lt;Lambi&gt; &amp; Cie »', $html);
        self::assertStringContainsString('href="https://app.bazaart.fr/route/app_structure_dashboard"', $html);
        self::assertStringContainsString('Ce compte n\'est plus un compte artiste', $html);
        self::assertStringContainsString('Votre alerte email sur les nouvelles opportunités est coupée', $html);
        self::assertStringContainsString('mailto:contact@bazaart.test', $html);
        $this->assertNoLongDash($text, $html);
    }

    public function testGabaritsDeValidationSansConversionNiAlerte(): void
    {
        $this->expectOneEmail();
        $this->logger->expects(self::never())->method('error');

        self::assertTrue($this->notifier()->sendApproved($this->profile, false, false));
        [$text, $html] = $this->render($this->sentEmail());

        foreach ([$text, $html] as $body) {
            self::assertStringNotContainsString('plus un compte artiste', $body);
            self::assertStringNotContainsString('alerte email', $body);
            self::assertStringContainsString('il vous faudra vous reconnecter une fois', $body);
        }
        self::assertStringNotContainsString("\n\n\n", $text);
        $this->assertNoLongDash($text, $html);
    }

    public function testGabaritsDeRefusAvecEtSansRetourArtiste(): void
    {
        $this->mailer->expects(self::exactly(2))->method('send')->willReturnCallback(
            function (RawMessage $message): void {
                self::assertInstanceOf(TemplatedEmail::class, $message);
                $this->sentEmail = $message;
            },
        );
        $this->logger->expects(self::never())->method('error');
        $notifier = $this->notifier();

        // Avec « Je suis finalement artiste »
        self::assertTrue($notifier->sendRejected($this->profile, true));
        [$text, $html] = $this->render($this->sentEmail());

        self::assertStringStartsWith("BAZAART : votre demande de compte structure\n", $text);
        self::assertStringContainsString('Votre demande de compte structure pour « Compagnie du Lambi » n\'a pas été retenue pour le moment.', $text);
        self::assertStringContainsString('passer ce compte en compte artiste depuis la même page', $text);
        self::assertStringContainsString('Corriger et renvoyer ma demande : https://app.bazaart.fr/route/app_structure_register', $text);
        self::assertStringContainsString('passer ce compte en compte artiste depuis la même page', $html);
        self::assertStringContainsString('href="https://app.bazaart.fr/route/app_structure_register"', $html);
        self::assertStringNotContainsString("\n\n\n", $text);
        $this->assertNoLongDash($text, $html);

        // Sans
        $this->sentEmail = null;
        self::assertTrue($notifier->sendRejected($this->profile, false));
        [$text, $html] = $this->render($this->sentEmail());

        self::assertStringNotContainsString('compte artiste', $text);
        self::assertStringNotContainsString('compte artiste', $html);
        self::assertStringContainsString('Vous pouvez corriger les informations de votre structure', $text);
        self::assertStringNotContainsString("\n\n\n", $text);
        $this->assertNoLongDash($text, $html);
    }

    // ─── Outils ─────────────────────────────────────────────────────────────

    /**
     * Rend les deux gabarits de l'email avec un vrai Twig, réglé comme l'application
     * en test : strict_variables (config/packages/twig.yaml, when@test), échappement
     * selon l'extension du fichier (.html échappé, .txt non), variable globale
     * contact_email. Les gabarits d'email n'utilisent aucune fonction de Symfony.
     *
     * @return array{string, string} [version texte, version HTML]
     */
    private function render(TemplatedEmail $email): array
    {
        $twig = new Environment(new FilesystemLoader(\dirname(__DIR__, 4) . '/templates'), [
            'strict_variables' => true,
            'autoescape'       => 'name',
        ]);
        $twig->addGlobal('contact_email', 'contact@bazaart.test');
        (new BodyRenderer($twig))->render($email);

        $text = $email->getTextBody();
        $html = $email->getHtmlBody();
        self::assertIsString($text);
        self::assertIsString($html);

        return [$text, $html];
    }

    /** Aucun tiret long ni demi-cadratin dans un texte affiché (règle éditoriale). */
    private function assertNoLongDash(string ...$bodies): void
    {
        foreach ($bodies as $body) {
            self::assertStringNotContainsString("\u{2014}", $body);
            self::assertStringNotContainsString("\u{2013}", $body);
        }
    }


    private function notifier(?UrlGeneratorInterface $urlGenerator = null): StructureNotifier
    {
        return new StructureNotifier($this->mailer, $urlGenerator ?? $this->urlGenerator, $this->logger);
    }

    /** Le mailer doit recevoir exactement un TemplatedEmail, gardé pour les vérifications. */
    private function expectOneEmail(): void
    {
        $this->mailer->expects(self::once())->method('send')->willReturnCallback(
            function (RawMessage $message): void {
                self::assertInstanceOf(TemplatedEmail::class, $message);
                $this->sentEmail = $message;
            },
        );
    }

    private function sentEmail(): TemplatedEmail
    {
        self::assertNotNull($this->sentEmail, 'Aucun email n\'a été envoyé.');

        return $this->sentEmail;
    }

    /** À l'email de CONNEXION (pas à l'email de contact), depuis noreply@bazaart.fr. */
    private function assertSentToLoginEmailFromBazaart(TemplatedEmail $email): void
    {
        self::assertCount(1, $email->getTo());
        self::assertSame(self::LOGIN_EMAIL, $email->getTo()[0]->getAddress());
        self::assertNotSame(self::CONTACT_EMAIL, $email->getTo()[0]->getAddress());
        self::assertCount(1, $email->getFrom());
        self::assertSame('noreply@bazaart.fr', $email->getFrom()[0]->getAddress());
        self::assertSame('Bazaart', $email->getFrom()[0]->getName());
    }

    /** Une seule erreur journalisée, avec les quatre clés attendues. */
    private function expectLoggedError(string $template, string $exceptionClass, string $message): void
    {
        $this->logger->expects(self::once())->method('error')->with(
            '[Structures] Email de décision non envoyé',
            [
                'to'        => self::LOGIN_EMAIL,
                'template'  => $template,
                'exception' => $exceptionClass,
                'message'   => $message,
            ],
        );
    }
}
