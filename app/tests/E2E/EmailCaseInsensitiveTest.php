<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use Symfony\Component\Mime\Email;
use Symfony\Component\RateLimiter\RateLimiterFactory;

/**
 * EmailCaseInsensitiveTest — un compte se retrouve quelle que soit la casse de son
 * adresse email (ADR-0044).
 *
 * Le bug corrigé :
 *   Les adresses sont enregistrées telles qu'elles ont été saisies à l'inscription,
 *   majuscules comprises (« Alice@Exemple.fr »). Le mot de passe oublié mettait
 *   l'adresse tapée en minuscules, puis cherchait le compte à l'identique : un compte
 *   inscrit avec une majuscule ne recevait JAMAIS l'email de réinitialisation.
 *   La connexion, le renvoi du lien de confirmation, la connexion Google et le
 *   contrôle des doublons à l'inscription comparaient eux aussi à l'identique.
 *
 * Scénarios testés :
 *   1. Connexion en minuscules pour un compte inscrit avec des majuscules.
 *   2. Mot de passe oublié, adresse tapée exactement comme à l'inscription (le bug).
 *   3. Mot de passe oublié avec une autre casse : l'email part à l'adresse ENREGISTRÉE.
 *   4. Renvoi du lien de confirmation avec une autre casse.
 *   5. L'inscription refuse une adresse déjà prise, à la casse près.
 *   6. Deux comptes qui ne diffèrent que par la casse (possible avant cette
 *      correction) : l'adresse identique l'emporte, sinon le compte le plus ancien.
 *   7. La limite de renvois du lien de confirmation compte ensemble toutes les
 *      casses d'une adresse : changer les majuscules ne donne pas de nouveaux envois.
 *
 * La connexion Google n'est pas testée ici (il faudrait simuler Google) : elle
 * appelle la même méthode, UserRepository::findOneByEmailIgnoringCase().
 *
 * Note sur les emails : Symfony garde la trace des emails de la DERNIÈRE requête :
 * assertEmailCount() doit donc être appelé juste après le POST.
 */
