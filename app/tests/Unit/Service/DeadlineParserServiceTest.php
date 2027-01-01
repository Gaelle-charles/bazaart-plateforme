<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service;

use App\Service\DeadlineParserService;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

/**
 * DeadlineParserServiceTest — Tests unitaires de DeadlineParserService.
 *
 * Ce fichier couvre les méthodes publiques de DeadlineParserService :
 *
 * ── parse() (ADR-0024) ───────────────────────────────────────────────────────
 *   Convertit une chaîne deadline en DateTimeImmutable.
 *   Tests des 3 formats reconnus + cas non parsables (vide, tiret, charabia).
 *   But : être utilisée comme source de vérité pour la clé de contenu de dédup.
 *
 * ── extractFromText() (comportement anti-fallback) ───────────────────────────
 *   Scanne un texte libre pour y trouver une deadline avec mot-cue obligatoire.
 *   Tests du cas avec cue (date extraite) et sans cue (null — pas de fallback).
 *   Le guard anti-fallback protège contre les archivages prématurés.
 *
 * ── Borne de plausibilité (isDatePlausible(), appliquée par les deux autres) ──
 *   Une date de l'année précédente à l'année courante + 3 est lue, les autres non.
 *   Tests des limites, dont le 1er janvier : ce jour-là en 2027, toutes les dates
 *   de 2026 étaient devenues illisibles.
 *
 * ── isUpcoming() ─────────────────────────────────────────────────────────────
 *   Une date limite est-elle encore à venir ? Le dernier jour compte, en heure de Paris.
 *
 * DATE DU JOUR : elle est arrêtée au 6 juillet 2026 (MockClock), jour où la borne
 * de plausibilité a été écrite. Les dates « 2026 » de ce fichier restent donc
 * valables toutes les années. Ne pas revenir à l'heure réelle : ces tests
 * échoueraient de nouveau au changement d'année.
 *
 * Classe testée : App\Service\DeadlineParserService
 * Type de test : Unitaire (pas de Kernel, pas de BDD → instanciation directe)
 */
class DeadlineParserServiceTest extends TestCase
{
    // Service instancié dans setUp() — partagé entre tous les tests de cette classe
    private DeadlineParserService $parser;

    protected function setUp(): void
    {
        $this->parser = self::parserOn('2026-07-06 12:00:00');
    }

    /** Le service tel qu'il se comporte à une date donnée. */
    private static function parserOn(string $now): DeadlineParserService
    {
        return new DeadlineParserService(clock: new MockClock($now));
    }

    // =========================================================================
    // SECTION 1 — Tests de parse() (ADR-0024)
    //
    // parse() attend une chaîne qui EST entièrement une date.
    // Elle est utilisée par ScrapedResourcePersister pour construire la clé de
    // contenu de déduplication (deadline canonique en Y-m-d au lieu du texte brut).
    // =========================================================================

    /**
     * Test parse-1 — Format ISO 8601 court "YYYY-MM-DD" → date correcte.
     *
     * C'est le format le plus propre, produit par les scrapers CSS et le LLM
     * quand ils extraient une deadline structurée.
     * Exemple réel : "2026-05-31"
     */
    public function testParse_FormatIso_RetourneLaDate(): void
    {
        $result = $this->parser->parse('2026-05-31');

        // On s'assure que la date a été reconnue et parsée
        $this->assertNotNull(
            $result,
            "parse() doit reconnaître le format ISO 8601 court YYYY-MM-DD"
        );
        $this->assertSame(
            '2026-05-31',
            $result->format('Y-m-d'),
            "La date parsée doit être 2026-05-31"
        );
    }

