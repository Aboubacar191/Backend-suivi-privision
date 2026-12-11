<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * ARCHI-L1-ADDENDUM § seuils_qualite.occurrences_de_filialesAutorisees_dans_les_policies,
 * conventions.strategie_tests.test_d_architecture_1 — « Aucune occurrence de
 * filialesAutorisees( dans app/Modules/*Policies/. Ecrit comme test Pest
 * (parcours des fichiers), pour qu'il tourne dans php artisan test et pas
 * seulement dans un grep de revue. »
 *
 * EXCEPTION UNIQUE ET NOMMEE : Modules\Core\Policies\Concerns\VerifiePerimetre
 * ::dansLePerimetre() — ADR-L1-11 point (7) demande explicitement de
 * l'AJOUTER (deux nouvelles methodes) SANS la renommer ni la modifier. Cette
 * methode sert les Policies de STRUCTURE (Filiale, ModuleFiliale...), pour
 * lesquelles filialesAutorisees() est precisement l'ensemble CORRECT
 * (standards.nature_de_cloisonnement_d_un_modele : Structure ->
 * filialesAutorisees(), Commerciale -> perimetreCommercial()). L'interdiction
 * de standards.forme_imposee_des_policies_commerciales vise les Policies
 * COMMERCIALES (L2+, aucune n'existe encore en L1) : leurs branches ne
 * doivent JAMAIS lire filialesAutorisees(), directement ou via un helper.
 *
 * Cette exception est DOCUMENTEE et NOMMEE (pas une echappatoire generique) :
 * toute AUTRE occurrence, dans N'IMPORTE QUEL fichier de N'IMPORTE QUEL
 * module sous Policies/, fait echouer ce test.
 */
class AucunAppelFilialesAutoriseesDansPoliciesTest extends TestCase
{
    private const FICHIER_EXCEPTE = 'app/Modules/Core/Policies/Concerns/VerifiePerimetre.php';

    public function test_aucune_policy_commerciale_ne_lit_filiales_autorisees_hors_exception_nommee(): void
    {
        $racine = dirname(__DIR__, 3);
        $violations = [];

        foreach ($this->fichiersDePolicies($racine) as $fichier) {
            $cheminRelatif = str_replace('\\', '/', substr($fichier->getPathname(), strlen($racine) + 1));

            if ($cheminRelatif === self::FICHIER_EXCEPTE) {
                continue;
            }

            $contenu = file_get_contents($fichier->getPathname());

            if ($contenu === false) {
                continue;
            }

            $codeSansCommentaires = '';
            foreach (token_get_all($contenu) as $jeton) {
                if (is_array($jeton) && in_array($jeton[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    continue;
                }
                $codeSansCommentaires .= is_array($jeton) ? $jeton[1] : $jeton;
            }

            if (str_contains($codeSansCommentaires, 'filialesAutorisees(')) {
                $violations[] = $cheminRelatif;
            }
        }

        $this->assertSame(
            [],
            $violations,
            "Occurrence(s) de filialesAutorisees( trouvee(s) hors de l'exception nommee (VerifiePerimetre::dansLePerimetre) :\n".implode("\n", $violations)
        );
    }

    /**
     * @return list<SplFileInfo>
     */
    private function fichiersDePolicies(string $racine): array
    {
        $fichiers = [];

        foreach (glob($racine.'/app/Modules/*', GLOB_ONLYDIR) ?: [] as $module) {
            $dossierPolicies = $module.'/Policies';

            if (! is_dir($dossierPolicies)) {
                continue;
            }

            $iterateur = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dossierPolicies, RecursiveDirectoryIterator::SKIP_DOTS)
            );

            foreach ($iterateur as $fichier) {
                /** @var SplFileInfo $fichier */
                if ($fichier->getExtension() === 'php') {
                    $fichiers[] = $fichier;
                }
            }
        }

        return $fichiers;
    }
}
