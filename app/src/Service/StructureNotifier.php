<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\OrganizationProfile;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Emails de décision sur une demande de compte structure (ADR-0044, D4 et D5).
 *
 * Envoyés à l'adresse de CONNEXION du compte (User::getEmail()), et pas à l'email de
 * contact de la structure : c'est la personne qui a fait la demande qui doit être
 * prévenue. Aucun email n'est envoyé à l'équipe (hors périmètre, D13).
 *
 * Un échec d'envoi ne bloque jamais la décision, quelle qu'en soit la cause (transport,
 * rendu du gabarit, adresse, génération d'une URL) : il est journalisé, et la méthode
 * renvoie false pour que l'admin soit prévenu (StructureDecisionResult::$emailSent,
 * puis message flash).
 *
 * Construction proche de ProjectNotifier (TemplatedEmail, Address, retour booléen), avec
 * une différence voulue : ProjectNotifier ne capture que TransportExceptionInterface,
 * alors qu'ici l'email est construit DANS le try et toute erreur est capturée
 * (\Throwable), comme EmailVerificationService et OnboardingService.
 *
 * La classe n'est pas final : les tests unitaires de StructureService la simulent.
 */
class StructureNotifier
{
    /** Même expéditeur que l'email de confirmation d'adresse (EmailVerificationService). */
    private const string FROM_EMAIL = 'noreply@bazaart.fr';
    private const string FROM_NAME  = 'Bazaart';

    public function __construct(
        private readonly MailerInterface $mailer,
        // Pour les URL ABSOLUES des boutons : un lien relatif ne mène nulle part depuis
        // une boîte mail.
        private readonly UrlGeneratorInterface $urlGenerator,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * Email « [Bazaart] Votre structure est validée » (gabarits emails/structure_approved.*).
     *
     * @param bool $wasArtist     vrai si la validation a retiré ROLE_ARTIST (le texte
     *                            prévient que Mon atelier n'est plus accessible)
     * @param bool $alertDisabled vrai si la validation a coupé l'alerte email de ressources
     *
     * @return bool vrai si l'email est parti, faux sinon (l'erreur est journalisée)
     */
    public function sendApproved(OrganizationProfile $orgProfile, bool $wasArtist, bool $alertDisabled): bool
    {
        return $this->send(
            $orgProfile,
            '[Bazaart] Votre structure est validée',
            'emails/structure_approved',
            // Variables des gabarits, calculées dans le try de send() (voir plus bas).
            fn () => [
                'structureName' => $orgProfile->getName(),
                'wasArtist'     => $wasArtist,
                'alertDisabled' => $alertDisabled,
                'dashboardUrl'  => $this->urlGenerator->generate('app_structure_dashboard', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ],
        );
    }

    /**
     * Email « [Bazaart] Votre demande de compte structure » (gabarits emails/structure_rejected.*).
     *
     * Pas de motif de refus : la décision admin n'a pas de champ « motif » (D5). Pour
     * toute question, la structure écrit à l'adresse de contact de Bazaart.
     *
     * @param bool $canBecomeArtist vrai si le compte peut utiliser « Je suis finalement
     *                              artiste » (ni artiste, ni structure, ni admin)
     *
     * @return bool vrai si l'email est parti, faux sinon (l'erreur est journalisée)
     */
    public function sendRejected(OrganizationProfile $orgProfile, bool $canBecomeArtist): bool
    {
        return $this->send(
            $orgProfile,
            '[Bazaart] Votre demande de compte structure',
            'emails/structure_rejected',
            fn () => [
                'structureName'   => $orgProfile->getName(),
                'canBecomeArtist' => $canBecomeArtist,
                'registerUrl'     => $this->urlGenerator->generate('app_structure_register', [], UrlGeneratorInterface::ABSOLUTE_URL),
            ],
        );
    }

    /**
     * Construit et envoie l'email (versions HTML et texte), sans jamais lever d'exception.
     *
     * Les gabarits reçoivent aussi la variable globale Twig contact_email
     * (config/packages/twig.yaml), disponible dans les emails comme dans les pages.
     *
     * @param string                        $template     chemin du gabarit sans extension
     *                                                    (« emails/structure_approved »)
     * @param \Closure(): array<string, mixed> $buildContext fabrique des variables des deux
     *                                                    gabarits, appelée dans le try
     */
    private function send(OrganizationProfile $orgProfile, string $subject, string $template, \Closure $buildContext): bool
    {
        // Gardé hors du try pour le journal ; reste null si le destinataire ne peut pas
        // être lu (profil incomplet, cas qui ne se produit pas avec un profil enregistré).
        $recipient = null;

        // Construction ET envoi dans le try : le mailer est synchrone (messenger.yaml :
        // transport sync://, aucun routage), le gabarit est donc rendu pendant send(),
        // et Address peut refuser une adresse. Les URL absolues sont générées ici aussi
        // (fabrique $buildContext). La décision est déjà enregistrée (flush fait par
        // StructureService) : aucune de ces erreurs ne doit remonter en 500, sinon
        // l'admin croirait que la décision a échoué.
        try {
            // User::getEmail() renvoie toujours une chaîne. Un compte anonymisé ne
            // reçoit rien : StructureService refuse les deux décisions avant d'arriver ici.
            $recipient = $orgProfile->getUser()->getEmail();

            $email = (new TemplatedEmail())
                ->from(new Address(self::FROM_EMAIL, self::FROM_NAME))
                ->to($recipient)
                ->subject($subject)
                // Gabarit HTML principal (tables et styles en ligne pour les clients mail)
                ->htmlTemplate($template . '.html.twig')
                // Version texte pour les clients qui bloquent le HTML
                ->textTemplate($template . '.txt.twig')
                ->context($buildContext());

            $this->mailer->send($email);

            return true;
        } catch (\Throwable $e) {
            // On garde la classe et le message de l'exception (pas l'objet entier) :
            // assez pour le diagnostic, sans trace volumineuse dans le journal.
            $this->logger->error('[Structures] Email de décision non envoyé', [
                'to'        => $recipient,
                'template'  => $template,
                'exception' => $e::class,
                'message'   => $e->getMessage(),
            ]);

            return false;
        }
    }
}