    /**
     * Test parse-2 — Format français court "JJ/MM/AAAA" (avec zéros de padding) → date correcte.
     *
     * Format très fréquent dans les bases existantes (sites francophones).
     * Exemple réel : "31/05/2026"
     */
    public function testParse_FormatFrancaisCourtAvecZeros_RetourneLaDate(): void
    {
        $result = $this->parser->parse('31/05/2026');

        $this->assertNotNull(
            $result,
            "parse() doit reconnaître le format français court JJ/MM/AAAA avec zéros de padding"
        );
        $this->assertSame(
            '2026-05-31',
            $result->format('Y-m-d'),
            "31/05/2026 doit être parsé en 2026-05-31"
        );
    }

    /**
     * Test parse-3 — Format français court "J/M/AAAA" (sans zéros de padding) → date correcte.
     *
     * Certains sites omettent le zéro de padding pour le jour et le mois.
     * Exemple réel : "1/5/2026"
     * Ce test vérifie que le pattern `\d{1,2}` de la regex gère bien ce cas.
     */
    public function testParse_FormatFrancaisCourtSansZeros_RetourneLaDate(): void
    {
        $result = $this->parser->parse('1/5/2026');

        $this->assertNotNull(
            $result,
            "parse() doit reconnaître le format français court J/M/AAAA sans zéros de padding"
        );
        $this->assertSame(
            '2026-05-01',
            $result->format('Y-m-d'),
            "1/5/2026 doit être parsé en 2026-05-01"
        );
    }

    /**
     * Test parse-4 — Format français long "JJ mois AAAA" → date correcte.
     *
     * Format souvent produit par les LLM et présent dans les textes d'annonces.
     * C'est ce format qui créait des DOUBLONS avant ADR-0024 : "31 mai 2026" et
     * "31/05/2026" étaient considérés comme deux deadlines différentes.
     * Avec la date canonique, les deux produisent "2026-05-31" → doublon détecté.
     *
     * Exemple réel : "31 mai 2026"
     */
    public function testParse_FormatFrancaisLong_RetourneLaDate(): void
    {
        $result = $this->parser->parse('31 mai 2026');

        $this->assertNotNull(
            $result,
            "parse() doit reconnaître le format français long 'JJ mois AAAA'"
        );
        $this->assertSame(
            '2026-05-31',
            $result->format('Y-m-d'),
            "'31 mai 2026' doit être parsé en 2026-05-31"
        );
    }

    /**
     * Test parse-5 — Format français long avec mois accentué → date correcte.
     *
     * Vérifie que les mois avec accents (août, décembre, février) sont bien
     * reconnus. La comparaison est insensible à la casse (mb_strtolower).
     */
    public function testParse_FormatFrancaisLongMoisAccentue_RetourneLaDate(): void
    {
        // "15 décembre 2026" — mois avec accent grave
        $result = $this->parser->parse('15 décembre 2026');

        $this->assertNotNull($result, "parse() doit reconnaître les mois accentués comme 'décembre'");
        $this->assertSame('2026-12-15', $result->format('Y-m-d'));

        // "10 août 2026" — mois avec accent circonflexe
        $resultAout = $this->parser->parse('10 août 2026');
        $this->assertNotNull($resultAout, "parse() doit reconnaître 'août' (accent circonflexe)");
        $this->assertSame('2026-08-10', $resultAout->format('Y-m-d'));
    }

    /**
     * Test parse-5 bis — Le premier du mois s'écrit « 1er », pas « 1 ».
     */
    public function testParse_PremierDuMois_RetourneLaDate(): void
    {
        $this->assertSame('2026-09-01', $this->parser->parse('1er septembre 2026')?->format('Y-m-d'));
        $this->assertSame('2026-09-01', $this->parser->parse('1ER SEPTEMBRE 2026')?->format('Y-m-d'));
        $this->assertSame(
            '2026-09-01',
            $this->parser->extractFromText(
                'Dépôt des dossiers avant le 1er septembre 2026 à midi.'
            )?->format('Y-m-d')
        );
    }

    /**
     * Test parse-6 — Chaîne vide → null (pas de deadline renseignée).
     *
     * Cas trivial : le champ deadline n'a pas été renseigné.
     * Contrat : parse() ne lève jamais d'exception, retourne null.
     */
    public function testParse_ChaineVide_RetourneNull(): void
    {
        $this->assertNull(
            $this->parser->parse(''),
            "parse() doit retourner null pour une chaîne vide"
        );
    }

