<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Address;
use SymfonyCasts\Bundle\VerifyEmail\Exception\VerifyEmailExceptionInterface;
use SymfonyCasts\Bundle\VerifyEmail\VerifyEmailHelperInterface;

/**
 * EmailVerificationService — Logique métier de la vérification d'adresse email.
 *
 * Ce service est le pendant de PasswordResetService pour la vérification d'email.
 * Il encapsule deux responsabilités :
 *
 *   1. sendVerificationEmail() — Génère une URL signée et envoie l'email de confirmation
 *      resendIfPending()       — Même envoi à partir d'une adresse, seulement si le
 *                                compte attend sa confirmation (renvoi du lien)
 *   2. handleVerification()    — Valide la signature lors du clic sur le lien
 *
 * ─── Comment fonctionne symfonycasts/verify-email-bundle ? ─────────────────────
 *
 * Le bundle VerifyEmailHelper génère une URL "signée" avec :
 *   - L'id de l'utilisateur (userId)
 *   - L'email de l'utilisateur (pour détecter un changement d'email entre l'envoi et la vérification)
 *   - Une date d'expiration (configurable)
 *   - Une signature HMAC (basée sur APP_SECRET) qui garantit que l'URL n'a pas été falsifiée
 *
 * Aucun token n'est stocké en base de données : toute l'information est dans l'URL elle-même.
 * Avantage : simplicité, pas de colonne supplémentaire, pas de nettoyage à faire.
 *
 * ─── Expiration ────────────────────────────────────────────────────────────────
 *
 * La durée de validité se règle dans config/packages/symfonycasts_verify_email.yaml
 * (clé lifetime, en secondes). Elle est de 24 heures depuis l'ADR-0043 (avant :
 * 1 heure, la valeur par défaut du bundle). Le lien de réinitialisation du mot de
 * passe (PasswordResetService) reste à 1 heure : voir le commentaire du fichier yaml.
 *
 * La durée AFFICHÉE (email, page /verifier-email/confirmation) vient d'une seule
 * constante, LINK_VALIDITY_LABEL ci-dessous, à garder synchronisée avec le yaml.
 *
 * ─── Sécurité ──────────────────────────────────────────────────────────────────
 *
 * - L'URL signée devient invalide si l'email de l'utilisateur change.
 * - La signature utilise APP_SECRET : impossible à forger sans accès au serveur.
 * - Un lien déjà utilisé (isVerified=true) est ignoré gracieusement.
 */
class EmailVerificationService
{
    /** Adresse expéditrice — cohérente avec PasswordResetService et les autres services email */
    private const FROM_EMAIL = 'noreply@bazaart.fr';
    private const FROM_NAME  = 'Bazaart';

    /**
     * Durée de validité du lien, telle qu'on l'écrit à la personne.
     *
     * Publique : AuthController la passe aussi à la page /verifier-email/confirmation,
     * pour que l'email et la page disent la même chose.
     * ⚠️ À garder synchronisée avec lifetime (86400 secondes) dans
     * config/packages/symfonycasts_verify_email.yaml.
     */
    public const LINK_VALIDITY_LABEL = '24 heures';

    public function __construct(
        private readonly VerifyEmailHelperInterface $verifyEmailHelper,
        private readonly MailerInterface            $mailer,
        private readonly EntityManagerInterface     $em,
        private readonly LoggerInterface            $logger,
    ) {}

    // ─── Méthode 1 : Envoi de l'email de confirmation ────────────────────────

