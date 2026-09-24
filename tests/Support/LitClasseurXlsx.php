<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use OpenSpout\Reader\XLSX\Reader;
use Symfony\Component\HttpFoundation\Response;

/**
 * L7e — helper de test PARTAGE ENTRE tests/Feature/Suivi/ExportsHttpTest.php
 * et tests/Feature/Pilotage/ExportsHttpTest.php : extrait le CONTENU REEL
 * d'un classeur XLSX rendu par un export (jamais une recherche dans le code,
 * ARCHI-L7 § tests_des_exports point (3) — « recherche de pdf_path,
 * bon_accord_path et de l'extension .pdf dans le contenu extrait »).
 *
 * ECRIT LE FLUX DANS UN FICHIER TEMPORAIRE DE TEST (openspout\Reader n'ouvre
 * qu'un chemin de fichier, jamais une chaine en memoire) puis LE SUPPRIME
 * IMMEDIATEMENT apres lecture : ce fichier de test n'a rien a voir avec le
 * repertoire temporaire SYSTEME qu'ouvre openspout cote serveur pendant
 * l'ecriture (verifie separement par
 * tests/Feature/Core/ExportRepertoireTemporaireTest.php).
 */
trait LitClasseurXlsx
{
    /**
     * @param  TestResponse<Response>  $reponse
     * @return list<list<null|bool|float|int|string>>
     */
    protected function lignesDuClasseur(TestResponse $reponse): array
    {
        $chemin = sys_get_temp_dir().DIRECTORY_SEPARATOR.'test-export-'.bin2hex(random_bytes(8)).'.xlsx';
        file_put_contents($chemin, $reponse->streamedContent());

        try {
            $reader = new Reader;
            $reader->open($chemin);

            $lignes = [];

            foreach ($reader->getSheetIterator() as $feuille) {
                foreach ($feuille->getRowIterator() as $ligne) {
                    $lignes[] = $ligne->toArray();
                }
            }

            $reader->close();

            return $lignes;
        } finally {
            if (is_file($chemin)) {
                unlink($chemin);
            }
        }
    }

    /**
     * Concatene TOUTES les cellules de TOUTES les lignes en une seule
     * chaine, pour une recherche de sous-chaine EXHAUSTIVE (chemins de
     * fichier, secrets) — ARCHI-L7 § tests_des_exports point (3).
     *
     * @param  TestResponse<Response>  $reponse
     */
    protected function contenuTextuelDuClasseur(TestResponse $reponse): string
    {
        $lignes = $this->lignesDuClasseur($reponse);

        $morceaux = [];

        foreach ($lignes as $ligne) {
            foreach ($ligne as $cellule) {
                if (is_string($cellule)) {
                    $morceaux[] = $cellule;
                }
            }
        }

        return implode(' | ', $morceaux);
    }
}