    /**
     * Test parse-7 — Tiret simple "-" → null.
     *
     * Convention fréquente dans les bases pour signifier "pas de deadline connue".
     * Même comportement que chaîne vide.
     */
    public function testParse_TiretSimple_RetourneNull(): void
    {
        $this->assertNull(
            $this->parser->parse('-'),
            "parse() doit retourner null pour le tiret simple '-'"
        );
    }

    /**
     * Test parse-8 — Em-dash "—" → null.
     *
     * Les LLM utilisent parfois le cadratin (em-dash U+2014) pour "pas de deadline".
     * parse() doit le reconnaître comme valeur non informative et retourner null.
     */
    public function testParse_EmDash_RetourneNull(): void
    {
        $this->assertNull(
            $this->parser->parse('—'),
            "parse() doit retourner null pour l'em-dash '—'"
        );
    }

    /**
     * Test parse-9 — Charabia non reconnu → null (pas d'exception).
     *
     * Garantit que le contrat "jamais d'exception" est respecté.
     * Un format totalement inconnu doit retourner null silencieusement.
     */
    public function testParse_Charabia_RetourneNull(): void
    {
        $this->assertNull(
            $this->parser->parse('ouvert toute l\'année'),
            "parse() doit retourner null pour un format non reconnu (pas d'exception)"
        );

        $this->assertNull(
            $this->parser->parse('fin juin 2026'),
            "parse() doit retourner null pour 'fin juin 2026' (pas un token date valide)"
        );

        $this->assertNull(
            $this->parser->parse('TBD'),
            "parse() doit retourner null pour 'TBD'"
        );
    }

    /**
     * Test parse-10 — Chaîne avec espaces parasites → null OU date selon contenu.
     *
     * parse() fait un trim() en entrée : "  2026-05-31  " doit être parsé.
     * Cela couvre le cas où un scraper insère des espaces parasites.
     */
    public function testParse_EspacesParasites_SontIgnores(): void
    {
        $result = $this->parser->parse('  2026-05-31  ');

        $this->assertNotNull(
            $result,
            "parse() doit ignorer les espaces parasites (trim en début de méthode)"
        );
        $this->assertSame('2026-05-31', $result->format('Y-m-d'));
    }

    /**
     * TEST FONDAMENTAL ADR-0024 — Deux formats différents pour la même date → même résultat.
     *
     * C'est le cas central de l'ADR-0024 : "31/05/2026" et "31 mai 2026" représentent
     * la même date mais sous des formats différents.
     * AVANT ADR-0024 : clés de contenu différentes → doublon non détecté.
     * APRÈS ADR-0024  : les deux sont parsés en "2026-05-31" → même clé → doublon détecté.
     *
     * Ce test vérifie que parse() produit le même résultat Y-m-d pour les deux formats.
     * La dédup effective est testée dans ScrapedResourcePersisterDedupTest.
     */
    public function testParse_MemeDate_SousFormatsDifferents_ProduisantMemeResultat(): void
    {
        // "31/05/2026" (format français court)
        $dateFormatCourt = $this->parser->parse('31/05/2026');
        // "31 mai 2026" (format français long)
        $dateFormatLong  = $this->parser->parse('31 mai 2026');

        // Les deux doivent être non nulles
        $this->assertNotNull($dateFormatCourt, "'31/05/2026' doit être parsable");
        $this->assertNotNull($dateFormatLong,  "'31 mai 2026' doit être parsable");

        // Et produire la même représentation canonique Y-m-d
        $this->assertSame(
            $dateFormatCourt->format('Y-m-d'),
            $dateFormatLong->format('Y-m-d'),
            "Les formats '31/05/2026' et '31 mai 2026' doivent produire la même date canonique "
            . "(base de la déduplication cross-sources décrite dans ADR-0024)"
        );

        // La date canonique attendue est 2026-05-31
        $this->assertSame(
            '2026-05-31',
            $dateFormatCourt->format('Y-m-d'),
            "La date canonique doit être 2026-05-31"
        );
    }

