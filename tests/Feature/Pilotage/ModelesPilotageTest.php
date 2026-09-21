<?php

namespace Tests\Feature\Pilotage;

use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\CritereScoring;
use Modules\Pilotage\Models\DetailEvaluation;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\Evaluation;
use Modules\Pilotage\Models\GrilleScoring;
use Modules\Pilotage\Models\LigneOffre;
use Modules\Pilotage\Models\LigneOffreCategorie;
use Modules\Pilotage\Models\OptionCritere;
use Modules\Pilotage\Models\ProbabiliteHistorique;
use ReflectionMethod;
use Tests\TestCase;

/**
 * ARCHI-L5 § seuils_qualite.modeles_de_L5_declarant_leur_nature,
 * .occurrences_de_float_dans_pilotage. Preuve par reflexion, sans base de
 * donnees : les onze modeles declarent leur nature de cloisonnement DANS
 * LEUR PROPRE CLASSE, utilisent le trait AppartientAFiliale, n'utilisent
 * jamais SoftDeletes, et castent leurs colonnes decimales en 'string'
 * (ADR-L5-01 : jamais 'float', 'double' ni 'decimal:x').
 */
class ModelesPilotageTest extends TestCase
{
    /** @var list<class-string> */
    private const ONZE_MODELES = [
        LigneOffre::class,
        LigneOffreCategorie::class,
        BaremeEntree::class,
        EtapeBareme::class,
        GrilleScoring::class,
        CritereScoring::class,
        OptionCritere::class,
        EntreePipeline::class,
        Evaluation::class,
        DetailEvaluation::class,
        ProbabiliteHistorique::class,
    ];

    /**
     * @var array<class-string, list<string>>
     */
    private const COLONNES_DECIMALES = [
        EtapeBareme::class => ['proba_avec_concurrence', 'proba_sans_concurrence'],
        EntreePipeline::class => ['probabilite_base', 'plafond'],
        ProbabiliteHistorique::class => ['probabilite'],
    ];

    public function test_les_onze_modeles_declarent_nature_cloisonnement_dans_leur_propre_classe(): void
    {
        $violations = [];

        foreach (self::ONZE_MODELES as $modele) {
            $declarante = (new ReflectionMethod($modele, 'natureCloisonnement'))->getDeclaringClass()->getName();

            if ($declarante !== $modele) {
                $violations[] = "{$modele} (declare par {$declarante})";
            }
        }

        $this->assertSame([], $violations, "Modele(s) sans declaration propre :\n".implode("\n", $violations));
    }

    public function test_les_onze_modeles_sont_tous_de_nature_commerciale(): void
    {
        foreach (self::ONZE_MODELES as $modele) {
            $instance = new $modele;

            $this->assertSame(
                NatureCloisonnement::Commerciale,
                $instance->natureCloisonnement(),
                "{$modele} doit etre de nature Commerciale (ARCHI-L5 conventions)."
            );
        }
    }

    public function test_les_onze_modeles_utilisent_le_trait_appartient_a_filiale(): void
    {
        $violations = [];

        foreach (self::ONZE_MODELES as $modele) {
            if (! in_array(AppartientAFiliale::class, class_uses_recursive($modele), true)) {
                $violations[] = $modele;
            }
        }

        $this->assertSame([], $violations, "Modele(s) sans AppartientAFiliale :\n".implode("\n", $violations));
    }

    public function test_aucun_modele_pilotage_nutilise_softdeletes(): void
    {
        $violations = [];

        foreach (self::ONZE_MODELES as $modele) {
            if (in_array(SoftDeletes::class, class_uses_recursive($modele), true)) {
                $violations[] = $modele;
            }
        }

        $this->assertSame([], $violations, "Modele(s) utilisant SoftDeletes :\n".implode("\n", $violations));
    }

    public function test_les_colonnes_decimales_sont_castees_en_string(): void
    {
        $violations = [];

        foreach (self::COLONNES_DECIMALES as $modele => $colonnes) {
            $instance = new $modele;
            $casts = $instance->getCasts();

            foreach ($colonnes as $colonne) {
                $type = $casts[$colonne] ?? null;

                if ($type !== 'string') {
                    $violations[] = "{$modele}::\${$colonne} (cast = ".($type ?? 'absent').')';
                }
            }
        }

        $this->assertSame([], $violations, "Colonne(s) decimale(s) sans cast 'string' :\n".implode("\n", $violations));
    }

    /**
     * ADR-L5-01, seuils_qualite.occurrences_de_float_dans_pilotage. Scan par
     * TOKENISATION (token_get_all), pas par recherche textuelle : les
     * docblocs de ce module CITENT les mots 'float'/'double' pour en
     * INTERDIRE l'usage (ADR-L5-01), un grep brut les signalerait a tort —
     * meme defaut que celui corrige sur IsolationSuiviPilotageTest (P2).
     * Seuls les jetons de CODE (identifiants de type, appels de fonction)
     * sont examines.
     */
    public function test_aucune_occurrence_de_float_double_ou_round_dans_le_module_pilotage(): void
    {
        $racine = dirname(__DIR__, 3).'/app/Modules/Pilotage';
        $violations = [];

        $iterateur = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($racine, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        foreach ($iterateur as $fichier) {
            if ($fichier->getExtension() !== 'php') {
                continue;
            }

            $contenu = file_get_contents($fichier->getPathname());

            if ($contenu === false) {
                continue;
            }

            foreach (token_get_all($contenu) as $jeton) {
                if (! is_array($jeton)) {
                    continue;
                }

                [$type, $texte] = [$jeton[0], $jeton[1]];

                if (in_array($type, [T_COMMENT, T_DOC_COMMENT, T_CONSTANT_ENCAPSED_STRING, T_INLINE_HTML], true)) {
                    continue;
                }

                if ($type === T_STRING && preg_match('/^(float|double|floatval|round)$/i', $texte) === 1) {
                    $violations[] = $fichier->getPathname().' : '.$texte;

                    break;
                }
            }
        }

        $this->assertSame([], $violations, "Occurrence(s) de float/double/round :\n".implode("\n", $violations));
    }
}
