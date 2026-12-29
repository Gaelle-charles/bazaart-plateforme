<?php

declare(strict_types=1);

namespace App\Tests\E2E;

use App\Entity\User;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Client\OAuth2ClientInterface;
use League\OAuth2\Client\Provider\GoogleUser;
use League\OAuth2\Client\Token\AccessToken;
use Symfony\Bridge\Twig\Mime\TemplatedEmail;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * GoogleUnconfirmedAccountTest — connexion Google sur un compte inscrit par le
 * formulaire et jamais confirmé (relecture du 28/12/2026, défaut venu de main).
 *
 * Le défaut corrigé :
 *   Quelqu'un s'inscrit par le formulaire (choix « Structure »), en
 *   « Lakou.Collectif@gmail.com », et ne clique jamais le lien de confirmation.
 *   Plus tard, « S'inscrire avec Google » : Google donne « lakou.collectif@gmail.com »,
 *   le compte est retrouvé à la casse près (ADR-0045), et UserChecker le refuse
 *   (adresse pas encore confirmée). La page disait seulement « La connexion via Google
 *   a échoué. Veuillez réessayer. » : réessayer échouait à chaque fois, sans piste.
 *
 * Le refus est GARDÉ : confirmer le compte sur la foi de Google garderait le mot de
 * passe choisi à sa création, peut-être par quelqu'un d'autre que la propriétaire de
 * l'adresse. La personne est envoyée vers « Mot de passe oublié » : le lien remplace
 * ce mot de passe et confirme l'adresse (PasswordResetService::resetPassword()).
 *
 * Scénarios testés :
 *   1. Le refus Google mène à « Mot de passe oublié », avec une explication neutre ;
 *      le compte n'est ni confirmé ni modifié, et aucun second compte n'est créé.
 *   2. Après la réinitialisation, l'adresse est confirmée, l'ancien mot de passe ne
 *      sert plus, et Google ouvre le compte (direction le formulaire structure).
 *
 * Vrai pare-feu, vraie base de test, pas de vrai appel à Google : le registre des
 * clients OAuth ('knpu.oauth2.registry', service public) est remplacé dans le
 * conteneur par un bouchon qui répond comme Google. $client->disableReboot() garde le
 * même conteneur pour toutes les requêtes du test : sans lui, le noyau redémarre
 * entre deux requêtes et le bouchon disparaît. (Les services sont tout de même remis
 * à zéro entre deux requêtes : le journal des emails ne garde que la dernière, et
 * l'EntityManager est vidé, d'où les comptes relus par leur identifiant.)
 */
class GoogleUnconfirmedAccountTest extends AbstractE2ETestCase
{
    /** Adresse du compte, telle que tapée à l'inscription (avec des majuscules). */
    private const string REGISTERED_EMAIL = 'Lakou.Collectif@gmail.com';

    /** Adresse donnée par Google, en minuscules. */
    private const string GOOGLE_EMAIL = 'lakou.collectif@gmail.com';

    /** Mot de passe choisi à la création du compte. */
    private const string CREATION_PASSWORD = 'Createur12!';

    /** Adresse de la (fausse) page de connexion de Google. */
    private const string GOOGLE_AUTH_URL = 'https://accounts.google.com/o/oauth2/v2/auth';

    protected function setUp(): void
    {
        parent::setUp();

        // Base propre : chaque test crée son compte.
        $this->purgeDatabase();
    }

    // ─── Test 1 : refus Google → « Mot de passe oublié » ─────────────────────