    /**
     * Génère une URL signée et envoie l'email de confirmation à l'utilisateur.
     *
     * L'URL signée est générée par VerifyEmailHelper et pointe vers la route
     * app_verify_email. Elle contient une signature HMAC qui expire après 24 heures
     * (lifetime dans symfonycasts_verify_email.yaml).
     *
     * En cas d'échec SMTP, l'erreur est loguée sans remonter d'exception
     * (même comportement que PasswordResetService::sendResetEmail()).
     *
     * @param User        $user   L'utilisateur qui vient de s'inscrire
     * @param string|null $intent Intention portée par le LIEN de confirmation.
     *                            Seule la valeur 'matching' est actuellement traitée
     *                            (ADR-0033) : elle est ajoutée aux extraParams SIGNÉS
     *                            de l'URL, ce qui la rend DEVICE-INDEPENDENT — contrairement
     *                            à un signal en session, elle survit à un clic sur le lien
     *                            depuis un autre appareil que celui de l'inscription.
     *                            null = comportement inchangé (aucun paramètre ajouté).
     */
    public function sendVerificationEmail(User $user, ?string $intent = null): void
    {
        // ── Étape 1 : Générer la signature ───────────────────────────────────
        //
        // generateSignature() prend 3 paramètres :
        //   - Le nom de la route de vérification (doit correspondre à une route existante)
        //   - L'id de l'utilisateur (inclus dans la signature pour l'identifier)
        //   - Son email (inclus pour invalider le lien si l'email change)
        //
        // Le résultat est un objet SignatureComponents qui contient l'URL signée
        // avec les paramètres d'expiration et la signature HMAC ajoutés en query string.

        // 4e paramètre de generateSignature() : paramètres ajoutés EN CLAIR dans l'URL
        // (et inclus dans la signature HMAC — donc infalsifiables sans invalider le lien).
        //   - 'id' est indispensable : au moment du clic, l'utilisateur n'est PAS connecté,
        //     donc le contrôleur a besoin de l'id présent dans l'URL (?id=...) pour charger
        //     le bon User AVANT de valider la signature.
        //   - 'intent' (ADR-0033) : ajouté UNIQUEMENT si $intent === 'matching'. Porté par
        //     le lien lui-même, il permet à AuthController::verifyEmail() de savoir que
        //     l'utilisateur doit atterrir sur la section matching, SANS dépendre d'un
        //     signal de session (qui serait absent si le lien est cliqué sur un autre appareil).
        $extraParams = ['id' => (string) $user->getId()];
        if ($intent === 'matching') {
            $extraParams['intent'] = 'matching';
        }

        $signatureComponents = $this->verifyEmailHelper->generateSignature(
            'app_verify_email',
            (string) $user->getId(),
            $user->getEmail(),
            $extraParams,
        );

        // L'URL complète avec signature, valide pour 24 heures
        $verifyUrl = $signatureComponents->getSignedUrl();

        // ── Étape 2 : Envoyer l'email ─────────────────────────────────────────
        //
        // « Vous » pour une structure, « tu » pour un artiste (décision de Gaëlle du
        // 19/12/2026, ADR-0046) : l'objet et les deux gabarits suivent le COMPTE, quel
        // que soit l'endroit d'où part l'email (inscription, page de confirmation,
        // page de connexion). Personne n'est connecté ici : le choix se fait sur les
        // données stockées du compte (User::isAddressedAsStructure()).
        $isStructure = $user->isAddressedAsStructure();

        try {
            $email = (new TemplatedEmail())
                // Expéditeur avec nom d'affichage — cohérent avec les autres emails du projet
                ->from(new Address(self::FROM_EMAIL, self::FROM_NAME))
                ->to($user->getEmail())
                ->subject($isStructure
                    ? '[Bazaart] Confirmez votre adresse email'
                    : '[Bazaart] Confirme ton adresse email')
                // Template HTML principal (tables + CSS inline pour compatibilité email)
                ->htmlTemplate('emails/verify_email.html.twig')
                // Fallback texte brut pour clients qui bloquent le HTML
                ->textTemplate('emails/verify_email.txt.twig')
                // Variables injectées dans le template Twig
                ->context([
                    'user'         => $user,
                    'verifyUrl'    => $verifyUrl,
                    // Durée lisible pour l'utilisateur — même constante que sur la page
                    // /verifier-email/confirmation (cf. LINK_VALIDITY_LABEL)
                    'expiresIn'    => self::LINK_VALIDITY_LABEL,
                    // true : textes en « vous » (structure) ; false : en « tu » (artiste)
                    'isStructure'  => $isStructure,
                ]);

            $this->mailer->send($email);

            $this->logger->info(
                sprintf('Email de confirmation envoyé à %s', $user->getEmail()),
                ['user_id' => $user->getId()]
            );

        } catch (\Throwable $e) {
            // On attrape toute erreur (SMTP, rendu Twig...) pour ne pas bloquer
            // l'utilisateur. L'erreur est loguée pour le diagnostic.
            // L'utilisateur peut demander un renvoi via la page dédiée.
            $this->logger->error(
                sprintf('Échec envoi email de confirmation à %s : %s', $user->getEmail(), $e->getMessage()),
                [
                    'user_id'   => $user->getId(),
                    'exception' => $e,
                ]
            );
        }
    }