    // =========================================================================
    // SECTION 2 — Tests de extractFromText() (comportement anti-fallback)
    //
    // extractFromText() scanne du texte libre pour y trouver une deadline.
    // Elle exige un mot-cue ("jusqu'au", "date limite"...) avant la date.
    // Sans cue, retourne null pour éviter les archivages prématurés.
    // =========================================================================

    /**
     * Test extract-1 — Texte AVEC mot-cue → la date doit être extraite.
     *
     * Cas représentatif : "Candidatures jusqu'au 31 mai 2026."
     * Le cue "jusqu'au" est dans DEADLINE_CUES, la date "31 mai 2026" est
     * immédiatement après → doit retourner 2026-05-31 à minuit.
     */
    public function testExtractFromText_AvecCue_RetourneLaDate(): void
    {
        $text = "Résidence artistique 2026. Candidatures jusqu'au 31 mai 2026. Envoyez votre dossier complet.";

        $result = $this->parser->extractFromText($text);

        $this->assertNotNull(
            $result,
            "extractFromText() doit retourner une date quand un cue de deadline est présent"
        );
        $this->assertSame(
            '2026-05-31',
            $result->format('Y-m-d'),
            "La date extraite doit être 2026-05-31"
        );
    }

    /**
     * Test extract-2 — Texte SANS mot-cue → doit retourner null (PAS de fallback).
     *
     * Cas problématique historique : "Lauréats de mai 2026" ou
     * "Découvrez le palmarès de l'Aide à la création - Mai 2026".
     * Ces textes contiennent des dates mais PAS de mot-cue de deadline.
     * L'ancien code retournait une date (faux positif) → archivage prématuré.
     * Le nouveau code doit retourner null → resource non archivable auto.
     */
    public function testExtractFromText_SansCue_RetourneNull(): void
    {
        $text = "Découvrez le palmarès de l'Aide à la création - Mai 2026. Retrouvez les lauréats sélectionnés.";

        $result = $this->parser->extractFromText($text);

        $this->assertNull(
            $result,
            "extractFromText() DOIT retourner null quand aucun mot-cue de deadline n'est présent. "
            . "Un faux deadline_date provoque un archivage prématuré qui masque la ressource à la modération."
        );
    }

    /**
     * Test extract-3 — Texte vide → null immédiat (cas trivial).
     */
    public function testExtractFromText_TexteVide_RetourneNull(): void
    {
        $this->assertNull($this->parser->extractFromText(''));
        $this->assertNull($this->parser->extractFromText('   '));
    }

    /**
     * Test extract-4 — Variante ISO avec cue "date limite" → doit fonctionner.
     */
    public function testExtractFromText_AvecCueDateLimiteEtIso_RetourneLaDate(): void
    {
        $text = "Appel à projets ouvert. Date limite de candidature : 2026-09-30. Bonne chance.";

        $result = $this->parser->extractFromText($text);

        $this->assertNotNull($result);
        $this->assertSame('2026-09-30', $result->format('Y-m-d'));
    }

    /**
     * Test extract-5 — Date mentionnée comme date d'événement passé → null (pas un cue).
     *
     * "Prix remis le 15 juin 2026" n'est pas une deadline de candidature.
     * Sans cue, ces dates doivent être ignorées.
     */
    public function testExtractFromText_DateEvenementSansCue_RetourneNull(): void
    {
        $text = "Prix remis le 15 juin 2026 lors de la cérémonie annuelle à Paris.";

        $result = $this->parser->extractFromText($text);

        $this->assertNull(
            $result,
            "Une date d'événement sans cue de deadline ne doit PAS être retenue comme deadline_date"
        );
    }

