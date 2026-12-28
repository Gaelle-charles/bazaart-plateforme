<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\ArtistProfile;
use App\Entity\ForumCategory;
use App\Entity\ForumReply;
use App\Entity\ForumThread;
use App\Entity\User;

/**
 * ForumAuthorNameTest — le forum n'affiche jamais l'e-mail des membres.
 *
 * Décision de Gaëlle : au forum, un membre apparaît sous le nom d'affichage
 * de son profil artiste, sinon sous son prénom (User::getPublicName()).
 * Auparavant, le forum montrait le début de l'e-mail (« kemi.adeola »).
 *
 * Trois comptes : une artiste qui ouvre un sujet, une membre sans profil
 * artiste qui répond, et une lectrice connectée (ni l'une ni l'autre).
 *
 * SCÉNARIOS :
 *   1. Page d'un sujet : nom d'affichage de l'artiste, prénom de la membre,
 *      aucune partie de leurs e-mails
 *   2. Liste d'une catégorie : « par » + nom d'affichage, pas l'e-mail
 */
final class ForumAuthorNameTest extends AbstractE2ETestCase
{
    private User $reader;

    protected function setUp(): void
    {
        parent::setUp();
        $this->purgeDatabase();

        $category = (new ForumCategory())
            ->setName('Général')
            ->setSlug('general')
            ->setDescription('Catégorie de test')
            ->setOrderPosition(0)
            ->setIsActive(true);

        $artist = $this->createArtistUser('kemi.adeola@test.fr')->setFirstName('Kemi');
        $artist->setArtistProfile((new ArtistProfile())->setDisplayName('Kemi Adéola'));

        $member = $this->createRegularUser('awa.diallo@test.fr')->setFirstName('Awa');

        $this->reader = $this->createRegularUser('lectrice@test.fr')->setFirstName('Lina');

        $thread = (new ForumThread())
            ->setCategory($category)
            ->setAuthor($artist)
            ->setTitle('Recherche une résidence')
            ->setSlug('recherche-une-residence')
            ->setContent('Quelqu\'un connaît une résidence en Guadeloupe ?');

        $reply = (new ForumReply())
            ->setThread($thread)
            ->setAuthor($member)
            ->setContent('Oui, regarde du côté de Pointe-à-Pitre.');

        // Tout est enregistré AVANT la première requête : le client de test
        // redémarre le kernel entre deux requêtes.
        $this->em->persist($category);
        $this->em->persist($artist->getArtistProfile());
        $this->em->persist($thread);
        $this->em->persist($reply);
        $this->em->flush();
    }

    // ─── 1. Page d'un sujet ──────────────────────────────────────────────────

    public function testSujet_AfficheNomDAffichageEtPrenom_JamaisLEMail(): void
    {
        $this->loginAs($this->reader);
        $this->client->request('GET', '/forum/general/recherche-une-residence');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.ft-post__author-name', 'Kemi Adéola');
        $this->assertSelectorTextContains('.ft-reply__author', 'Awa');
        $this->assertSelectorTextContains('.ft-reply-form__head', 'Répondre en tant que Lina');

        // On vérifie les e-mails des AUTEURS, vus par une autre membre. Le compte
        // de la lectrice n'est pas vérifié : l'en-tête du site lui montre son
        // propre compte, ce n'est pas l'affaire du forum.
        $html = (string) $this->client->getResponse()->getContent();
        foreach (['kemi.adeola', 'awa.diallo'] as $emailStart) {
            $this->assertStringNotContainsString($emailStart, $html,
                sprintf('Le début d\'e-mail « %s » ne doit apparaître nulle part sur la page.', $emailStart));
        }
    }

    // ─── 2. Liste d'une catégorie ────────────────────────────────────────────

    public function testCategorie_AfficheLeNomDAffichageDeLAuteur(): void
    {
        $this->loginAs($this->reader);
        $this->client->request('GET', '/forum/general');

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.fc-row__by', 'par Kemi Adéola');

        $html = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsString('kemi.adeola', $html);
    }
}