    public function testGoogleSurCompteNonConfirme_MeneAuMotDePasseOublie(): void
    {
        $account    = $this->createUnconfirmedStructureSignup();
        $accountId  = $account->getId();
        $storedHash = $account->getPassword();

        $this->useGoogleReturning(self::GOOGLE_EMAIL);

        // Bouton Google de la page d'inscription, choix « Structure » (ADR-0046, D2).
        $this->client->request('GET', '/connect/google?profil=organisation');
        $this->assertResponseRedirects(self::GOOGLE_AUTH_URL);

        // Retour de Google : le compte existant est retrouvé, puis refusé (non confirmé).
        $this->client->request('GET', '/connect/google/callback?code=code-factice&state=etat-factice');
        // Avant : retour vers /login, avec seulement « La connexion via Google a échoué ».
        $this->assertResponseRedirects('/mot-de-passe-oublie');

        $this->client->followRedirect();
        $this->assertResponseIsSuccessful();
        // Explication neutre (ni « tu » ni « vous »), et le formulaire, champ vide.
        $this->assertSelectorTextContains('.auth-flash-info', 'Un compte existe déjà avec cette adresse email, mais elle n\'est pas encore confirmée.');
        $this->assertSelectorTextContains('.auth-flash-info', 'demander ci-dessous un nouveau mot de passe');
        $this->assertSelectorNotExists('.auth-flash-error');
        $this->assertSelectorExists('form[action="/mot-de-passe-oublie"] input[name="email"]');
        $page = (string) $this->client->getResponse()->getContent();
        $this->assertStringNotContainsStringIgnoringCase(
            self::GOOGLE_EMAIL,
            $page,
            'La page reste la page publique habituelle : rien du compte n\'y figure.',
        );

        // Le compte n'a pas bougé : toujours non confirmé, même mot de passe, même
        // choix « Structure ». Et Google n'a pas créé de second compte.
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $accountId);
        $this->assertInstanceOf(User::class, $reloaded);
        $this->assertFalse($reloaded->isVerified(), 'Google ne doit pas confirmer un compte créé par le formulaire.');
        $this->assertSame($storedHash, $reloaded->getPassword());
        $this->assertNotNull($reloaded->getStructureRequestedAt());
        $this->assertSame(1, $this->countAccountsIgnoringCase(self::GOOGLE_EMAIL), 'Aucun second compte ne doit être créé.');
    }

    // ─── Test 2 : la réinitialisation confirme l'adresse ─────────────────────

    public function testApresLaReinitialisation_LAdresseEstConfirmee_EtGoogleOuvreLeCompte(): void
    {
        $accountId = $this->createUnconfirmedStructureSignup()->getId();

        // Le même conteneur sert à tout le test, jusqu'au retour de Google à la fin.
        $this->useGoogleReturning(self::GOOGLE_EMAIL);

        // « Mot de passe oublié », avec l'adresse donnée par Google.
        $this->client->request('GET', '/mot-de-passe-oublie');
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');
        $this->client->request('POST', '/mot-de-passe-oublie', [
            'email'       => self::GOOGLE_EMAIL,
            '_csrf_token' => $csrfToken,
        ]);
        $this->assertResponseIsSuccessful();

        // Un compte pas encore confirmé reçoit bien le lien, à son adresse enregistrée.
        $this->assertEmailCount(1);
        $resetEmail = $this->getMailerMessage();
        $this->assertInstanceOf(TemplatedEmail::class, $resetEmail);
        $this->assertSame(self::REGISTERED_EMAIL, $resetEmail->getTo()[0]->getAddress());
        $resetPath = $this->resetPathFrom($resetEmail);

        // Nouveau mot de passe, choisi depuis le lien reçu.
        $this->client->request('GET', $resetPath);
        $this->assertResponseIsSuccessful();
        $csrfToken = $this->getCsrfTokenFromHtml('input[name="_csrf_token"]');
        $this->client->request('POST', $resetPath, [
            'password'         => 'NouveauMotDePasse12!',
            'confirm_password' => 'NouveauMotDePasse12!',
            '_csrf_token'      => $csrfToken,
        ]);
        $this->assertResponseRedirects('/login');

        // Adresse confirmée, et le mot de passe choisi à la création ne sert plus.
        $this->em->clear();
        $reloaded = $this->em->find(User::class, $accountId);
        $this->assertInstanceOf(User::class, $reloaded);
        $this->assertTrue($reloaded->isVerified(), 'Le lien de réinitialisation prouve l\'accès à la boîte.');
        $hasher = static::getContainer()->get(UserPasswordHasherInterface::class);
        $this->assertInstanceOf(UserPasswordHasherInterface::class, $hasher);
        $this->assertFalse($hasher->isPasswordValid($reloaded, self::CREATION_PASSWORD));
        $this->assertTrue($hasher->isPasswordValid($reloaded, 'NouveauMotDePasse12!'));

        // Google ouvre maintenant le compte. Inscription « Structure », demande pas
        // encore envoyée : direction le formulaire structure (PostLoginRedirectResolver).
        $this->client->request('GET', '/connect/google/callback?code=code-factice&state=etat-factice');
        $this->assertResponseRedirects('/structure/register');
        $this->assertSame(1, $this->countAccountsIgnoringCase(self::GOOGLE_EMAIL));
    }

    // ─── Outils ──────────────────────────────────────────────────────────────

    /**
     * Inscription « Structure » par le formulaire, jamais confirmée : aucun rôle,
     * marqueur de demande posé (AuthService::applySignupProfile()), adresse avec des
     * majuscules, mot de passe choisi à la création.
     */
    private function createUnconfirmedStructureSignup(): User
    {
        $account = $this->createTestUser(
            email:    self::REGISTERED_EMAIL,
            password: self::CREATION_PASSWORD,
            roles:    [],
            verified: false,
        );
        $account->setStructureRequestedAt(new \DateTimeImmutable());
        $this->em->flush();

        return $account;
    }

    /**
     * Remplace le client Google par un bouchon :
     *   - /connect/google : « redirection vers Google » (fausse adresse) ;
     *   - /connect/google/callback : un jeton d'accès, puis le profil Google avec
     *     l'adresse $googleEmail.
     *
     * Le jeton change à chaque lancement : la limite de connexions (login_throttling,
     * 5 échecs en 15 minutes) compte les échecs par identifiant, et l'identifiant
     * d'une connexion Google est ce jeton. Avec un jeton fixe, relancer le test
     * plusieurs fois de suite finirait par être bloqué.
     */
    private function useGoogleReturning(string $googleEmail): void
    {
        $googleClient = $this->createStub(OAuth2ClientInterface::class);
        $googleClient->method('redirect')->willReturn(new RedirectResponse(self::GOOGLE_AUTH_URL));
        $googleClient->method('getAccessToken')->willReturn(
            new AccessToken(['access_token' => 'jeton-factice-' . bin2hex(random_bytes(8))]),
        );
        $googleClient->method('fetchUserFromToken')->willReturn(new GoogleUser([
            'sub'   => '123456789',
            'email' => $googleEmail,
        ]));

        $clientRegistry = $this->createStub(ClientRegistry::class);
        $clientRegistry->method('getClient')->willReturn($googleClient);

        // Avant la première requête : GoogleController et GoogleAuthenticator sont
        // construits à la demande, avec ce bouchon.
        $this->client->disableReboot();
        static::getContainer()->set('knpu.oauth2.registry', $clientRegistry);
    }

    /**
     * Chemin du lien de réinitialisation, lu dans la version texte de l'email
     * (emails/password_reset.txt.twig). Symfony vide le contexte du gabarit une fois
     * l'email rendu : on ne peut pas y lire resetUrl.
     */
    private function resetPathFrom(TemplatedEmail $email): string
    {
        $textBody = $email->getTextBody();
        $this->assertIsString($textBody, 'L\'email de réinitialisation doit avoir une version texte.');
        $this->assertSame(
            1,
            preg_match('#https?://[^/\s]+(/reinitialiser-mot-de-passe/[0-9a-f]+)#', $textBody, $matches),
            'La version texte de l\'email doit contenir le lien de réinitialisation.',
        );

        return $matches[1];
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
