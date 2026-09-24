<?php

namespace Modules\Core\Services;

use Carbon\Carbon;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\DateTimeCell;
use OpenSpout\Common\Entity\Cell\EmptyCell;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Writer;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * ADR-L7-04, ARCHI-L7 standards.exports.typage_des_cellules — UNIQUE point
 * d'ecriture d'un classeur XLSX du projet, consomme par Modules\Suivi\
 * Services\ExportListe ET Modules\Pilotage\Services\ExportPilotage : le
 * typage des cellules (montant entier, date JJ/MM/AAAA, taux en texte) et le
 * mode de livraison (flux synchrone, aucun fichier persiste) sont
 * calculables SANS connaitre aucune table de suivi ni de pilotage — meme
 * critere qu'ARB-L7-10 pour Modules\Core\Services\DeviseDeConsolidation : un
 * exemplaire dans core, jamais une copie par module vouee a diverger.
 *
 * MODE DE LIVRAISON (ADR-L7-04) : le classeur est ecrit directement sur
 * 'php://output' par le CALLBACK de response()->streamDownload(), qui n'est
 * invoque par Laravel qu'au moment d'ENVOYER la reponse — jamais au moment
 * ou ce service est appele. AUCUN FICHIER N'EST ECRIT dans storage ni dans
 * le webroot. Le plafond de lignes et la journalisation d'audit sont donc
 * TOUJOURS tranches par l'appelant AVANT d'appeler flux() : le premier octet
 * de ce flux est le premier octet reellement transmis au client.
 *
 * REPERTOIRE TEMPORAIRE SYSTEME (fichier_temporaire, ADR-L7-04) : openspout
 * assemble malgre tout une archive ZIP dans sys_get_temp_dir() pour
 * construire les entrees du classeur avant de les recopier sur le flux de
 * sortie. Writer::close() (bloc finally) LE SUPPRIME TOUJOURS, y compris
 * quand l'ecriture des lignes leve une exception — verifie par
 * tests/Feature/Core/ExportRepertoireTemporaireTest.php, qui compte les
 * entrees du repertoire temporaire avant/apres un export normal ET un export
 * interrompu.
 */
final class EcritureExportXlsx
{
    private const string FORMAT_DATE = 'dd/mm/yyyy';

    private static ?Style $styleDate = null;

    /**
     * @param  list<string>  $entetes
     * @param  iterable<list<Cell>>  $lignes  CELLULES DEJA TYPEES par
     *                                        l'appelant (entier/texte/date)
     *                                        via les fabriques ci-dessous —
     *                                        jamais une valeur PHP brute.
     */
    public function flux(string $nomFichier, array $entetes, iterable $lignes): StreamedResponse
    {
        return response()->streamDownload(function () use ($entetes, $lignes): void {
            $writer = new Writer;

            try {
                $writer->openToFile('php://output');
                $writer->addRow(Row::fromValues($entetes));

                foreach ($lignes as $ligne) {
                    $writer->addRow(new Row($ligne));
                }
            } finally {
                // ADR-L7-04 fichier_temporaire — SUPPRIME Y COMPRIS EN CAS
                // D'ERREUR (bloc finally) : Writer::close() delegue a
                // AbstractWorkbookManager::close(), qui appelle
                // deleteFolderRecursively() sur le repertoire temporaire
                // systeme.
                $writer->close();
            }
        }, $nomFichier, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    /**
     * TEXTE : chaines libres ET taux/parts/probabilites a quatre decimales
     * (ARCHI-L7 standards.exports.typage_des_cellules) — une cellule de
     * pourcentage exigerait un flottant, interdit par CLAUDE.md article 6.
     */
    public static function texte(?string $valeur): Cell
    {
        return $valeur === null || $valeur === '' ? new EmptyCell(null) : new StringCell($valeur);
    }

    /**
     * MONTANTS ET EFFECTIFS : cellule NUMERIQUE recevant un int PHP —
     * jamais un float, jamais une chaine (CLAUDE.md article 6).
     */
    public static function entier(?int $valeur): Cell
    {
        return $valeur === null ? new EmptyCell(null) : new NumericCell($valeur);
    }

    public static function booleen(?bool $valeur): Cell
    {
        return $valeur === null ? new EmptyCell(null) : new StringCell($valeur ? 'oui' : 'non');
    }

    /**
     * DATES : cellule DATE, format d'affichage JJ/MM/AAAA (ET-02).
     */
    public static function date(?Carbon $valeur): Cell
    {
        return $valeur === null ? new EmptyCell(null) : new DateTimeCell($valeur->toDateTime(), self::styleDate());
    }

    private static function styleDate(): Style
    {
        return self::$styleDate ??= (new Style)->withFormat(self::FORMAT_DATE);
    }
}