    /** WordPress remplace l'apostrophe droite (') par la courbe (’) : même lecture. */
    public function testExtractFromText_ApostropheCourbe_RetourneLaDate(): void
    {
        $this->assertSame(
            '2026-09-30',
            $this->parser->extractFromText('Dossiers ouverts jusqu’au 30 septembre 2026.')?->format('Y-m-d')
        );
    }

    /**
     * Le mot-clé (« jusqu'au », « date limite »…) ne vaut que pour SA phrase : la date d'une
     * exposition annoncée juste après n'est pas une date limite.
     */
    #[TestWith(["Appel à projets. Candidatures jusqu'au 15 mars. Exposition le 3 juin 2027."], 'date limite sans année')]
    #[TestWith(['Bourse ouverte. Date limite : voir le site. Concert le 3 juin 2027.'], 'date limite absente')]
    #[TestWith(['En ligne.Date limite : voir le site.Concert le 3 juin 2027.'], 'paragraphes collés')]
    #[TestWith(['Aide ; date limite : voir le site ;concert le 3 juin 2027.'], 'liste collée')]
    #[TestWith(['Aide. Attention à la date limite (voir le site.) Concert le 3 juin 2027.'], 'parenthèse')]
    public function testExtractFromText_CueDUnePhrasePrecedente_RetourneNull(string $text): void
    {
        $this->assertNull($this->parser->extractFromText($text));
    }

    /** Un point au milieu d'une adresse ou d'un nombre ne coupe pas la phrase en deux. */
    #[TestWith(["Date limite d'envoi à contact@exemple.fr : 30 septembre 2026."], 'adresse e-mail')]
    #[TestWith(['Appel ouvert. Date limite sur exemple.fr/appel?langue=fr : 30 septembre 2026.'], 'adresse de page')]
    #[TestWith(['Date limite (budget de 1.500 euros maximum) : 30 septembre 2026.'], 'nombre')]
    public function testExtractFromText_PointHorsFinDePhrase_RetourneLaDate(string $text): void
    {
        $this->assertSame('2026-09-30', $this->parser->extractFromText($text)?->format('Y-m-d'));
    }

    /**
     * Une annonce longue, pleine d'accents : la date limite est lue quelle que soit
     * sa place dans le texte, et la date d'un concert n'est pas prise pour elle,
     * même quand le mot « échéance » la suit.
     *
     * @param int $sentences Nombre de phrases accentuées placées avant la date
     */
    #[TestWith([0], 'date en tête')]
    #[TestWith([3], 'après 3 phrases')]
    #[TestWith([10], 'après 10 phrases')]
    public function testExtractFromText_LongTexteAccentue(int $sentences): void
    {
        $before = str_repeat(
            'La Région lance un appel à résidences dédié aux artistes caribéens émergents, '
            . 'hébergés à Pointe-à-Pitre et accompagnés par une équipe expérimentée. ',
            $sentences
        );

        $this->assertSame(
            '2026-09-30',
            $this->parser->extractFromText(
                $before . 'Date limite de candidature : 30 septembre 2026. Dossier en ligne.'
            )?->format('Y-m-d')
        );
        $this->assertNull($this->parser->extractFromText(
            $before . 'Concert le 15 octobre 2026 à Basse-Terre, échéance importante pour la scène locale.'
        ));
    }

    // =========================================================================
    // SECTION 3 — Borne de plausibilité : quelles années sont lues ?
    //
    // Trop large, une faute d'extraction (« 2020 », « 2099 ») devient une deadline.
    // Trop étroite, une offre close perd sa date et revient comme une offre ouverte.
    // =========================================================================

