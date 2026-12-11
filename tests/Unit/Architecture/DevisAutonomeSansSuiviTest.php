<?php

namespace Tests\Unit\Architecture;

use PHPUnit\Framework\TestCase;

/**
 * ARCHI-L2 § ADR-L2-05 — « core ne lit JAMAIS suivi_ligne_devis, dans
 * aucune configuration. » C'est ce qui rend l'installation « Pilocom seul »
 * possible (EF-P1.6) : core_devis se suffit a lui-meme, en-tete et totaux
 * SAISIS, jamais recalcules a la lecture. Complement CIBLE au test generique
 * IsolationSuiviPilotageTest (qui cherche 'Modules\Suivi' et les motifs
 * 'suivi\.xxx') : verifie explicitement l'ABSENCE de la chaine
 * 'ligne_devis' elle-meme dans le code de core lie au devis.
 *
 * NOTE DE PORTEE (rapport de livraison) — ARCHI-L2 demande aussi un test
 * d'INTEGRATION migrant reellement ['core','pilotage'] seuls sur une base
 * vierge et deroulant le cycle complet du devis. Ce test-la exige une base
 * de test DEDIEE (hors de crm_pilocom_test, partagee par toute la suite) et
 * donc une configuration .env supplementaire — explicitement hors
 * perimetre de cette mission (« ne touche pas .env »). Ce test-ci verifie
 * la propriete la plus determinante (aucune lecture de suivi_ligne_devis)
 * au niveau du CODE ; le test d'integration complet est signale comme
 * ambiguite/reste-a-faire pour l'ingenieur-devops (base ephemere dediee).
 */
class DevisAutonomeSansSuiviTest extends TestCase
{
    /**
     * @return list<string>
     */
    private function fichiersLiesAuDevis(): array
    {
        $racine = dirname(__DIR__, 3);

        return array_values(array_filter([
            $racine.'/app/Modules/Core/Models/Devis.php',
            $racine.'/app/Modules/Core/Services/EmissionDevis.php',
            $racine.'/app/Modules/Core/Services/ReponseDevis.php',
            $racine.'/app/Modules/Core/Services/TransitionStatutDevis.php',
        ], 'file_exists'));
    }

    public function test_aucun_fichier_core_lie_au_devis_ne_mentionne_ligne_devis(): void
    {
        $fichiers = $this->fichiersLiesAuDevis();
        $violations = [];

        foreach ($fichiers as $fichier) {
            $contenu = file_get_contents($fichier);

            // Hors commentaires/docblocs : ces memes fichiers CITENT la
            // regle (« core ne lit jamais suivi_ligne_devis ») pour
            // l'expliquer, ce qui serait sinon un faux positif.
            if ($contenu !== false && str_contains($this->codeSansCommentaires($contenu), 'ligne_devis')) {
                $violations[] = basename($fichier);
            }
        }

        $this->assertSame([], $violations, "Reference a ligne_devis trouvee (ADR-L2-05) :\n".implode("\n", $violations));
        $this->assertNotEmpty($fichiers, 'Aucun fichier examine : le test ne verifie rien.');
    }

    private function codeSansCommentaires(string $contenu): string
    {
        $code = '';

        foreach (token_get_all($contenu) as $jeton) {
            if (is_array($jeton)) {
                if ($jeton[0] === T_COMMENT || $jeton[0] === T_DOC_COMMENT) {
                    continue;
                }

                $code .= $jeton[1];

                continue;
            }

            $code .= $jeton;
        }

        return $code;
    }
}
