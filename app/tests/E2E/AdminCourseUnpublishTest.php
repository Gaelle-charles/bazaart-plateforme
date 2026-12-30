<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\Course;
use App\Entity\CourseEnrollment;
use App\Entity\CourseModule;
use App\Entity\Lesson;
use App\Entity\User;
use App\Enum\CourseEventMode;
use App\Enum\CourseLevel;
use App\Enum\CourseType;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * AdminCourseUnpublishTest : le bouton admin « Retirer du site » d'une formation.
 *
 * Ce que l'on vérifie :
 *   1. le bouton de la liste retire la formation, sans supprimer ni la formation,
 *      ni les inscriptions, et « Publier » la remet en ligne ;
 *   2. ce que chacun voit ensuite : 404 pour le public, accès gardé pour un membre
 *      déjà inscrit, leçon d'aperçu fermée aux autres ;
 *   3. les refus : mauvais jeton CSRF, membre sans ROLE_ADMIN, événement à venir
 *      qui a des inscrits ;
 *   4. la commande app:seed:courses ne republie pas une formation retirée ;
 *   5. le catalogue vide reste propre (ni « 0 formation », ni filtres).
 */
class AdminCourseUnpublishTest extends AbstractE2ETestCase
{
    /** Titre avec une apostrophe, comme la vraie formation de démonstration. */
    private const TITLE = 'Introduction à l\'Afrobeats : test';
    private const SLUG  = 'introduction-afrobeats-test';

    private int $courseId;
    private int $previewLessonId;
    private User $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        // Une formation publiée, avec une leçon en aperçu gratuit et une inscrite.
        $course = $this->createCourse(self::SLUG, self::TITLE);

        $lesson = new Lesson();
        $lesson->setTitle('Leçon d\'aperçu')->setIsFreePreview(true)->setOrderPosition(1);
        $module = new CourseModule();
        $module->setTitle('Module 1')->setOrderPosition(1)->addLesson($lesson);
        $course->addModule($module);
        $this->em->persist($module);
        $this->em->persist($lesson);

        $this->member = $this->createRegularUser('inscrite@test.fr');
        $this->enroll($this->member, $course);

