<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Atelier;

use App\DTO\Atelier\ApplicationFormData;
use App\DTO\Atelier\ApplicationNotesData;
use App\Entity\OpportunityApplication;
use App\Enum\ApplicationStage;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Lecture et validation des formulaires de l'atelier (DTO, ADR-0040 lot 1).
 *
 * Le DTO est la seule porte d'entrée des données saisies : il doit refuser un
 * lien dangereux (javascript:…), une date impossible et une étape inventée,
 * avec un message en français prêt à afficher.
 */
class ApplicationFormDataTest extends TestCase
{
    public function testExternalApplicationNeedsATitle(): void
    {
        $data = $this->form(['title' => '   ']);

        self::assertSame(['Donne un titre à ta candidature (le nom de l\'appel, par exemple).'], $data->validate(true));
        // Une opportunité du catalogue garde le titre de sa fiche : pas d'erreur.
        self::assertSame([], $data->validate(false));
    }

    public function testValidExternalApplicationIsReadCorrectly(): void
    {
        $data = $this->form([
            'title'            => ' Résidence 2027 ',
            'organization'     => 'Fondation Clément',
            'url'              => 'www.exemple.fr/appel',
            'personalDeadline' => '2027-02-15',
            'stage'            => 'submitted',
        ]);

        self::assertSame([], $data->validate(true));
        self::assertSame('Résidence 2027', $data->title);
        self::assertSame('https://www.exemple.fr/appel', $data->url, 'Un lien sans protocole reçoit https://.');
        self::assertSame('2027-02-15 00:00:00', $data->personalDeadline?->format('Y-m-d H:i:s'));
        self::assertSame(ApplicationStage::Submitted, $data->stage);
    }

    public function testOrganizationLeftBlankBecomesNull(): void
    {
        self::assertNull($this->form(['title' => 'Appel', 'organization' => '  '])->organization);
    }

    public function testDangerousLinksAreRefused(): void
    {
        foreach (['javascript:alert(1)', 'data:text/html,xx', 'ftp://exemple.fr'] as $url) {
            $errors = $this->form(['title' => 'Appel', 'url' => $url])->validate(true);
            self::assertNotSame([], $errors, sprintf('Le lien « %s » doit être refusé.', $url));
        }
    }

    public function testImpossibleDateAndUnknownStageAreRefused(): void
    {
        $errors = $this->form(['title' => 'Appel', 'personalDeadline' => '2027-02-31', 'stage' => 'gagnee'])->validate(false);

        self::assertContains('La date limite n\'est pas une date valide.', $errors);
        self::assertContains('Cette étape n\'existe pas.', $errors);
    }

    public function testTooLongTitleIsRefused(): void
    {
        $errors = $this->form(['title' => str_repeat('a', OpportunityApplication::TITLE_MAX_LENGTH + 1)])->validate(true);

        self::assertSame(['Le titre ne peut pas dépasser 255 caractères.'], $errors);
    }

    public function testNotesAreReadFromJsonAndLimited(): void
    {
        $request = new Request(content: (string) json_encode(['notes' => "Ligne 1\r\nLigne 2"]));
        $request->headers->set('Content-Type', 'application/json');
        $notes = ApplicationNotesData::fromRequest($request);

        self::assertSame("Ligne 1\nLigne 2", $notes->notes, 'Les fins de ligne Windows sont normalisées.');
        self::assertSame([], $notes->validate());

        $tooLong = new Request(request: ['notes' => str_repeat('x', OpportunityApplication::NOTES_MAX_LENGTH + 1)]);
        self::assertNotSame([], ApplicationNotesData::fromRequest($tooLong)->validate());
    }

    /** @param array<string, string> $post */
    private function form(array $post): ApplicationFormData
    {
        return ApplicationFormData::fromRequest(new Request(request: $post));
    }
}
