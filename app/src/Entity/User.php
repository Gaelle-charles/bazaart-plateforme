<?php

declare(strict_types=1);

namespace App\Entity;

use App\Repository\UserRepository;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;

#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
// Index sur le hash du token de réinitialisation : la recherche par token
// (findByResetTokenHash) s'exécute à chaque clic sur un lien de reset. Déclaré ici
// pour que doctrine:schema:validate reste cohérent avec la migration qui le crée.
#[ORM\Index(name: 'idx_users_reset_token_hash', columns: ['reset_token_hash'])]
#[ORM\HasLifecycleCallbacks]
class User implements UserInterface, PasswordAuthenticatedUserInterface
{
    /**
     * Nom qui remplace celui d'un compte supprimé, partout où il apparaissait :
     * nom public (getPublicName()), nom d'affichage du profil artiste et nom du
     * profil de structure (AccountErasureService).
     */
    public const DELETED_ACCOUNT_NAME = 'Compte supprimé';

    /**
     * Domaine des adresses qui remplacent l'e-mail d'un compte supprimé
     * (« anonymise_{id}@bazaart-deleted.fr », RgpdService::anonymizeUser()).
     * Aucun e-mail n'est envoyé vers ce domaine (DeletedAccountMailGuard).
     */
    public const DELETED_ACCOUNT_EMAIL_DOMAIN = 'bazaart-deleted.fr';

    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column(type: 'integer')]
    private ?int $id = null;

    #[ORM\Column(type: 'string', length: 180, unique: true, nullable: false)]
    private string $email;

    #[ORM\Column(type: 'string', nullable: false)]
    private string $password;

    /**
     * Rôles STOCKÉS en base (colonne JSON users.roles), sans la hiérarchie de
     * security.yaml. ROLE_USER n'a pas besoin d'y figurer : getRoles() l'ajoute.
     *
     * Toujours une LISTE JSON (["ROLE_A","ROLE_B"]) grâce à setRoles() : les requêtes
     * SQL sur les rôles (opérateur @> de PostgreSQL) ne savent pas lire un objet JSON.
     *
     * @var list<string> rôles stockés (ROLE_USER est ajouté par getRoles())
     */
    #[ORM\Column(type: 'json', nullable: false)]
    private array $roles = [];

    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $createdAt = null;

    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $isVerified = false;

    /**
     * Date d'anonymisation RGPD de ce compte.
     *
     * Null → compte actif normal.
     * Non null → compte anonymisé (email remplacé, mot de passe invalidé).
     *
     * On préfère l'anonymisation à la suppression pour :
     *   1. Préserver l'intégrité référentielle (les posts/ressources restent en BDD)
     *   2. Conserver une trace minimale (date de suppression) pour les obligations légales
     *
     * Après anonymisation :
     *   - email → anonymise_{id}@bazaart-deleted.fr
     *   - password → hash aléatoire inutilisable
     *   - roles → ["ROLE_USER"]
     *   - isVerified → false
     *   - anonymizedAt → datetime de l'opération
     *
     * Convention Doctrine : nullable: true (null = non anonymisé, état par défaut)
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $anonymizedAt = null;

    /**
     * Date de la dernière connexion : formulaire, Google ou « se souvenir de moi ».
     *
     * Mise à jour par RecordLastLoginListener. Sert à repérer les comptes
     * inactifs depuis 3 ans (InactiveAccountService, ADR-0042).
     *
     * Null → la personne ne s'est pas connectée depuis l'ajout de ce champ : on
     * compte alors depuis l'inscription (UserRepository::findInactiveNotWarned()).
     * Pour les comptes qui existaient avant, la migration a mis la date de mise
     * en ligne.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $lastLoginAt = null;

    /**
     * Date de l'e-mail qui prévient que le compte, inactif depuis 3 ans, va être
     * supprimé (InactiveAccountService, ADR-0042).
     *
     * Null → pas d'effacement prévu. Se reconnecter remet ce champ à null
     * (RecordLastLoginListener) ; sans reconnexion, le compte est supprimé
     * 30 jours après cette date.
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $inactivityWarningSentAt = null;

    /**
     * Date de fin de l'essai gratuit d'un mois (ADR-0028).
     *
     * Initialisée à createdAt + 1 mois dans le cycle de vie PrePersist.
     * Pendant que maintenant < trialEndsAt, l'utilisateur a accès à tout le premium
     * exactement comme s'il était abonné — sans aucune action de sa part.
     *
     * Passé cette date (ou si null pour les anciens comptes non backfillés),
     * l'accès bascule vers le mode gratuit (3 matchings/jour).
     *
     * Null → compte créé avant l'introduction de l'essai ET non backfillé.
     *         Un backfill SQL est prévu en production au moment du déploiement
     *         (cf. ADR-0028 §Conséquences) : UPDATE users SET trial_ends_at = NOW() + INTERVAL '1 month'
     *         WHERE trial_ends_at IS NULL. Cette migration ne fait que le schéma.
     *
     * Convention Doctrine : nullable: true (les anciens comptes n'ont pas de trialEndsAt
     * tant que le backfill n'est pas fait ; côté PHP on traite null comme "essai absent/expiré").
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $trialEndsAt = null;

    /**
     * Hash SHA-256 du token de réinitialisation de mot de passe.
     *
     * SÉCURITÉ : on ne stocke JAMAIS le token en clair en BDD.
     * Le token en clair est envoyé par email, son hash SHA-256 est stocké ici.
     * Ainsi, même si la BDD est compromise, les tokens ne peuvent pas être utilisés
     * directement (il faudrait connaître la valeur originale pour la retrouver).
     *
     * Cycle de vie :
     *   - null   : pas de demande de réinitialisation en cours
     *   - string : hash actif jusqu'à resetTokenExpiresAt
     *
     * Taille : SHA-256 produit 64 caractères hexadécimaux (bin2hex sur 32 bytes → 64 chars,
     * puis hash('sha256', ...) → 64 chars hexa). VARCHAR(64) est donc suffisant.
     *
     * Index sur cette colonne pour que la recherche par token soit rapide
     * (cf. UserRepository::findByResetTokenHash()).
     */
    #[ORM\Column(type: 'string', length: 64, nullable: true)]
    private ?string $resetTokenHash = null;
    // Note : l'index idx_users_reset_token_hash est créé dans la migration
    // Version20260611000000 via CREATE INDEX — Doctrine ne supporte pas #[ORM\Index]
    // sur les propriétés (uniquement via #[ORM\Table(indexes: [...])] sur la classe).
    // L'index est donc géré manuellement dans la migration pour éviter toute confusion.

    /**
     * Date d'expiration du token de réinitialisation de mot de passe.
     *
     * Durée de validité : 1 heure après la demande (définie dans PasswordResetService).
     *
     * Null → pas de token actif (jamais demandé ou déjà utilisé/expiré).
     * Non null → le token est valide jusqu'à cette date.
     *
     * Convention : on utilise DateTimeInterface (pas DateTimeImmutable) pour
     * cohérence avec les autres champs datetime de cette entité (createdAt, anonymizedAt).
     */
    #[ORM\Column(type: 'datetime', nullable: true)]
    private ?\DateTimeInterface $resetTokenExpiresAt = null;

    // ─── Identité de l'utilisateur ───────────────────────────────────────────
    //
    // firstName et lastName sont nullable en BDD pour deux raisons :
    //   1. Les 22 comptes existants n'ont pas ces données (pas de migration destructive).
    //   2. Les futures inscriptions les auront toujours (champs required dans le formulaire
    //      ET dans RegisterDTO::fromArray()).
    //
    // Convention Doctrine : VARCHAR(100) NULL → choisi car les noms complets peuvent
    // dépasser 50 caractères (ex : noms composés africains ou hispanophones).

    /**
     * Prénom de l'utilisateur, saisi à l'inscription.
     *
     * Nullable en BDD pour la rétrocompatibilité avec les comptes existants.
     * Pour les nouvelles inscriptions, ce champ est toujours renseigné
     * (le formulaire et RegisterDTO exigent une valeur non vide).
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $firstName = null;

    /**
     * Nom de famille de l'utilisateur, saisi à l'inscription.
     *
     * Même politique que firstName : nullable en BDD, obligatoire à l'inscription.
     */
    #[ORM\Column(type: 'string', length: 100, nullable: true)]
    private ?string $lastName = null;

    // ─── Champs onboarding (Lot 2) ───────────────────────────────────────────

    /**
     * Indique si l'utilisateur a complété son parcours d'onboarding.
     *
     * false → l'utilisateur sera redirigé vers /onboarding à chaque requête
     *         (via OnboardingGatingListener).
     * true  → accès libre à l'application.
     *
     * Les comptes existants (avant ce champ) sont mis à true via la migration SQL
     * UPDATE pour ne pas les bloquer. Seuls les NOUVEAUX comptes partent à false.
     *
     * Convention Doctrine : NOT NULL, default false (les nouveaux comptes démarrent
     * avec onboarding non complété).
     */
    #[ORM\Column(type: 'boolean', options: ['default' => false])]
    private bool $onboardingCompleted = false;

    /**
     * Liste des objectifs de l'artiste sur la plateforme.
     *
     * Stocké en JSON : tableau de valeurs correspondant aux cases de ArtistLookingFor.
     * Exemple : ["formations", "ressources_appels"]
     *
     * nullable: true → non renseigné avant l'onboarding (et pour les comptes admin/structure).
     *
     * @var array<string>|null
     */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $lookingFor = null;

    /**
     * Texte libre "autre chose que je recherche" (case AUTRE cochée à l'étape 3).
     *
     * Non null uniquement si ArtistLookingFor::AUTRE est dans $lookingFor.
     * Stocké tel quel, sans formatage (l'utilisateur s'exprime librement).
     */
    #[ORM\Column(type: 'string', length: 255, nullable: true)]
    private ?string $lookingForOther = null;

    /**
     * « Mon atelier » (ADR-0040 §1) : date à laquelle l'artiste a terminé ou passé
     * la visite guidée de 3 écrans. Null = la visite s'affiche à la prochaine
     * ouverture de l'atelier.
     *
     * Stocké en base plutôt que dans le navigateur : la visite ne doit pas
     * réapparaître quand l'artiste passe de son téléphone à son ordinateur.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $atelierTourSeenAt = null;

    /**
     * « Mon atelier » : date à laquelle l'artiste a masqué la checklist
     * « Bien démarrer » de la vue d'ensemble. Null = la checklist reste visible
     * tant qu'elle n'est pas terminée.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $atelierChecklistHiddenAt = null;

    /**
     * Date à laquelle la personne a choisi « Structure » à l'inscription (valeur
     * technique 'organisation', SignupProfileType::Organisation ; ADR-0046, D1).
     *
     * Tant que ce champ est renseigné et qu'aucune demande n'a été envoyée, la personne
     * est renvoyée vers /structure/register après la confirmation de son email et à
     * chaque connexion. Il est stocké en base, et pas en session, pour qu'un lien de
     * confirmation ouvert dans un autre navigateur mène quand même au bon formulaire.
     *
     * Remis à null à la validation de la structure (StructureService::activateStructure)
     * et par « Je suis finalement artiste » (StructureService::revertToArtist).
     *
     * Colonne users.structure_requested_at, créée par Version20261218100000.
     */
    #[ORM\Column(type: 'datetime_immutable', nullable: true)]
    private ?\DateTimeImmutable $structureRequestedAt = null;

    /**
     * Relation inverse vers ArtistProfile.
     * mappedBy = 'user' fait référence à la propriété $user dans ArtistProfile.
     * Ici orphanRemoval = true : si on retire le profil de l'utilisateur, il est supprimé en BDD.
     */
    #[ORM\OneToOne(mappedBy: 'user', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private ?ArtistProfile $artistProfile = null;

    #[ORM\PrePersist]
    public function initCreatedAt(): void
    {
        // Initialise la date de création au moment où l'entité est d'abord persistée.
        // \DateTime (mutable) est utilisé pour cohérence avec les autres champs datetime de cette entité.
        $this->createdAt = new \DateTime();

        // ADR-0028 : tout nouveau compte bénéficie d'1 mois d'essai gratuit dès l'inscription.
        // On clone createdAt pour ne PAS le muter (DateTime est mutable en PHP —
        // un simple ->modify('+1 month') sur $this->createdAt aurait décalé la date d'inscription).
        // Résultat : trialEndsAt = date d'inscription + exactement 1 mois calendaire.
        $this->trialEndsAt = (clone $this->createdAt)->modify('+1 month');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    public function getUserIdentifier(): string
    {
        return $this->email;
    }

    /**
     * Rôles du compte pour Symfony : les rôles stockés, plus ROLE_USER.
     *
     * ⚠️ Ni la hiérarchie de security.yaml (ROLE_ADMIN hérite de ROLE_ARTIST,
     * ROLE_STRUCTURE et ROLE_MODERATOR), ni une décision d'accès : pour savoir si un
     * compte a droit à quelque chose, passer par isGranted() (voters). Pour MODIFIER
     * des rôles, partir de getStoredRoles(), qui ne contient pas le ROLE_USER ajouté ici.
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        // Garantit que chaque utilisateur a au moins ROLE_USER
        $roles[] = 'ROLE_USER';

        // array_values() : array_unique() garde les clés d'origine. On renvoie une
        // liste propre (0, 1, 2…), même si la base contient encore un ancien objet JSON
        // ({"0":"ROLE_ARTIST","2":"ROLE_ADMIN"}) que la migration ADR-0046 n'a pas vu.
        return array_values(array_unique($roles));
    }

    /**
     * @param array<int|string, string> $roles rôles à STOCKER (ROLE_USER est ajouté par getRoles())
     */
    public function setRoles(array $roles): static
    {
        // array_values() : on stocke toujours une LISTE JSON (["ROLE_A","ROLE_B"]).
        // Un tableau aux clés trouées (après array_filter ou array_unique) partirait
        // en base comme un OBJET JSON ({"0":"ROLE_A","2":"ROLE_B"}), que les requêtes
        // SQL sur les rôles (opérateur @> de PostgreSQL) ne savent pas lire.
        // Cas réels corrigés ainsi sans toucher aux appelants :
        // la promotion admin (aujourd'hui StructureService::promoteAdmin()) et
        // PromoteAdminCommand.
        $this->roles = array_values(array_unique($roles));

        return $this;
    }

    public function getPassword(): string
    {
        return $this->password;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getCreatedAt(): ?\DateTimeInterface
    {
        return $this->createdAt;
    }

    public function isVerified(): bool
    {
        return $this->isVerified;
    }

    public function setIsVerified(bool $isVerified): static
    {
        $this->isVerified = $isVerified;

        return $this;
    }

    public function eraseCredentials(): void
    {
        // Si tu stockes des données sensibles temporaires, efface-les ici
    }

    /**
     * Retourne la date d'anonymisation RGPD, ou null si le compte est actif.
     */
    public function getAnonymizedAt(): ?\DateTimeInterface
    {
        return $this->anonymizedAt;
    }

    /**
     * Définit la date d'anonymisation RGPD.
     * Appelé uniquement par RgpdService::anonymizeUser().
     */
    public function setAnonymizedAt(?\DateTimeInterface $anonymizedAt): static
    {
        $this->anonymizedAt = $anonymizedAt;

        return $this;
    }

    /**
     * Raccourci : indique si ce compte a été anonymisé.
     * Utilisé dans les templates Twig et les voters pour bloquer l'accès
     * aux comptes supprimés qui auraient des sessions résiduelles.
     */
    public function isAnonymized(): bool
    {
        return $this->anonymizedAt !== null;
    }

    public function getLastLoginAt(): ?\DateTimeInterface
    {
        return $this->lastLoginAt;
    }

    public function setLastLoginAt(?\DateTimeInterface $lastLoginAt): static
    {
        $this->lastLoginAt = $lastLoginAt;

        return $this;
    }

    public function getInactivityWarningSentAt(): ?\DateTimeInterface
    {
        return $this->inactivityWarningSentAt;
    }

    public function setInactivityWarningSentAt(?\DateTimeInterface $inactivityWarningSentAt): static
    {
        $this->inactivityWarningSentAt = $inactivityWarningSentAt;

        return $this;
    }

    public function getArtistProfile(): ?ArtistProfile
    {
        return $this->artistProfile;
    }

    public function setArtistProfile(?ArtistProfile $artistProfile): static
    {
        // Synchronise le côté propriétaire de la relation (ArtistProfile.$user).
        // IMPORTANT : on appelle directement setUser() SANS lire getUser() d'abord.
        // Sur un ArtistProfile fraîchement créé (new ArtistProfile()), la propriété
        // typée non-nullable $user n'est pas encore initialisée -> getUser() lèverait
        // "Typed property ArtistProfile::$user must not be accessed before initialization".
        // setUser() est idempotent et ne rappelle pas setArtistProfile() -> pas de récursion.
        if ($artistProfile !== null) {
            $artistProfile->setUser($this);
        }
        $this->artistProfile = $artistProfile;
        return $this;
    }

    /**
     * Relation inverse vers OrganizationProfile.
     * Un même utilisateur peut avoir un profil artiste ET un profil organisation en base :
     * un artiste devenu structure garde son ancien profil artiste, mais perd ROLE_ARTIST
     * (règle « Structure seulement », ADR-0046).
     */
    #[ORM\OneToOne(mappedBy: 'user', cascade: ['persist', 'remove'], orphanRemoval: true)]
    private ?OrganizationProfile $organizationProfile = null;

    public function getOrganizationProfile(): ?OrganizationProfile
    {
        return $this->organizationProfile;
    }

    /**
     * ⚠️ Sur un profil tout neuf, appeler $profile->setUser($user) AVANT cette méthode :
     * elle lit $profile->getUser(), et la propriété typée OrganizationProfile::$user n'a
     * pas de valeur par défaut (erreur « must not be accessed before initialization »).
     */
    public function setOrganizationProfile(?OrganizationProfile $organizationProfile): static
    {
        if ($organizationProfile !== null && $organizationProfile->getUser() !== $this) {
            $organizationProfile->setUser($this);
        }
        $this->organizationProfile = $organizationProfile;
        return $this;
    }

    // ─── Demande de compte structure (ADR-0046) ─────────────────────────────

    /**
     * État de la demande de compte structure (ADR-0046) :
     *   - null       : aucune demande en cours (jamais demandé, structure déjà validée,
     *                  ou compte anonymisé) ;
     *   - 'to_send'  : « Structure » choisi à l'inscription, formulaire pas encore envoyé ;
     *   - 'pending'  : demande envoyée, en attente de la décision de l'équipe ;
     *   - 'rejected' : demande refusée, pas encore renvoyée.
     *
     * L'état de la demande envoyée (profil d'organisation) passe AVANT le marqueur
     * d'inscription : une personne inscrite comme structure qui a envoyé sa demande
     * est 'pending', même si structureRequestedAt est encore renseigné.
     *
     * Ce n'est PAS une décision d'accès : les voters (StructureVoter, MatchingVoter)
     * combinent cet état avec les rôles accordés (isGranted).
     *
     * @return 'to_send'|'pending'|'rejected'|null
     */
    public function getStructureRequestStatus(): ?string
    {
        // Un compte anonymisé (RGPD) n'a plus de demande : personne ne recevrait la décision.
        if ($this->isAnonymized()) {
            return null;
        }

        $applicationStatus = $this->organizationProfile?->getStructureApplicationStatus();
        if ($applicationStatus === 'approved') {
            return null;
        }
        if ($applicationStatus !== null) {
            return $applicationStatus; // 'pending' ou 'rejected'
        }

        return $this->structureRequestedAt !== null ? 'to_send' : null;
    }

    /** Vrai si la personne a choisi « Structure » et n'a pas encore envoyé sa demande. */
    public function isAwaitingStructureApplication(): bool
    {
        return $this->getStructureRequestStatus() === 'to_send';
    }

    /**
     * Vrai si un email envoyé à ce compte doit le vouvoyer comme une structure.
     *
     * Décision de Gaëlle du 19/12/2026 (ADR-0046, question 6) : « vous » pour les
     * structures, « tu » pour les artistes, y compris dans l'email de confirmation
     * d'adresse. Cet email part sans compte connecté (inscription, page de
     * confirmation, page de connexion) : aucun voter ne peut répondre, d'où ce
     * calcul sur les données STOCKÉES (getStoredRoles(), jamais getRoles()) :
     *   - structure validée (ROLE_STRUCTURE stocké) : « vous » ;
     *   - demande de compte structure (« Structure » choisi à l'inscription,
     *     demande envoyée ou refusée, getStructureRequestStatus()) : « vous » ;
     *   - artiste (ROLE_ARTIST stocké), y compris un artiste qui demande à devenir
     *     structure, et admin (ROLE_ADMIN stocké) : « tu », comme dans leur espace.
     *
     * Ce n'est PAS une décision d'accès : seulement le choix du pronom d'un texte.
     */
    public function isAddressedAsStructure(): bool
    {
        $roles = $this->getStoredRoles();
        if (in_array('ROLE_ARTIST', $roles, true) || in_array('ROLE_ADMIN', $roles, true)) {
            return false;
        }

        return in_array('ROLE_STRUCTURE', $roles, true) || $this->getStructureRequestStatus() !== null;
    }

    /**
     * Rôles STOCKÉS en base, sans le ROLE_USER ajouté par getRoles() et sans la
     * hiérarchie de security.yaml. À utiliser pour MODIFIER des rôles. Pour une
     * décision d'accès, passer par isGranted() (voters).
     *
     * Exemple : un admin stocké ["ROLE_ADMIN"] donne ["ROLE_ADMIN"] ici, alors que
     * isGranted('ROLE_ARTIST') est vrai pour lui (hiérarchie).
     *
     * @return list<string>
     */
    public function getStoredRoles(): array
    {
        // array_filter() garde les clés : array_values() remet une liste.
        // ROLE_USER peut figurer en base : l'anonymisation RGPD l'y écrit, et la
        // commande app:promote-admin l'enregistre encore (elle part de getRoles(),
        // dette notée dans docs/a-voir-ensuite.md). On l'écarte pour que les calculs
        // de rôles ne le recopient pas.
        return array_values(array_filter(
            $this->roles,
            static fn (string $role): bool => $role !== 'ROLE_USER',
        ));
    }

    // ─── Getters / Setters — Réinitialisation de mot de passe ───────────────

    /**
     * Retourne le hash SHA-256 du token de réinitialisation, ou null si absent.
     * Appelé par UserRepository::findByResetTokenHash() pour retrouver l'utilisateur.
     */
    public function getResetTokenHash(): ?string
    {
        return $this->resetTokenHash;
    }

    /**
     * Enregistre le hash du token de réinitialisation.
     *
     * @param string|null $resetTokenHash Hash SHA-256 (64 chars) ou null pour invalider
     */
    public function setResetTokenHash(?string $resetTokenHash): static
    {
        $this->resetTokenHash = $resetTokenHash;
        return $this;
    }

    /**
     * Retourne la date d'expiration du token de réinitialisation, ou null.
     * PasswordResetService::validateToken() vérifie que cette date n'est pas dépassée.
     */
    public function getResetTokenExpiresAt(): ?\DateTimeInterface
    {
        return $this->resetTokenExpiresAt;
    }

    /**
     * Enregistre la date d'expiration du token.
     *
     * @param \DateTimeInterface|null $resetTokenExpiresAt Expiration (1h après la demande) ou null
     */
    public function setResetTokenExpiresAt(?\DateTimeInterface $resetTokenExpiresAt): static
    {
        $this->resetTokenExpiresAt = $resetTokenExpiresAt;
        return $this;
    }

    // ─── Getters / Setters — Onboarding ────────────────────────────────────

    /**
     * Indique si l'utilisateur a complété son onboarding.
     * Utilisé par OnboardingGatingListener pour décider d'autoriser ou non l'accès.
     */
    public function isOnboardingCompleted(): bool
    {
        return $this->onboardingCompleted;
    }

    /**
     * Marque l'onboarding comme complété (true) ou non (false).
     * Appelé par OnboardingService::completeOnboarding() à la dernière étape.
     */
    public function setOnboardingCompleted(bool $onboardingCompleted): static
    {
        $this->onboardingCompleted = $onboardingCompleted;
        return $this;
    }

    /**
     * Retourne la liste des objectifs de l'artiste (valeurs de ArtistLookingFor).
     * Null si non encore renseigné (avant onboarding ou compte non artiste).
     *
     * @return array<string>|null
     */
    public function getLookingFor(): ?array
    {
        return $this->lookingFor;
    }

    /**
     * Enregistre les objectifs de l'artiste.
     * Appelé à l'étape 3 de l'onboarding par OnboardingService.
     *
     * @param array<string>|null $lookingFor Tableau de valeurs ArtistLookingFor::value
     */
    public function setLookingFor(?array $lookingFor): static
    {
        $this->lookingFor = $lookingFor;
        return $this;
    }

    /**
     * Retourne le texte libre "autre" si la case AUTRE était cochée.
     * Null si l'utilisateur n'a pas sélectionné AUTRE, ou avant l'onboarding.
     */
    public function getLookingForOther(): ?string
    {
        return $this->lookingForOther;
    }

    /**
     * Enregistre le texte libre "autre chose que je recherche".
     * Appelé par OnboardingService si ArtistLookingFor::AUTRE est sélectionné.
     */
    public function setLookingForOther(?string $lookingForOther): static
    {
        $this->lookingForOther = $lookingForOther;
        return $this;
    }

    // ─── Getters / Setters — Essai gratuit (ADR-0028) ───────────────────────

    /**
     * Retourne la date de fin de l'essai gratuit d'un mois.
     *
     * Null → compte antérieur au déploiement de l'ADR-0028 et non encore backfillé.
     *        Dans ce cas, isInTrial() retourne false (on traite null comme "pas d'essai").
     *
     * Non null → date limite au-delà de laquelle le compte revient au mode gratuit.
     */
    public function getTrialEndsAt(): ?\DateTimeInterface
    {
        return $this->trialEndsAt;
    }

    /**
     * Définit la date de fin de l'essai gratuit.
     *
     * Usage normal : initialisé automatiquement dans initCreatedAt() (PrePersist).
     * Usage admin : permet de prolonger ou révoquer l'essai manuellement si besoin.
     *
     * @param \DateTimeInterface|null $trialEndsAt Date de fin, ou null pour désactiver l'essai.
     */
    public function setTrialEndsAt(?\DateTimeInterface $trialEndsAt): static
    {
        $this->trialEndsAt = $trialEndsAt;
        return $this;
    }

    /**
     * Indique si le compte est actuellement dans sa période d'essai gratuit.
     *
     * Retourne true si et seulement si :
     *   - trialEndsAt n'est pas null (compte avec essai)
     *   - ET la date de fin est dans le futur (essai pas encore expiré)
     *
     * On compare avec \DateTimeImmutable (instance fraîche = "maintenant") pour éviter
     * toute dérive liée à une instance de DateTime mise en cache.
     *
     * Utilisé par SubscriptionChecker::isSubscribed() pour déverrouiller le premium.
     * Aucune interaction avec Stripe — c'est un accès "offert" côté BDD.
     *
     * ADR-0028 : l'essai débloque l'intégralité des fonctionnalités premium pendant 1 mois.
     */
    public function isInTrial(): bool
    {
        // Null = pas d'essai défini (compte antérieur au backfill ou essai révoqué)
        if ($this->trialEndsAt === null) {
            return false;
        }

        // Compare la fin d'essai avec l'instant présent.
        // \DateTimeImmutable est préféré à new \DateTime() ici :
        // il est immuable (aucun risque de le modifier par accident) et recommandé
        // dans les comparaisons temporelles ponctuelles.
        return $this->trialEndsAt > new \DateTimeImmutable();
    }

    // ─── Getters / Setters — Identité ────────────────────────────────────────

    /**
     * Retourne le prénom de l'utilisateur, ou null pour les anciens comptes.
     */
    public function getFirstName(): ?string
    {
        return $this->firstName;
    }

    /**
     * Définit le prénom de l'utilisateur.
     * Appelé par AuthService::register() lors de la création du compte.
     */
    public function setFirstName(?string $firstName): static
    {
        $this->firstName = $firstName;
        return $this;
    }

    /**
     * Retourne le nom de famille de l'utilisateur, ou null pour les anciens comptes.
     */
    public function getLastName(): ?string
    {
        return $this->lastName;
    }

    /**
     * Définit le nom de famille de l'utilisateur.
     * Appelé par AuthService::register() lors de la création du compte.
     */
    public function setLastName(?string $lastName): static
    {
        $this->lastName = $lastName;
        return $this;
    }

    /**
     * Retourne le nom complet (prénom + nom), pratique pour l'affichage.
     *
     * Exemples :
     *   - getFirstName() = 'Kemi',    getLastName() = 'Adéola'  → 'Kemi Adéola'
     *   - getFirstName() = 'Kemi',    getLastName() = null       → 'Kemi'
     *   - getFirstName() = null,      getLastName() = null       → ''  (ancien compte)
     *
     * trim() évite l'espace superflu si l'un des deux champs est null (concaténation
     * de null + espace = ' ' en PHP avant le trim).
     *
     * Utilisé dans : base.html.twig (À améliorer), emails transactionnels.
     */
    public function getFullName(): string
    {
        // On coalesce null → '' pour éviter les warnings de concaténation
        return trim(($this->firstName ?? '') . ' ' . ($this->lastName ?? ''));
    }

    // ─── Mon atelier (ADR-0040) ────────────────────────────────────────────

    public function getAtelierTourSeenAt(): ?\DateTimeImmutable
    {
        return $this->atelierTourSeenAt;
    }

    public function setAtelierTourSeenAt(?\DateTimeImmutable $atelierTourSeenAt): static
    {
        $this->atelierTourSeenAt = $atelierTourSeenAt;
        return $this;
    }

    public function getAtelierChecklistHiddenAt(): ?\DateTimeImmutable
    {
        return $this->atelierChecklistHiddenAt;
    }

    public function setAtelierChecklistHiddenAt(?\DateTimeImmutable $atelierChecklistHiddenAt): static
    {
        $this->atelierChecklistHiddenAt = $atelierChecklistHiddenAt;
        return $this;
    }

    // ─── Inscription « Structure » (ADR-0046) ───────────────────────────────

    /**
     * Date du choix « Structure » à l'inscription, ou null. Pour savoir où en est la
     * demande, préférer getStructureRequestStatus(), qui tient compte du profil.
     */
    public function getStructureRequestedAt(): ?\DateTimeImmutable
    {
        return $this->structureRequestedAt;
    }

    /**
     * Pose (inscription « Structure », AuthService) ou efface (validation de la
     * structure, « Je suis finalement artiste », anonymisation RGPD) le marqueur.
     */
    public function setStructureRequestedAt(?\DateTimeImmutable $structureRequestedAt): static
    {
        $this->structureRequestedAt = $structureRequestedAt;

        return $this;
    }

    /**
     * Nom sous lequel le membre apparaît aux autres membres.
     *
     * Règle décidée par Gaëlle : on n'affiche jamais l'e-mail, même en partie.
     * On prend le premier qui existe :
     *   1. compte supprimé (anonymisé, RGPD) → « Compte supprimé » ;
     *   2. artiste → le nom d'affichage public de son profil ;
     *   3. structure → le nom de l'organisation ;
     *   4. sinon → le prénom donné à l'inscription ;
     *   5. ancien compte sans prénom → « Membre ».
     *
     * En Twig : {{ user.publicName }}. Doctrine charge les profils artiste et
     * organisation en même temps que le compte (côté inverse d'une relation
     * un-à-un) : les lire ici ne coûte aucune requête de plus.
     */
    public function getPublicName(): string
    {
        if ($this->isAnonymized()) {
            return self::DELETED_ACCOUNT_NAME;
        }

        $candidates = [
            $this->artistProfile?->getDisplayName(),
            $this->organizationProfile?->getName(),
            $this->firstName,
        ];

        foreach ($candidates as $name) {
            if ($name !== null && trim($name) !== '') {
                return trim($name);
            }
        }

        return 'Membre';
    }

    /**
     * Nom pour le « Bonjour » des e-mails envoyés au membre lui-même : le prénom,
     * sinon le nom d'affichage de son profil artiste ou le nom de sa structure.
     * Jamais l'e-mail (règle de Gaëlle du 21/12/2026). null sans aucun nom :
     * l'e-mail commence alors par « Bonjour, ».
     *
     * Utilisé par les e-mails des durées de conservation (InactiveAccountService,
     * CreatorPayoutRetentionService).
     */
    public function getGreetingName(): ?string
    {
        $candidates = [
            $this->firstName,
            $this->artistProfile?->getDisplayName(),
            $this->organizationProfile?->getName(),
        ];

        foreach ($candidates as $name) {
            if ($name !== null && trim($name) !== '') {
                return trim($name);
            }
        }

        return null;
    }
}