    // ─── Méthode 1 bis : Renvoi du lien, à partir d'une adresse ──────────────

    /**
     * Renvoie un lien de confirmation à cette adresse, SI elle correspond à un
     * compte qui attend encore sa confirmation. Sinon, ne fait rien.
     *
     * Appelée par AuthController::resendVerificationEmail(), dont le formulaire est
     * public : n'importe qui peut y taper n'importe quelle adresse.
     *
     * Elle ne renvoie rien (void), exprès : le contrôleur ne doit pas savoir si un
     * email est parti, pour répondre pareil dans tous les cas (anti-énumération des
     * comptes). Même principe que PasswordResetService::requestReset().
     *
     * @param string      $email  Adresse déjà validée par le contrôleur (format email)
     * @param string|null $intent Intention à porter dans le lien (cf. sendVerificationEmail())
     */
    public function resendIfPending(string $email, ?string $intent = null): void
    {
        // Recherche insensible aux majuscules, comme la connexion (ADR-0045) :
        // « alice@… » retrouve le compte inscrit en « Alice@… ».
        $user = $this->em->getRepository(User::class)->findOneByEmailIgnoringCase($email);

        // Aucun compte, ou compte déjà confirmé : on n'envoie rien, en silence.
        if ($user === null || $user->isVerified()) {
            return;
        }

        $this->sendVerificationEmail($user, $intent);
    }

    // ─── Méthode 2 : Validation du lien de confirmation ──────────────────────

    /**
     * Valide la signature contenue dans la requête de vérification.
     *
     * Cette méthode est appelée quand l'utilisateur clique sur le lien reçu par email.
     * Elle vérifie :
     *   1. Que la signature HMAC est valide (non falsifiée)
     *   2. Que le lien n'a pas expiré
     *   3. Que l'email dans le lien correspond toujours à l'email de l'utilisateur
     *
     * Si tout est OK : marque l'utilisateur comme vérifié et persiste.
     * Sinon : lève une VerifyEmailExceptionInterface que le contrôleur doit attraper.
     *
     * @param Request $request La requête HTTP contenant l'URL signée (query string)
     * @param User    $user    L'utilisateur identifié par l'id dans l'URL
     *
     * @throws VerifyEmailExceptionInterface si la signature est invalide ou expirée
     */
    public function handleVerification(Request $request, User $user): void
    {
        // validateEmailConfirmation() vérifie la signature HMAC et l'expiration.
        // En cas de problème, elle lève une exception spécifique au bundle :
        //   - ExpiredSignatureException     → lien expiré
        //   - InvalidSignatureException     → URL falsifiée
        //   - WrongEmailVerifyException     → l'email a changé depuis l'envoi
        //
        // Ces exceptions implémentent toutes VerifyEmailExceptionInterface,
        // ce qui permet au contrôleur de les attraper en un seul catch.
        // validateEmailConfirmationFromRequest() remplace validateEmailConfirmation()
        // (dépréciée depuis verify-email-bundle v1.17). On lui passe directement la Request :
        // le bundle en extrait l'URI signée. Mêmes contrôles (signature HMAC, expiration, email).
        $this->verifyEmailHelper->validateEmailConfirmationFromRequest(
            $request,
            (string) $user->getId(),     // L'id attendu (doit correspondre à celui dans l'URL)
            $user->getEmail(),           // L'email attendu (doit correspondre à celui dans l'URL)
        );

        // ── La signature est valide : marquer l'utilisateur comme vérifié ────
        $user->setIsVerified(true);

        // flush() sans persist() : l'entité est déjà gérée par Doctrine
        // (elle a été chargée depuis la BDD par le repository).
        $this->em->flush();

        $this->logger->info(
            sprintf('Email confirmé pour l\'utilisateur %s', $user->getEmail()),
            ['user_id' => $user->getId()]
        );
    }
}
