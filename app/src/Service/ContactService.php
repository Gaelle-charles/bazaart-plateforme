<?php

declare(strict_types=1);

namespace App\Service;

use App\Enum\ContactSubject;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Traite le formulaire de contact : validation des champs, puis envoi de
 * l'e-mail à l'équipe.
 *
 * POURQUOI UN SERVICE ?
 * Règle du projet : pas de logique métier dans les contrôleurs. Le contrôleur
 * reçoit la requête et choisit la réponse ; « qu'est-ce qu'un message valide »
 * et « comment on l'envoie » sont décidés ici, à un seul endroit.
 */
class ContactService
{
    /** Longueur maximale du message : évite qu'un robot envoie un roman. */
    private const MAX_MESSAGE_LENGTH = 5000;

    public function __construct(
        private readonly MailerInterface $mailer,
        // Adresse de l'équipe, réglée dans config/services.yaml (app.contact_email).
        #[Autowire(param: 'app.contact_email')]
        private readonly string $contactEmail,
    ) {
    }

    /**
     * Nettoie et vérifie les champs envoyés par le formulaire.
     *
     * @param array<string, mixed> $input Champs bruts du formulaire (POST)
     *
     * @return array{
     *     data: array{name: string, email: string, organization: string, subject: ?ContactSubject, message: string},
     *     errors: array<string, string>
     * } `errors` est vide quand tout est valide ; sinon : nom du champ → message.
     */
    public function validate(array $input): array
    {
        // On n'accepte que des chaînes : un champ envoyé sous forme de tableau
        // (name[]=x) est traité comme vide plutôt que de provoquer une erreur.
        $read = static fn (string $key): string => is_string($input[$key] ?? null) ? trim($input[$key]) : '';

        $data = [
            'name'         => mb_substr($read('name'), 0, 120),
            'email'        => mb_substr($read('email'), 0, 180),
            'organization' => mb_substr($read('organization'), 0, 160),
            'subject'      => ContactSubject::tryFrom($read('subject')),
            'message'      => $read('message'),
        ];

        $errors = [];
        if ($data['name'] === '') {
            $errors['name'] = 'Indique ton nom.';
        }
        if ($data['email'] === '' || filter_var($data['email'], FILTER_VALIDATE_EMAIL) === false) {
            $errors['email'] = 'Indique une adresse e-mail valide.';
        }
        if ($data['subject'] === null) {
            $errors['subject'] = 'Choisis un sujet dans la liste.';
        }
        if ($data['message'] === '') {
            $errors['message'] = 'Écris ton message.';
        } elseif (mb_strlen($data['message']) > self::MAX_MESSAGE_LENGTH) {
            $errors['message'] = sprintf('Ton message est trop long (%d caractères maximum).', self::MAX_MESSAGE_LENGTH);
        }

        return ['data' => $data, 'errors' => $errors];
    }

    /**
     * Envoie le message à l'équipe.
     *
     * « Répondre » dans la messagerie de l'équipe écrit directement à la
     * personne (replyTo). L'expéditeur reste une adresse de NOTRE domaine :
     * envoyer « de la part de » l'adresse du visiteur ferait classer le
     * message en spam (règles SPF/DKIM des messageries).
     *
     * @param array{name: string, email: string, organization: string, subject: ?ContactSubject, message: string} $data Données validées
     *
     * @return bool false si le serveur de messagerie a refusé l'envoi
     */
    public function send(array $data): bool
    {
        $subjectLabel = $data['subject']?->label() ?? 'Nouveau message';

        $body = sprintf(
            "Nouveau message reçu depuis bazaart.fr\n\nSujet     : %s\nNom       : %s\nStructure : %s\nE-mail    : %s\n\nMessage :\n%s",
            $subjectLabel,
            $data['name'],
            $data['organization'] !== '' ? $data['organization'] : '(non précisée)',
            $data['email'],
            $data['message'],
        );

        $mail = (new Email())
            ->from('noreply@bazaart.fr')
            ->to($this->contactEmail)
            ->replyTo($data['email'])
            // Le nom vient d'un champ libre : on retire les retours à la ligne,
            // interdits dans l'objet d'un e-mail (protection contre l'injection d'en-têtes).
            ->subject(sprintf('[BazaArt · %s] %s', $subjectLabel, str_replace(["\r", "\n"], ' ', $data['name'])))
            ->text($body);

        try {
            $this->mailer->send($mail);
        } catch (TransportExceptionInterface) {
            return false;
        }

        return true;
    }
}
