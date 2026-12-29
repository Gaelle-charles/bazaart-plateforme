<?php

declare(strict_types=1);

namespace App\DTO\Atelier;

use App\Entity\OpportunityApplication;
use Symfony\Component\HttpFoundation\Request;

/**
 * Notes d'une candidature, envoyées par l'enregistrement automatique (atelier.js,
 * corps JSON) ou par le bouton « Enregistrer les notes » quand JavaScript est
 * désactivé (formulaire classique).
 */
final class ApplicationNotesData
{
    public string $notes = '';

    public static function fromRequest(Request $request): self
    {
        $data = new self();

        if (str_contains((string) $request->headers->get('Content-Type', ''), 'application/json')) {
            // toArray() lève une exception si le JSON est invalide : le contrôleur
            // ne nous appelle qu'après avoir vérifié le jeton, et une erreur 400
            // est la bonne réponse à un corps illisible.
            $payload = $request->toArray();
            $notes   = $payload['notes'] ?? '';
            $data->notes = \is_string($notes) ? $notes : '';
        } else {
            $data->notes = (string) $request->request->get('notes', '');
        }

        // Les navigateurs envoient les retours à la ligne en \r\n : on les
        // ramène à \n pour compter la longueur comme l'artiste la voit.
        $data->notes = str_replace("\r\n", "\n", $data->notes);

        return $data;
    }

    /** @return list<string> */
    public function validate(): array
    {
        if (mb_strlen($this->notes) > OpportunityApplication::NOTES_MAX_LENGTH) {
            return ['Les notes ne peuvent pas dépasser 50 000 caractères. Range une partie du texte dans un document.'];
        }

        return [];
    }
}
