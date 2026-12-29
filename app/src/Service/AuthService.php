<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\RegisterDTO;
use App\Entity\User;
use App\Enum\SignupProfileType;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

class AuthService
{
    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserRepository $userRepository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {}

    /**
     * Inscrit un nouvel utilisateur.
     * Retourne l'entité créée ou null si l'email est déjà utilisé.
     *
     * Le compte est créé avec isVerified = false (valeur par défaut de l'entité User).
     * L'utilisateur devra cliquer sur le lien de confirmation envoyé par email
     * avant de pouvoir se connecter.
     *
     * Les rôles dépendent du choix fait sur la page d'inscription ($dto->profileType,
     * « Artiste » par défaut ou « Structure ») : voir applySignupProfile().
     *
     * Note : l'envoi de l'email de confirmation est volontairement fait dans le
     * contrôleur (AuthController::register) et non ici. Raison : le service email
     * a besoin de l'URL signée, qui dépend du routeur Symfony — injecter le routeur
     * ici coplerait trop ce service. La séparation des responsabilités est maintenue.
     */
    public function register(RegisterDTO $dto): ?User
    {
        $user = $this->buildNewUser($dto, $dto->profileType);

        // null = l'email est déjà pris (voir buildNewUser()).
        if ($user === null) {
            return null;
        }

        // isVerified reste à false (valeur par défaut dans User::$isVerified).
        // Le compte ne sera pleinement actif qu'après confirmation de l'email.
        // Le contrôleur appelant enverra l'email de confirmation après ce persist.
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Crée un compte depuis l'administration (page admin « Utilisateurs »).
     * Retourne l'entité créée ou null si l'email est déjà utilisé.
     *
     * Différences avec register() (inscription publique) :
     *
     *   1. Rôles (ADR-0029) : le compte est artiste comme tout nouveau compte
     *      (ROLE_ARTIST, posé par buildNewUser()). Si l'admin a coché « Donner le
     *      rôle administrateur », il reçoit ROLE_ADMIN EN PLUS : on garde ROLE_ARTIST
     *      pour qu'un admin rétrogradé plus tard redevienne artiste et jamais
     *      « user seul » (même règle que StructureService::demoteAdmin(), appelée
     *      par AdminController::toggleAdmin()).
     *      Toujours « Artiste » (ADR-0046) : le formulaire admin ne propose pas le
     *      choix « Structure », et un champ profile_type ajouté à la requête est
     *      ignoré. Un compte structure passe par sa demande et la décision de
     *      l'équipe (ROLE_STRUCTURE posé par StructureService à la validation).
     *
     *   2. Compte confirmé d'office (isVerified = true), décision de Gaëlle du
     *      21/12/2026. Pourquoi ne pas envoyer l'e-mail de confirmation ?
     *      - c'est l'admin qui saisit l'adresse et qui transmet le mot de passe à la
     *        personne : l'équipe se porte garante de l'adresse ;
     *      - le lien de confirmation n'est valable que 24 heures (ADR-0043) : passé ce
     *        délai, la personne devrait en demander un nouveau elle-même (depuis la
     *        page de connexion ou /verifier-email/confirmation), pour un compte
     *        qu'elle n'a pas créé ;
     *      - le texte de l'e-mail (« Tu n'as pas créé de compte ? Ignore cet email »)
     *        l'inviterait à l'ignorer, puisqu'elle n'a pas créé le compte elle-même.
     *      Contrepartie : une faute de frappe dans l'adresse ne sera pas détectée.
     *
     * Tout est enregistré en UN SEUL flush : soit le compte existe avec ses bons
     * rôles, soit il n'existe pas (pas de compte à moitié créé).
     *
     * @param bool $grantAdminRole true si la case « Donner le rôle administrateur »
     *                             est cochée dans le formulaire
     */
    public function createByAdmin(RegisterDTO $dto, bool $grantAdminRole): ?User
    {
        // Compte artiste d'office, quel que soit $dto->profileType (voir point 1).
        $user = $this->buildNewUser($dto, SignupProfileType::Artist);

        // null = l'email est déjà pris (voir buildNewUser()).
        if ($user === null) {
            return null;
        }

        if ($grantAdminRole) {
            // On stocke les deux rôles explicitement (ROLE_USER est ajouté
            // automatiquement par User::getRoles(), inutile de l'écrire).
            $user->setRoles(['ROLE_ARTIST', 'ROLE_ADMIN']);
        }

        // Compte confirmé d'office : la personne peut se connecter tout de suite
        // (UserChecker::checkPreAuth() bloque uniquement les comptes non confirmés).
        $user->setIsVerified(true);

        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Prépare un nouvel utilisateur à partir du DTO, SANS l'enregistrer en base.
     * Retourne null si l'email est déjà utilisé.
     *
     * Partie commune à register() et createByAdmin() : chacune ajoute ensuite ce
     * qui lui est propre, puis enregistre (persist + flush).
     *
     * @param SignupProfileType $profileType choix « Artiste » ou « Structure » qui fixe
     *                                       les rôles (applySignupProfile()) : celui de
     *                                       la page d'inscription pour register(),
     *                                       toujours « Artiste » pour createByAdmin()
     */
    private function buildNewUser(RegisterDTO $dto, SignupProfileType $profileType): ?User
    {
        // Vérifie si l'email est déjà pris, sans tenir compte des majuscules
        // (ADR-0045) : « Alice@Exemple.fr » est refusée si « alice@exemple.fr »
        // existe déjà. Avant, la comparaison exacte laissait créer un second
        // compte pour la même boîte mail.
        if ($this->userRepository->findOneByEmailIgnoringCase($dto->email) !== null) {
            return null;
        }

        $user = new User();
        $user->setEmail($dto->email);
        // Rôles selon le choix « Artiste » (ROLE_ARTIST, ADR-0029) ou « Structure »
        // (aucun rôle et marqueur de demande, ADR-0046). Même règle pour un compte
        // créé par Google (GoogleAuthenticator), d'où une méthode publique.
        $this->applySignupProfile($user, $profileType);
        $user->setPassword(
            $this->passwordHasher->hashPassword($user, $dto->password)
        );

        // Enregistre le prénom et le nom saisis dans le formulaire.
        // Ces champs sont obligatoires dans RegisterDTO (fromArray() retourne null si absents),
        // donc ici ils sont toujours des chaînes non vides.
        $user->setFirstName($dto->firstName);
        $user->setLastName($dto->lastName);

        return $user;
    }

    /**
     * Applique le choix fait à l'inscription (ADR-0046, D1 et D2) :
     *   - « Artiste »   → ROLE_ARTIST (ADR-0029, inchangé) ;
     *   - « Structure » (valeur technique 'organisation', SignupProfileType::Organisation)
     *                   → aucun rôle supplémentaire, et la date du choix est
     *                     enregistrée (User::$structureRequestedAt). La personne est
     *                     ensuite guidée vers /structure/register. ROLE_STRUCTURE ne
     *                     sera ajouté qu'à la validation par l'équipe (StructureService).
     *
     * Appelée par register() (formulaire /register) et par GoogleAuthenticator pour un
     * compte créé par Google. Réservée à un compte NOUVEAU : elle remplace les rôles
     * stockés, elle ne les complète pas.
     *
     * On ne stocke jamais ROLE_USER : User::getRoles() l'ajoute toujours, et la
     * hiérarchie (ROLE_ARTIST: [ROLE_USER]) l'implique.
     * Ne fait pas de flush : l'appelant persiste le compte qu'il vient de créer.
     */
    public function applySignupProfile(User $user, SignupProfileType $profileType): void
    {
        if ($profileType === SignupProfileType::Organisation) {
            // Pas de ROLE_ARTIST : une demande de compte structure n'a pas les outils
            // artiste (Mon atelier, matching), ADR-0046 D3.
            $user->setRoles([]);
            $user->setStructureRequestedAt(new \DateTimeImmutable());

            return;
        }

        // ADR-0029 (Option A) : tout nouvel inscrit « Artiste » reçoit ROLE_ARTIST dès la
        // création du compte, et plus seulement après complétion du profil. Objectif :
        // ne plus avoir de comptes « ROLE_USER seul » (statut ambigu côté admin).
        $user->setRoles(['ROLE_ARTIST']);
    }

    /**
     * Vérifie les identifiants et retourne l'utilisateur ou null.
     */
    public function authenticate(string $email, string $password): ?User
    {
        // Insensible aux majuscules, comme la connexion par formulaire (ADR-0045)
        $user = $this->userRepository->findOneByEmailIgnoringCase($email);

        if ($user === null) {
            return null;
        }

        if (!$this->passwordHasher->isPasswordValid($user, $password)) {
            return null;
        }

        return $user;
    }
}