class EmailCaseInsensitiveTest extends AbstractE2ETestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Base propre : chaque test crée ses comptes.
        $this->purgeDatabase();
    }

    // ─── Test 1 : connexion ──────────────────────────────────────────────────

    public function testLoginIgnoresCase(): void
    {
        $this->createTestUser(
            email:    'Alice.Casse@Exemple.fr',
            password: 'TestPass12!',
        );

        $this->client->request('GET', '/login');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/login', [
            'email'       => 'alice.casse@exemple.fr',
            'password'    => 'TestPass12!',
            '_csrf_token' => $csrfToken,
        ]);

        // Connexion réussie : direction le tableau de bord (LoginSuccessHandler).
        // Un échec renverrait vers /login.
        $this->assertResponseRedirects('/dashboard');
    }

    // ─── Test 2 : mot de passe oublié, adresse identique (le bug d'origine) ──

    public function testForgotPasswordFindsAccountRegisteredWithCapitals(): void
    {
        $this->createTestUser(
            email:    'Bob.Reset@Exemple.fr',
            password: 'TestPass12!',
        );

        $this->requestPasswordReset('Bob.Reset@Exemple.fr');

        // Avant la correction : aucun email (« bob.reset@… » cherché à l'identique).
        $this->assertEmailCount(1);
        $this->assertSame('Bob.Reset@Exemple.fr', $this->lastEmailRecipient());
    }

    // ─── Test 3 : mot de passe oublié, autre casse ───────────────────────────

    public function testForgotPasswordIgnoresCaseAndWritesToStoredAddress(): void
    {
        $this->createTestUser(
            email:    'Chloe.Reset@Exemple.fr',
            password: 'TestPass12!',
        );

        $this->requestPasswordReset('chloe.reset@exemple.fr');

        $this->assertEmailCount(1);
        // L'email part à l'adresse du compte, pas à celle tapée dans le formulaire.
        $this->assertSame('Chloe.Reset@Exemple.fr', $this->lastEmailRecipient());
    }

    // ─── Test 4 : renvoi du lien de confirmation, autre casse ────────────────

    public function testResendVerificationIgnoresCase(): void
    {
        $this->createTestUser(
            email:    'Dina.Attente@Exemple.fr',
            password: 'TestPass12!',
            verified: false,
        );

        $this->client->request('GET', '/verifier-email/confirmation');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/verifier-email/renvoyer', [
            'email'       => 'DINA.ATTENTE@exemple.fr',
            '_csrf_token' => $csrfToken,
        ]);

        $this->assertEmailCount(1);
        $this->assertSame('Dina.Attente@Exemple.fr', $this->lastEmailRecipient());
    }

    // ─── Test 5 : inscription, adresse déjà prise à la casse près ────────────

    public function testRegisterRefusesSameAddressWithOtherCase(): void
    {
        $this->createTestUser(
            email:    'emma.inscrite@exemple.fr',
            password: 'TestPass12!',
        );

        $this->client->request('GET', '/register');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/register', [
            'first_name'       => 'Emma',
            'last_name'        => 'Martin',
            'email'            => 'Emma.Inscrite@Exemple.fr',
            'password'         => 'AutreMotDePasse123!',
            'confirm_password' => 'AutreMotDePasse123!',
            '_csrf_token'      => $csrfToken,
        ]);

        // Même refus que pour une adresse identique (cf. RegistrationTest).
        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('body', 'déjà utilisé');

        // Toujours un seul compte pour cette boîte mail.
        $this->assertSame(1, $this->countAccountsIgnoringCase('emma.inscrite@exemple.fr'));
    }

    // ─── Test 6 : deux comptes qui ne diffèrent que par la casse ─────────────

    /**
     * Avant l'ADR-0044, l'inscription comparait les adresses à l'identique : deux
     * comptes peuvent exister pour « fanny.double@… » et « Fanny.Double@… ». Règle :
     * l'adresse identique à celle tapée l'emporte, sinon le compte le plus ancien.
     */
    public function testDuplicateAccountsExactAddressWinsElseOldest(): void
    {
        // Créé en premier : le plus ancien (plus petit id).
        $this->createTestUser(
            email:    'fanny.double@exemple.fr',
            password: 'TestPass12!',
        );
        $this->createTestUser(
            email:    'Fanny.Double@Exemple.fr',
            password: 'TestPass12!',
        );

        // Adresse identique à celle du second compte : c'est lui qui est retrouvé.
        $this->requestPasswordReset('Fanny.Double@Exemple.fr');
        $this->assertEmailCount(1);
        $this->assertSame('Fanny.Double@Exemple.fr', $this->lastEmailRecipient());

        // Aucune adresse identique : le compte le plus ancien.
        $this->requestPasswordReset('FANNY.DOUBLE@EXEMPLE.FR');
        $this->assertEmailCount(1);
        $this->assertSame('fanny.double@exemple.fr', $this->lastEmailRecipient());
    }

    // ─── Test 7 : limite de renvois, toutes casses confondues ────────────────

    /**
     * Le compte est retrouvé quelle que soit la casse tapée : la limite de renvois
     * (3 / 10 min / adresse en prod) doit donc compter « gael.limite@… » et
     * « GAEL.LIMITE@… » ensemble. Sinon, chaque variante aurait droit à ses propres
     * envois, tous vers la même boîte mail.
     *
     * La limite vit dans Redis (pool cache.app), y compris en test : on l'épuise
     * pour l'adresse en minuscules, puis on demande un renvoi en majuscules.
     */
    public function testResendLimitCountsAllCasesTogether(): void
    {
        $this->createTestUser(
            email:    'Gael.Limite@Exemple.fr',
            password: 'TestPass12!',
            verified: false,
        );

        /** @var RateLimiterFactory $factory */
        $factory = static::getContainer()->get('limiter.verify_email_limiter');
        $limiter = $factory->create('gael.limite@exemple.fr');
        $limiter->reset();

        try {
            // Épuise la limite de l'adresse en minuscules (1000 en test, 3 en prod).
            $remaining = $limiter->consume(1)->getRemainingTokens();
            if ($remaining > 0) {
                $limiter->consume($remaining);
            }

            $this->client->request('GET', '/verifier-email/confirmation');
            $this->assertResponseIsSuccessful();
            $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

            $this->client->request('POST', '/verifier-email/renvoyer', [
                'email'       => 'GAEL.LIMITE@Exemple.fr',
                '_csrf_token' => $csrfToken,
            ]);

            // Avant la correction : nouvelle limite pour cette casse, donc 1 email.
            $this->assertEmailCount(0);
            $this->assertResponseRedirects('/verifier-email/confirmation');

            $this->client->followRedirect();
            $this->assertSelectorTextContains('body', 'Trop de demandes');
        } finally {
            // Redis garde la limite 10 minutes : on la remet à zéro pour les
            // tests suivants et les prochains lancements.
            $limiter->reset();
        }
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Envoie le formulaire « Mot de passe oublié » avec cette adresse, et vérifie la
     * réponse neutre, la même que le compte existe ou non (anti-énumération).
     */
    private function requestPasswordReset(string $typedEmail): void
    {
        $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');

        $this->client->request('POST', '/mot-de-passe-oublie', [
            'email'       => $typedEmail,
            '_csrf_token' => $csrfToken,
        ]);

        $this->assertResponseIsSuccessful();
        $this->assertSelectorTextContains('.auth-success', 'Si un compte existe');
    }

    /** Adresse du destinataire du seul email envoyé par la dernière requête. */
    private function lastEmailRecipient(): string
    {
        $email = $this->getMailerMessage();
        $this->assertInstanceOf(Email::class, $email);

        return $email->getTo()[0]->getAddress();
    }

    /** Nombre de comptes dont l'adresse est celle-ci, à la casse près. */
    private function countAccountsIgnoringCase(string $email): int
    {
        return (int) $this->em->createQuery(
            'SELECT COUNT(u.id) FROM ' . User::class . ' u WHERE LOWER(u.email) = LOWER(:email)'
        )
            ->setParameter('email', $email)
            ->getSingleScalarResult();
    }
}
