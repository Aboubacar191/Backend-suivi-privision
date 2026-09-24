<?php

namespace Tests\Feature\Core;

use Modules\Core\Services\EcritureExportXlsx;
use OpenSpout\Common\Entity\Cell\NumericCell;
use RuntimeException;
use Tests\TestCase;

/**
 * ADR-L7-04 fichier_temporaire — openspout assemble une archive ZIP dans
 * sys_get_temp_dir() (repertoire root nomme uniqid('xlsx', true), MESURE
 * dans vendor/openspout/openspout/src/Writer/XLSX/Helper/
 * FileSystemHelper.php ligne 718). Modules\Core\Services\EcritureExportXlsx
 * DOIT le supprimer A LA FIN DE CHAQUE EXPORT, Y COMPRIS EN CAS D'ERREUR
 * (bloc finally) : verifie ICI en comptant les entrees 'xlsx*' du
 * repertoire temporaire systeme AVANT/APRES un export normal ET un export
 * INTERROMPU (exception levee pendant l'iteration des lignes).
 *
 * AUCUNE BASE DE DONNEES ICI : ce service n'en connait aucune, le test
 * n'utilise donc pas RefreshDatabase.
 */
class ExportRepertoireTemporaireTest extends TestCase
{
    public function test_export_normal_ne_laisse_aucun_fragment_dans_le_repertoire_temporaire(): void
    {
        $avant = $this->comptEntreesXlsxTemporaires();

        $service = new EcritureExportXlsx;
        $reponse = $service->flux('test-normal.xlsx', ['colonne'], [[new NumericCell(1)]]);

        ob_start();
        $reponse->sendContent();
        ob_end_clean();

        $apres = $this->comptEntreesXlsxTemporaires();

        $this->assertSame($avant, $apres);
    }

    public function test_export_interrompu_ne_laisse_aucun_fragment_dans_le_repertoire_temporaire(): void
    {
        $avant = $this->comptEntreesXlsxTemporaires();

        $service = new EcritureExportXlsx;

        $lignesInterrompues = (function (): iterable {
            yield [new NumericCell(1)];

            // SIMULE UN EXPORT INTERROMPU (panne SGBD en cours d'iteration,
            // par exemple) : l'exception doit traverser le callback de
            // streamDownload() ET LAISSER LE BLOC finally NETTOYER quand
            // meme (ADR-L7-04, c'est le point precis que ce test prouve).
            throw new RuntimeException('export interrompu (simulation de test)');
        })();

        $reponse = $service->flux('test-interrompu.xlsx', ['colonne'], $lignesInterrompues);

        ob_start();

        try {
            $reponse->sendContent();
            $this->fail('L\'exception simulee aurait du traverser sendContent().');
        } catch (RuntimeException) {
            // ATTENDU.
        } finally {
            ob_end_clean();
        }

        $apres = $this->comptEntreesXlsxTemporaires();

        $this->assertSame($avant, $apres);
    }

    private function comptEntreesXlsxTemporaires(): int
    {
        $entrees = glob(sys_get_temp_dir().DIRECTORY_SEPARATOR.'xlsx*');

        return $entrees === false ? 0 : count($entrees);
    }
}
