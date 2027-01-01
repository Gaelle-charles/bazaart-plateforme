<?php

declare(strict_types=1);

namespace App\Service;

use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * DeadlineParserService — Convertit une deadline texte en \DateTimeImmutable.
 *
 * Ce service centralise la logique de parsing qui existait auparavant dans
 * ScrapedResourceRepository::archiveExpired(). En l'extrayant ici, on peut
 * l'appeler depuis l'EventListener (prePersist/preUpdate) ET depuis la commande
 * de rétro-remplissage, sans dupliquer le code.
 *
 * FORMATS SUPPORTÉS (dans l'ordre de tentative) :
 *   1. ISO 8601 court :  "2026-05-31"
 *   2. Français court :  "31/05/2026" ou "1/5/2026"  ← format le plus fréquent en base
 *   3. Français long  :  "31 mai 2026", "15 décembre 2026" ou "1er juin 2026"
 *
 * MÉTHODES PUBLIQUES :
 *   - parse(string)           : attend une chaîne ENTIÈREMENT date (un seul token)
 *   - extractFromText(string) : SCANNE un texte libre pour y trouver une date limite
 *   - isDatePlausible(DateTimeInterface) : vérifie qu'une date déjà parsée reste
 *                                          dans une fenêtre d'années raisonnable
 *                                          (utilisé aussi par app:reclassify-resources
 *                                          pour auditer des deadlines déjà en BDD)
 *   - isUpcoming(DateTimeInterface) : dit si une date limite n'est pas encore passée
 *
 * CONTRAT COMMUN :
 *   - Ne lève JAMAIS d'exception — retourne null en cas d'échec
 *   - Les cas triviaux (vide, tiret, em-dash) retournent null immédiatement
 *   - Un format non reconnu retourne null (pas d'exception, pas de log)
 *
 * ── BORNE DE PLAUSIBILITÉ (correction bug "deadlines 2020") ──────────────────
 * Avant ce correctif, une deadline mal extraite (ex : une date de publication
 * confondue avec une date limite, ou une faute de saisie sur un site source)
 * pouvait produire une année complètement aberrante (ex : 2020, ou 2099) qui
 * passait quand même le parsing — les 3 regex ci-dessus ne valident QUE le
 * FORMAT, pas la VRAISEMBLANCE de la date.
 *
 * Règle retenue : une date parsée est acceptée uniquement si son année est
 * comprise entre l'année précédente (incluse) et l'année courante + 3 (au-delà,
 * c'est plus probablement une erreur d'extraction qu'une vraie opportunité à si
 * long terme).
 *
 * POURQUOI L'ANNÉE PRÉCÉDENTE (correction du 01/01/2027) ?
 *   La première version s'arrêtait à l'année courante. Le 1er janvier 2027,
 *   toutes les deadlines de 2026 sont donc devenues illisibles d'un coup, y
 *   compris celles de la veille. Or une date illisible ne veut pas dire
 *   « passée », elle veut dire « inconnue » : une offre close le 15 décembre et
 *   relue en janvier perdait sa date, n'était plus archivée, et s'affichait
 *   comme une offre sans date limite dans le catalogue une fois « Vérifiée ».
 *   Accepter une date passée n'est pas dire que l'offre est ouverte : c'est ce
 *   qui permet de l'archiver et de la masquer.
 *
 * Une date hors bornes est traitée comme NON PARSABLE : parse() et
 * extractFromText() retournent null (comme pour un format inconnu), avec un
 * log de niveau WARNING pour permettre l'investigation a posteriori.
 */
class DeadlineParserService
{
    /**
     * Nombre d'années passées encore lues (voir « BORNE DE PLAUSIBILITÉ »).
     * Ne pas descendre à 0 : le 1er janvier, les dates de décembre deviendraient
     * illisibles, et les offres closes reviendraient comme des offres sans date.
     */
    private const YEARS_BACK = 1;

    /** Nombre d'années futures encore lues : au-delà, c'est une erreur d'extraction. */
    private const YEARS_AHEAD = 3;

    /**
     * Noms des mois français → numéros (pour le format "31 mai 2026").
     * Constante de classe : construite une seule fois, partagée entre toutes les instances.
     *
     * @var array<string, string>
     */
    private const MONTHS_FR = [
        'janvier'   => '01',
        'février'   => '02',
        'mars'      => '03',
        'avril'     => '04',
        'mai'       => '05',
        'juin'      => '06',
        'juillet'   => '07',
        'août'      => '08',
        'septembre' => '09',
        'octobre'   => '10',
        'novembre'  => '11',
        'décembre'  => '12',
    ];

    /**
     * Mots-clés qui signalent qu'une date est une date LIMITE de candidature.
     *
     * Ces mots-clés sont cherchés AVANT chaque token date dans le texte.
     * Si un de ces mots apparaît dans la même "phrase" (séquence de mots sans
     * ponctuation forte) qu'un token date, ce token est retenu en priorité.
     *
     * Liste construite à partir des formulations françaises les plus courantes
     * dans les annonces d'appels à projets culturels :
     *   - "date limite de candidature : 31 mai 2026"
     *   - "dépôt des dossiers avant le 31/05/2026"
     *   - "candidatures jusqu'au 2026-05-31"
     *   - "clôture des inscriptions : 15 décembre 2026"
     *
     * @var string[]
     */
    private const DEADLINE_CUES = [
        'clôture',
        'cloture',       // variante sans accent (certains sites)
        'date limite',
        'deadline',
        "jusqu'au",
        "jusqu'à",
        'avant le',
        'avant le ',
        'candidatures avant',
        'candidatures jusqu',
        'dépôt',
        'depot',         // variante sans accent
        'limite de',
        'échéance',
        'echeance',      // variante sans accent
        'fermeture',
        'inscriptions avant',
        'soumission avant',
    ];

    /**
     * @param LoggerInterface $logger Utilisé pour tracer les dates rejetées par la
     *                                borne de plausibilité (niveau warning).
     *                                Valeur par défaut NullLogger() : ce service est
     *                                aussi instancié DIRECTEMENT (sans conteneur DI)
     *                                dans plusieurs tests unitaires existants
     *                                (DeadlineParserServiceTest, ScrapedResourceDedupTest)
     *                                — le défaut évite de casser ces instanciations
     *                                tout en laissant l'autowiring injecter le vrai
     *                                logger Monolog en production.
     * @param ClockInterface|null $clock Donne la date du jour. En production, Symfony
     *                                injecte son horloge (l'heure réelle). Les tests en
     *                                donnent une arrêtée à une date choisie : avant elle,
     *                                13 tests écrits avec des dates de 2026 ont cassé le
     *                                1er janvier 2027. Null = heure réelle.
     */
    public function __construct(
        private readonly LoggerInterface $logger = new NullLogger(),
        private readonly ?ClockInterface $clock = null,
    ) {
    }

    /**
     * Tente de convertir une deadline texte en DateTimeImmutable.
     *
     * Cette méthode attend une chaîne qui EST ENTIÈREMENT une date (un seul token).
     * Elle ne scanne pas du texte libre — pour cela, utiliser extractFromText().
     *
     * Appelée par ScrapedResourceListener (prePersist/preUpdate) et les scrapers CSS.
     *
     * @param string $rawDeadline Valeur brute du champ deadline (peut être vide ou invalide)
     * @return \DateTimeImmutable|null Date parsée, ou null si non parseable
     */
    public function parse(string $rawDeadline): ?\DateTimeImmutable
    {
        // ── Cas triviaux : valeurs non informatives ───────────────────────────
        // On filtre d'abord les valeurs connues comme "pas de deadline" pour éviter
        // de tenter des regex inutiles. On utilise trim() car certains scrapers
        // peuvent insérer des espaces parasites.
        $deadline = trim($rawDeadline);

        if ($deadline === '' || $deadline === '-' || $deadline === '—') {
            return null; // Pas de deadline renseignée — comportement normal, pas une erreur
        }

        // Délégation à la méthode privée partagée avec extractFromText().
        // On passe le token brut : parse() attend un token date unique.
        return $this->parseDateToken($deadline);
    }

    /**
     * Scanne un texte libre (titre + description) pour y extraire une date limite.
     *
     * RÈGLE FONDAMENTALE — MOTS-CUES OBLIGATOIRES :
     *   Une date n'est retenue comme deadline QUE si elle est précédée d'un mot-cue
     *   de DEADLINE_CUES dans la même clause de phrase.
     *
     *   POURQUOI PAS DE FALLBACK ?
     *   L'ancienne version (avant ce commit) comportait une étape 3 « fallback » qui
     *   retenait la première date trouvée dans le texte si aucun cue n'était détecté.
     *   Ce comportement produisait des FAUX POSITIFS graves :
     *     - Exemple réel : "Aide à la création - Mai 2026" → deadline_date = 2026-05-13
     *       (date tirée du titre de l'annonce, sans rapport avec une vraie date limite).
     *     - Conséquence : la ressource devenait archivable automatiquement dès le lendemain,
     *       et disparaissait de la file de modération sans qu'aucun admin l'ait validée.
     *
     *   COMPORTEMENT CORRECT :
     *     - Date avec cue → deadline_date renseignée → archivage auto possible.
     *     - Date SANS cue (= date d'événement, de publication, de mention...) → null
     *       → deadline_date restera null → la ressource n'est pas archivable auto
     *       → elle attend tranquillement la modération humaine.
     *
     * ALGORITHME (deux étapes) :
     *
     *   Étape 1 — Extraction de tous les tokens date du texte.
     *     On cherche les 3 formats supportés via preg_match_all avec PREG_OFFSET_CAPTURE
     *     (position de chaque token dans le texte, indispensable pour l'étape 2) :
     *       - ISO 8601 court  : "2026-05-31"
     *       - Français court  : "31/05/2026" ou "1/5/2026"
     *       - Français long   : "31 mai 2026", "15 décembre 2026" ou "1er juin 2026"
     *
     *   Étape 2 — Retenir UNIQUEMENT les tokens précédés d'un cue de deadline.
     *     Pour chaque token date trouvé, on regarde si un mot-clé de DEADLINE_CUES
     *     apparaît AVANT lui dans le même "segment" de phrase (≤ 80 caractères
     *     en arrière, sans point/point-virgule intermédiaire).
     *     Si oui → token retenu et retourné immédiatement, sauf s'il date de
     *     l'année précédente : on cherche alors plus récent avant de s'en contenter.
     *     Si aucun token n'est associé à un cue → retour null (pas de fallback).
     *
     * @param string $text Texte libre combinant titre et description de l'opportunité
     * @return \DateTimeImmutable|null Date limite détectée (cue requis), ou null si aucune
     */
    public function extractFromText(string $text): ?\DateTimeImmutable
    {
        // ── Cas trivial : texte vide ──────────────────────────────────────────
        $text = trim($text);
        if ($text === '') {
            return null;
        }

        // ── Étape 1 : trouver tous les tokens date dans le texte ─────────────
        // On combine les 3 patterns en un seul preg_match_all avec offset capture
        // (PREG_OFFSET_CAPTURE) pour connaître la POSITION de chaque token dans
        // le texte original — indispensable pour l'analyse de contexte (étape 2).
        //
        // Patterns (dans l'ordre, du plus spécifique au plus large) :
        //   1. ISO  : 4 chiffres - 2 chiffres - 2 chiffres
        //   2. FR long : 1-2 chiffres (ou « 1er ») + espace + nom de mois FR + espace + 4 chiffres
        //   3. FR court : 1-2 chiffres / 1-2 chiffres / 4 chiffres
        $monthNames = implode('|', array_keys(self::MONTHS_FR));
        $pattern    = '/(\d{4}-\d{2}-\d{2}|(?:1er|\d{1,2})\s+(?:' . $monthNames . ')\s+\d{4}|\d{1,2}\/\d{1,2}\/\d{4})/ui';

        // $matches est typé implicitement par preg_match_all avec PREG_OFFSET_CAPTURE :
        // chaque entrée $matches[n] est un tableau de [string, int] (token + offset).
        // On déclare $matches avant l'appel pour que PHPStan sache qu'il existe après.
        $matches = [];
        if (!preg_match_all($pattern, $text, $matches, PREG_OFFSET_CAPTURE)) {
            // Aucune date trouvée dans le texte → null (pas de deadline détectable)
            return null;
        }

        // Liste des tokens avec leur position dans le texte original
        // Structure : [['token' => '31 mai 2026', 'offset' => 42], ...]
        /** @var array<int, array{token: string, offset: int}> $tokens */
        $tokens = [];
        foreach ($matches[0] as [$token, $offset]) {
            $tokens[] = ['token' => $token, 'offset' => $offset];
        }

        // ── Étape 2 : retenir UNIQUEMENT les tokens précédés d'un cue ────────
        // Pour chaque token, on extrait le contexte gauche (jusqu'à 80 caractères
        // en arrière dans la même "phrase", i.e. sans point/;/? intermédiaire).
        // Si un cue de DEADLINE_CUES est présent dans ce contexte → date retenue.
        // Si AUCUN token n'est précédé d'un cue → on retourne null.
        //
        // Rappel : PAS DE FALLBACK. Une date sans cue n'est pas une deadline.
        // Les articles de blog, annonces et actualités contiennent régulièrement
        // des dates de mention, d'événement ou de publication qui ne sont PAS des
        // dates limites. Sans cue, les retenir provoque des archivages prématurés.
        //
        // Une date de l'année PRÉCÉDENTE n'est retenue qu'en dernier recours : une
        // annonce de janvier peut rappeler l'édition passée (« dépôt avant le
        // 30 juin 2026 ») avant d'annoncer la nouvelle (« avant le 30 avril 2027 »).
        // Garder la première archiverait une offre encore ouverte.
        $previousYearDate = null;

        foreach ($tokens as $tokenData) {
            // preg_match_all donne la position en OCTETS, mb_substr compte en CARACTÈRES.
            // Sans cette conversion, chaque lettre accentuée placée avant la date (2 octets)
            // décale la fenêtre vers la droite : dans une longue annonce, le cue n'était plus
            // vu, et c'est le texte APRÈS la date qui était lu à sa place.
            $offset = mb_strlen(substr($text, 0, $tokenData['offset']));
            $token  = $tokenData['token'];

            // Fenêtre de contexte gauche : 80 caractères avant le token
            // On s'arrête à un signe de ponctuation forte (., ;, ?, !) pour rester
            // dans la même "clause" de phrase et éviter les faux-positifs inter-phrases.
            $contextStart = max(0, $offset - 80);
            $leftContext  = mb_substr($text, $contextStart, $offset - $contextStart);

            // Supprimer le contexte avant une ponctuation forte (on ne veut que
            // la dernière clause avant le token).
            //   - Le « .* » du début va jusqu'à la DERNIÈRE ponctuation. Sans lui, la coupe se
            //     faisait à la première : dans « Appel à projets. Candidatures jusqu'au 15 mars.
            //     Exposition le 3 juin 2027. », le « jusqu'au » donnait le 3 juin pour date limite.
            //   - Un point ou un « ? » collé à une minuscule ou à un chiffre ne termine pas une
            //     phrase : contact@exemple.fr, 1.500 euros, exemple.fr/appel?langue=fr.
            if (preg_match('/^.*(?:[;!]|[.?](?![\p{Ll}\d]))\s*(.*)$/us', $leftContext, $clauseMatches)) {
                $leftContext = $clauseMatches[1];
            }

            // Comparaison avec DEADLINE_CUES : en minuscules, et avec l'apostrophe droite
            // (beaucoup de sites écrivent « jusqu’au » avec la courbe, WordPress la met seul).
            $leftContext = str_replace('’', "'", mb_strtolower($leftContext));

            // Chercher si un cue de deadline est présent dans ce contexte gauche
            foreach (self::DEADLINE_CUES as $cue) {
                if (str_contains($leftContext, $cue)) {
                    // Cue trouvé → ce token est probablement une vraie deadline.
                    // On tente de le parser et on retourne immédiatement si valide.
                    $parsed = $this->parseDateToken($token);
                    if ($parsed !== null && (int) $parsed->format('Y') >= $this->currentYear()) {
                        return $parsed;
                    }
                    // Année précédente → on la garde, mais on cherche encore plus récent.
                    // Token non parseable malgré le cue → on continue (autre token).
                    $previousYearDate ??= $parsed;
                    break;
                }
            }
        }

        // ── Aucun token récent associé à un cue ───────────────────────────────
        // Soit la seule date annoncée est de l'année précédente (l'offre est close,
        // et il faut le savoir), soit aucune date n'est précédée d'un cue → null.
        // PAS DE FALLBACK — c'est intentionnel et documenté dans le docblock.
        // Si ce retour null vous surprend, relisez l'explication en haut de la méthode :
        // un faux deadline_date cause un archivage prématuré qui masque la ressource
        // à la modération — comportement strictement interdit par la cheffe de projet.
        return $previousYearDate;
    }

    /**
     * Convertit un token date (chaîne courte) en DateTimeImmutable.
     *
     * Méthode privée partagée entre parse() et extractFromText() pour éviter
     * la duplication de la logique de conversion.
     *
     * Supporte les 3 mêmes formats que parse() :
     *   - ISO 8601 court  : "2026-05-31"
     *   - Français court  : "31/05/2026" (avec ou sans zéros de padding)
     *   - Français long   : "31 mai 2026" ou "1er juin 2026"
     *
     * VALIDATION CALENDAIRE (checkdate) :
     *   createFromFormat() NE retourne PAS false pour une date invalide comme
     *   "2026-02-30" — il décale silencieusement au 2 mars, ce qui produirait
     *   une deadline fantaisiste sans qu'aucune erreur ne soit visible.
     *   On valide donc jour/mois/année avec checkdate() AVANT de construire
     *   l'objet DateTime, pour les 3 formats.
     *
     * BORNE DE PLAUSIBILITÉ :
     *   Une fois le format ET le calendrier validés, on vérifie encore que
     *   l'année reste dans une fenêtre raisonnable via isDatePlausible()
     *   (voir le docblock de classe). Une date hors bornes est traitée comme
     *   non parsable (retour null, avec log warning).
     *
     * @param string $token Un token date (chaîne courte, déjà trimée)
     * @return \DateTimeImmutable|null Date parsée à minuit, ou null si format
     *                                 inconnu, calendrier invalide, ou année
     *                                 hors bornes de plausibilité
     */
    private function parseDateToken(string $token): ?\DateTimeImmutable
    {
        $token  = trim($token);
        $parsed = null;

        // ── Format 1 : ISO 8601 court (YYYY-MM-DD) ───────────────────────────
        // Exemple : "2026-05-31"
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $token, $m)) {
            [, $year, $month, $day] = $m;
            if (checkdate((int) $month, (int) $day, (int) $year)) {
                $candidate = \DateTimeImmutable::createFromFormat('Y-m-d', $token);
                if ($candidate !== false) {
                    $parsed = $candidate->setTime(0, 0, 0);
                }
            }
        }

        // ── Format 2 : français court (JJ/MM/AAAA) ───────────────────────────
        // Exemple : "31/05/2026" ou "1/5/2026" (jour/mois peuvent être sans zéro)
        if ($parsed === null && preg_match('/^(\d{1,2})\/(\d{1,2})\/(\d{4})$/', $token, $m)) {
            [, $day, $month, $year] = $m;
            if (checkdate((int) $month, (int) $day, (int) $year)) {
                $candidate = \DateTimeImmutable::createFromFormat('d/m/Y', $token);
                if ($candidate !== false) {
                    $parsed = $candidate->setTime(0, 0, 0);
                }
            }
        }

        // ── Format 3 : français long ("JJ mois AAAA") ────────────────────────
        // Exemple : "31 mai 2026", "15 décembre 2026" ou "1er juin 2026"
        // On capture les 3 groupes : jour, nom du mois, année.
        if ($parsed === null && preg_match('/^(1er|\d{1,2})\s+(\w+)\s+(\d{4})$/iu', $token, $matches)) {
            $monthStr = mb_strtolower($matches[2]);

            if (isset(self::MONTHS_FR[$monthStr])) {
                $day       = (int) $matches[1]; // (int) "1er" vaut 1
                $month     = (int) self::MONTHS_FR[$monthStr];
                $year      = (int) $matches[3];

                if (checkdate($month, $day, $year)) {
                    // Reconstruction en format JJ/MM/AAAA pour createFromFormat
                    $normalized = sprintf('%02d/%02d/%04d', $day, $month, $year);
                    $candidate  = \DateTimeImmutable::createFromFormat('d/m/Y', $normalized);
                    if ($candidate !== false) {
                        $parsed = $candidate->setTime(0, 0, 0);
                    }
                }
            }
        }

        // ── Format inconnu ou calendrier invalide ────────────────────────────
        if ($parsed === null) {
            return null;
        }

        // ── Borne de plausibilité ─────────────────────────────────────────────
        if (!$this->isDatePlausible($parsed)) {
            $this->logger->warning(
                '[DeadlineParserService] Date rejetée (hors borne de plausibilité) : '
                . '"{token}" → {parsed} (année {year} hors de [année précédente ; année courante + 3])',
                [
                    'token'  => $token,
                    'parsed' => $parsed->format('Y-m-d'),
                    'year'   => $parsed->format('Y'),
                ]
            );

            return null;
        }

        return $parsed;
    }

    /**
     * Vérifie qu'une date reste dans une fenêtre d'années raisonnable pour une
     * deadline d'opportunité culturelle.
     *
     * Règle : année >= année précédente ET année <= année courante + 3. Le
     * docblock de classe explique pourquoi l'année précédente compte.
     *
     * Utilisée en interne par parseDateToken() (parsing texte → date), et
     * exposée publiquement pour auditer une date DÉJÀ stockée en base
     * (ex : Resource::$deadline) sans repasser par le parsing texte —
     * voir App\Command\ReclassifyResourcesCommand.
     *
     * @param \DateTimeInterface $date Date déjà construite (peu importe la source)
     */
    public function isDatePlausible(\DateTimeInterface $date): bool
    {
        $currentYear = $this->currentYear();
        $year        = (int) $date->format('Y');

        return $year >= $currentYear - self::YEARS_BACK
            && $year <= $currentYear + self::YEARS_AHEAD;
    }

    /**
     * Dit si une date limite n'est pas encore passée. Le jour même compte : on peut
     * encore candidater ce jour-là.
     *
     * « Aujourd'hui » est celui de Paris, comme dans
     * ScrapedResourceRepository::archiveExpired() : une date à venir pour l'un n'est
     * jamais passée pour l'autre.
     */
    public function isUpcoming(\DateTimeInterface $date): bool
    {
        $today = $this->now()->setTimezone(new \DateTimeZone('Europe/Paris'));

        return $date->format('Y-m-d') >= $today->format('Y-m-d');
    }

    /** Année en cours. */
    private function currentYear(): int
    {
        return (int) $this->now()->format('Y');
    }

    /** Maintenant, lu sur l'horloge injectée (heure réelle si aucune). */
    private function now(): \DateTimeImmutable
    {
        return $this->clock?->now() ?? new \DateTimeImmutable();
    }
}