        $this->courseId        = (int) $course->getId();
        $this->previewLessonId = (int) $lesson->getId();
    }

    // ═════════════════════════════════════════════════════════════════════
    // Le bouton de la liste
    // ═════════════════════════════════════════════════════════════════════

    public function testButtonRetiresTheCourseWithoutDeletingAnything(): void
    {
        $publishedAt = $this->reloadCourse()->getPublishedAt()?->format('Y-m-d H:i:s');
        self::assertNotNull($publishedAt);

        $this->submitListButton('Retirer du site');

        self::assertResponseRedirects('/admin/formations');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--success', 'retirée du site. Inscriptions conservées : 1.');
        self::assertSelectorTextContains('.ak-table', 'Brouillon');

        $course = $this->reloadCourse();
        self::assertFalse($course->isPublished());
        self::assertCount(1, $this->em->getRepository(CourseEnrollment::class)->findAll(), 'L\'inscription doit être conservée');

        // Le bouton « Publier » remet la formation en ligne, à sa date d'origine.
        $this->submitListButton('Publier');

        $course = $this->reloadCourse();
        self::assertTrue($course->isPublished());
        self::assertSame($publishedAt, $course->getPublishedAt()?->format('Y-m-d H:i:s'), 'La date de première publication est figée');
    }

    /**
     * La demande de confirmation doit être du JavaScript valable même quand le
     * titre contient une apostrophe : sinon le navigateur envoie le formulaire
     * sans rien demander.
     */
    public function testConfirmationMessageSurvivesAnApostropheInTheTitle(): void
    {
        $this->loginAs($this->createAdminUser());

        foreach (['Retirer du site' => true, 'Publier' => false] as $label => $published) {
            $this->reloadCourse()->setIsPublished($published);
            $this->em->flush();

            $crawler  = $this->client->request('GET', '/admin/formations');
            $onsubmit = (string) $crawler->selectButton($label)->closest('form')?->attr('onsubmit');

            self::assertSame(1, preg_match('/^return confirm\((".*")\)$/s', $onsubmit, $matches), $onsubmit);
            $message = json_decode($matches[1], true, 512, \JSON_THROW_ON_ERROR);
            self::assertIsString($message);
            self::assertStringContainsString(self::TITLE, $message);
        }
    }

    public function testWrongTokenChangesNothing(): void
    {
        $this->loginAs($this->createAdminUser());
        $this->client->request('POST', $this->unpublishUrl(), ['_token' => 'jeton-invalide']);

        self::assertResponseRedirects('/admin/formations');
        self::assertTrue($this->reloadCourse()->isPublished());
    }

    public function testMemberWithoutAdminRoleIsRefused(): void
    {
        $this->loginAs($this->member);
        $this->client->request('POST', $this->unpublishUrl(), ['_token' => 'peu-importe']);

        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->reloadCourse()->isPublished());
    }

    // ═════════════════════════════════════════════════════════════════════
    // Ce que chacun voit d'une formation retirée
    // ═════════════════════════════════════════════════════════════════════

    public function testRetiredCourseIsGoneForVisitorsAndOtherMembers(): void
    {
        $this->retireCourse();

        // Visiteur non connecté : ni la page, ni le catalogue.
        $this->client->request('GET', '/formations/' . self::SLUG);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/formations');
        self::assertResponseIsSuccessful();
        self::assertStringNotContainsString(self::SLUG, (string) $this->client->getResponse()->getContent());

        // Membre connecté mais pas inscrit : pas de page, et la leçon d'aperçu
        // gratuit ne s'ouvre plus, même avec son adresse.
        $this->loginAs($this->createRegularUser('autre@test.fr'));
        $this->client->request('GET', '/formations/' . self::SLUG);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', $this->previewLessonUrl());
        self::assertResponseStatusCodeSame(403);
    }

    public function testPreviewLessonIsOpenWhileTheCourseIsPublished(): void
    {
        // Témoin du test précédent : c'est bien le retrait qui ferme l'aperçu.
        $this->loginAs($this->createRegularUser('autre@test.fr'));
        $this->client->request('GET', $this->previewLessonUrl());
        self::assertResponseIsSuccessful();
    }

    public function testEnrolledMemberKeepsAccessWithoutDeadLinks(): void
    {
        $this->retireCourse();
        $this->loginAs($this->member);

        // Espace apprenant et leçon : toujours ouverts.
        $this->client->request('GET', $this->previewLessonUrl());
        self::assertResponseIsSuccessful();
        $this->client->request('GET', '/formations/' . self::SLUG . '/learn');
        self::assertResponseIsSuccessful();

        // Le lien vers la présentation mène à une vraie page, qui ramène aux leçons.
        $this->client->clickLink('← Retour à la présentation');
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('a[href="/formations/' . self::SLUG . '/learn"]');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Événements
    // ═════════════════════════════════════════════════════════════════════

    /**
     * Le tableau de bord d'un inscrit n'affiche que les événements publiés :
     * retirer un événement à venir lui ferait perdre l'adresse sans prévenir.
     */
    public function testUpcomingEventWithParticipantsMustBeCancelledFirst(): void
    {
        $event = $this->createEvent('atelier-a-venir', '+10 days');
        $this->enroll($this->member, $event);
        $eventId = (int) $event->getId();

        $this->submitListButton('Retirer du site', $eventId);

        // Refus : on arrive sur la fiche, là où se trouve le bouton d'annulation.
        self::assertResponseRedirects('/admin/formations/' . $eventId . '/edit');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.flash--error', 'Il faut d\'abord annuler l\'événement');
        self::assertSelectorExists('form[action="/admin/formations/' . $eventId . '/annuler-evenement"]');
        self::assertTrue($this->reloadCourse($eventId)->isPublished());
    }

    public function testEventWithoutParticipantsOrAlreadyPastCanBeRetired(): void
    {
        $empty = $this->createEvent('atelier-sans-inscrit', '+10 days');
        $past  = $this->createEvent('atelier-passe', '-10 days');
        $this->enroll($this->member, $past);
        $ids = [(int) $empty->getId(), (int) $past->getId()];

        foreach ($ids as $id) {
            $this->submitListButton('Retirer du site', $id);
            self::assertResponseRedirects('/admin/formations');
            self::assertFalse($this->reloadCourse($id)->isPublished());
        }
    }

    // ═════════════════════════════════════════════════════════════════════
    // Commande de démonstration et catalogue vide
    // ═════════════════════════════════════════════════════════════════════

    public function testSeedCommandDoesNotPutARetiredCourseBackOnline(): void
    {
        $slugs = ['introduction-afrobeats-rythme-composition', 'cultural-engineering-projets-diaspora'];
        $this->runSeedCommand();

        foreach ($slugs as $slug) {
            $demo = $this->em->getRepository(Course::class)->findOneBy(['slug' => $slug]);
            self::assertInstanceOf(Course::class, $demo);
            self::assertTrue($demo->isPublished());
            $this->submitListButton('Retirer du site', (int) $demo->getId());
        }

        $this->runSeedCommand();

        $this->em->clear();
        foreach ($slugs as $slug) {
            $demos = $this->em->getRepository(Course::class)->findBy(['slug' => $slug]);
            self::assertCount(1, $demos);
            self::assertFalse($demos[0]->isPublished());
        }
    }

    public function testEmptyCatalogueShowsNeitherCounterNorFilters(): void
    {
        // Témoin : avec une formation publiée, compteur et filtres sont là.
        $this->client->request('GET', '/formations');
        self::assertSelectorTextContains('#catalogue', '1 formation disponible');
        self::assertSelectorExists('.cf-filters');

        $this->retireCourse();

        // Avec ou sans vieux filtre dans l'adresse : la même page, simple.
        foreach (['/formations', '/formations?niveau=debutant', '/formations?gratuit=1'] as $url) {
            $this->client->request('GET', $url);
            self::assertResponseIsSuccessful();
            self::assertSelectorTextSame('#catalogue', 'CATAlogue', $url);
            self::assertSelectorNotExists('.cf-filters', $url);
            self::assertSelectorTextSame('.cf-empty', 'Aucune formation disponible pour le moment. Reviens bientôt !', $url);
        }

        // La tuile Formations de l'accueil passe d'elle-même au titre sans chiffre.
        $this->client->request('GET', '/');
        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('a.tile[data-space="formations"] .tile__title', 'Les formations');
    }

    // ═════════════════════════════════════════════════════════════════════
    // Outils
    // ═════════════════════════════════════════════════════════════════════

    private function createCourse(string $slug, string $title): Course
    {
        $course = new Course();
        $course
            ->setSlug($slug)
            ->setTitle($title)
            ->setLevel(CourseLevel::BEGINNER)
            ->setIsPublished(true)
            ->setPublishedAt(new \DateTime('-30 days'));
        $this->em->persist($course);
        $this->em->flush();

        return $course;
    }

    private function createEvent(string $slug, string $startAt): Course
    {
        $event = $this->createCourse($slug, 'Atelier ' . $slug);
        $event
            ->setType(CourseType::EVENEMENT)
            ->setEventMode(CourseEventMode::PRESENTIEL)
            ->setEventStartAt(new \DateTime($startAt))
            ->setEventLocation('Lieu factice');
        $this->em->flush();

        return $event;
    }

    private function enroll(User $user, Course $course): void
    {
        $enrollment = new CourseEnrollment();
        $enrollment->setUser($user)->setCourse($course);
        $this->em->persist($enrollment);
        $this->em->flush();
    }

    /** Retire la formation de test directement en base (sans passer par l'admin). */
    private function retireCourse(): void
    {
        $this->reloadCourse()->setIsPublished(false);
        $this->em->flush();
    }

    /** Relit la formation en base : la requête HTTP a son propre EntityManager. */
    private function reloadCourse(?int $id = null): Course
    {
        $this->em->clear();
        $course = $this->em->find(Course::class, $id ?? $this->courseId);
        self::assertInstanceOf(Course::class, $course);

        return $course;
    }

    /**
     * Ouvre la liste admin et envoie le vrai formulaire du bouton : cela vérifie
     * d'un coup que le bouton existe et que son jeton CSRF est accepté.
     */
    private function submitListButton(string $label, ?int $id = null): void
    {
        $admin = $this->em->getRepository(User::class)->findOneBy(['email' => 'admin@test.fr'])
            ?? $this->createAdminUser();
        $this->loginAs($admin);

        $action  = $label === 'Publier' ? 'publish' : 'unpublish';
        $crawler = $this->client->request('GET', '/admin/formations');
        $form    = $crawler->filter(sprintf('form[action="/admin/formations/%d/%s"]', $id ?? $this->courseId, $action));
        self::assertCount(1, $form, sprintf('Bouton « %s » introuvable dans la liste.', $label));

        $this->client->submit($form->selectButton($label)->form());
    }

    private function unpublishUrl(): string
    {
        return '/admin/formations/' . $this->courseId . '/unpublish';
    }

    private function previewLessonUrl(): string
    {
        return '/formations/' . self::SLUG . '/learn/' . $this->previewLessonId;
    }

    private function runSeedCommand(): void
    {
        self::assertNotNull(static::$kernel);
        $tester = new CommandTester((new Application(static::$kernel))->find('app:seed:courses'));
        $tester->execute([]);
        $tester->assertCommandIsSuccessful();
    }
}