    /**
     * Les deux bords de la borne, à des dates de lecture choisies.
     *
     * @param string      $now      Date et heure de la lecture
     * @param string      $raw      Deadline telle que la source l'écrit
     * @param string|null $expected Date lue (Y-m-d), ou null si elle est refusée
     */
    #[TestWith(['2026-12-31 23:59:59', '15/12/2026', '2026-12-15'], 'la veille du Nouvel An')]
    #[TestWith(['2027-01-01 00:00:00', '15/12/2026', '2026-12-15'], 'le 1er janvier, panne du 01/01/2027')]
    #[TestWith(['2027-01-01 00:00:00', '31 décembre 2026', '2026-12-31'], 'close la veille, format long')]
    #[TestWith(['2027-12-31 23:59:59', '2026-01-10', '2026-01-10'], 'toute l\'année précédente, jusqu\'au bout')]
    #[TestWith(['2028-01-01 00:00:00', '15/12/2026', null], 'deux ans plus tôt')]
    #[TestWith(['2026-07-06 12:00:00', '31/05/2020', null], 'année aberrante, bug d\'origine')]
    #[TestWith(['2026-07-06 12:00:00', '31/12/2029', '2029-12-31'], 'trois ans plus tard')]
    #[TestWith(['2026-07-06 12:00:00', '01/01/2030', null], 'quatre ans plus tard')]
    #[TestWith(['2026-07-06 12:00:00', '31/05/2099', null], 'siècle aberrant')]
    public function testParse_BorneDePlausibilite(string $now, string $raw, ?string $expected): void
    {
        $this->assertSame($expected, self::parserOn($now)->parse($raw)?->format('Y-m-d'));
    }

    /**
     * Même règle dans un texte libre : c'est par là que passent les flux RSS. Une
     * date refusée ici laisse l'offre sans aucune date, même en toutes lettres.
     */
    public function testExtractFromText_DeadlineDeLAnneePrecedente_EstLueEnJanvier(): void
    {
        $text = 'Résidence d\'hiver. Date limite de candidature : 15 décembre 2026. Dossier en ligne.';

        $this->assertSame(
            '2026-12-15',
            self::parserOn('2027-01-02 08:00:00')->extractFromText($text)?->format('Y-m-d')
        );
    }

    /**
     * L'annonce rappelle l'édition passée, puis donne la nouvelle date : c'est la
     * nouvelle qui compte, sinon une offre ouverte serait archivée.
     */
    public function testExtractFromText_DeuxEditions_LaPlusRecenteLEmporte(): void
    {
        $text = 'L\'an dernier, dépôt avant le 30 juin 2026. Cette année, dépôt avant le 30 avril 2027.';

        $this->assertSame(
            '2027-04-30',
            self::parserOn('2027-01-02 08:00:00')->extractFromText($text)?->format('Y-m-d')
        );
    }

    /** Sans horloge fournie, le service prend l'année réelle. */
    public function testParse_SansHorloge_UtiliseLAnneeReelle(): void
    {
        $previousYear = (int) (new \DateTimeImmutable())->format('Y') - 1;

        $this->assertSame(
            "$previousYear-12-15",
            (new DeadlineParserService())->parse("15/12/$previousYear")?->format('Y-m-d')
        );
    }

    // =========================================================================
    // SECTION 4 — isUpcoming() : la date limite est-elle encore à venir ?
    //
    // Décide si une offre archivée revient dans « À vérifier ». Le jour est celui de
    // Paris, comme pour l'archivage automatique : le serveur, lui, est à l'heure UTC.
    // =========================================================================

    #[TestWith(['2027-01-01 12:00 UTC', '2026-12-31', false], 'close la veille')]
    #[TestWith(['2027-01-01 12:00 UTC', '2027-01-01', true], 'dernier jour')]
    #[TestWith(['2027-01-01 12:00 UTC', '2027-01-02', true], 'le lendemain')]
    #[TestWith(['2027-01-01 22:59 UTC', '2027-01-01', true], 'dernier jour, 23 h 59 à Paris')]
    #[TestWith(['2027-01-01 23:00 UTC', '2027-01-01', false], 'minuit à Paris, encore la veille en UTC')]
    public function testIsUpcoming_LeDernierJourCompte(string $now, string $deadline, bool $expected): void
    {
        $this->assertSame($expected, self::parserOn($now)->isUpcoming(new \DateTimeImmutable($deadline)));
    }
}
