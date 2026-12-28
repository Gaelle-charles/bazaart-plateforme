<?php

declare(strict_types=1);

namespace App\Service;

use App\DTO\RegisterDTO;
use App\Entity\User;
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
     * Note : l'envoi de l'email de confirmation est volontairement fait dans le
     * contrôleur (AuthController::register) et non ici. Raison : le service email
     * a besoin de l'URL signée, qui dépend du routeur Symfony — injecter le routeur
     * ici coplerait trop ce service. La séparation des responsabilités est maintenue.
     */
    public function register(RegisterDTO $dto): ?User
    {
        $user = $this->buildNewUser($dto);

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
     *      « user seul » (même règle que AdminController::toggleAdmin()).
     *
     *   2. Compte confirmé d'office (isVerified = true), décision de Gaëlle du
     *      21/12/2026. Pourquoi ne pas envoyer l'e-mail de confirmation ?
     *      - c'est l'admin qui saisit l'adresse et qui transmet le mot de passe à la
     *        personne : l'équipe se porte garante de l'adresse ;
     *      - le lien de confirmation n'est valable qu'une heure, et la page qui en
     *        renvoie un nouveau a besoin de la session d'inscription (que cette
     *        personne n'a jamais eue) : passé ce délai, elle serait bloquée ;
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
        $user = $this->buildNewUser($dto);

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
     */
    private function buildNewUser(RegisterDTO $dto): ?User
    {
        // Vérifie si l'email est déjà pris, SANS tenir compte des majuscules
        // (ADR-0044) : « alice@exemple.fr » est refusée si « Alice@Exemple.fr » a
        // déjà un compte. Sinon la même boîte mail aurait deux comptes, et la
        // connexion n'en retrouverait qu'un.
        // L'adresse est ensuite enregistrée telle qu'elle a été tapée (pas de
        // mise en minuscules) : ce sont les recherches qui ignorent la casse.
        if ($this->userRepository->findOneByEmailIgnoringCase($dto->email) !== null) {
            return null;
        }

        $user = new User();
        $user->setEmail($dto->email);
        // ADR-0029 (Option A) : tout nouvel inscrit reçoit ROLE_ARTIST dès la création
        // du compte, et plus seulement après complétion du profil. Objectif : ne plus
        // avoir de comptes "ROLE_USER seul" (statut intermédiaire ambigu côté admin) ;
        // chaque compte est artiste par défaut. Les structures reçoivent ROLE_STRUCTURE
        // en plus, via la validation admin (StructureService).
        // NB : on ne stocke QUE le rôle supplémentaire ; User::getRoles() ajoute
        // automatiquement ROLE_USER, et la hiérarchie (ROLE_ARTIST: [ROLE_USER]) l'implique.
        $user->setRoles(['ROLE_ARTIST']);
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
     * Vérifie les identifiants et retourne l'utilisateur ou null.
     */
    public function authenticate(string $email, string $password): ?User
    {
        // Même recherche que la connexion par formulaire : sans tenir compte des
        // majuscules de l'adresse (ADR-0044).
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
