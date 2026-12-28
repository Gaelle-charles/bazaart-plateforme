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
        // Vérifie si l'email est déjà pris
        if ($this->userRepository->findOneBy(['email' => $dto->email]) !== null) {
            return null;
        }

        $user = new User();
        $user->setEmail($dto->email);
        // Rôles selon le choix « Artiste » (ROLE_ARTIST, ADR-0029) ou « Structure »
        // (aucun rôle et marqueur de demande, ADR-0044). Même règle pour un compte
        // créé par Google (GoogleAuthenticator), d'où une méthode publique.
        $this->applySignupProfile($user, $dto->profileType);
        $user->setPassword(
            $this->passwordHasher->hashPassword($user, $dto->password)
        );

        // Enregistre le prénom et le nom saisis à l'inscription.
        // Ces champs sont obligatoires dans RegisterDTO (fromArray() retourne null si absents),
        // donc ici ils sont toujours des chaînes non vides.
        $user->setFirstName($dto->firstName);
        $user->setLastName($dto->lastName);

        // isVerified reste à false (valeur par défaut dans User::$isVerified).
        // Le compte ne sera pleinement actif qu'après confirmation de l'email.
        // Le contrôleur appelant enverra l'email de confirmation après ce persist.
        $this->em->persist($user);
        $this->em->flush();

        return $user;
    }

    /**
     * Applique le choix fait à l'inscription (ADR-0044, D1 et D2) :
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
            // artiste (Mon atelier, matching), ADR-0044 D3.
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
        $user = $this->userRepository->findOneBy(['email' => $email]);

        if ($user === null) {
            return null;
        }

        if (!$this->passwordHasher->isPasswordValid($user, $password)) {
            return null;
        }

        return $user;
    }
}
