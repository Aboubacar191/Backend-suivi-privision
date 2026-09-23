<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Modules\Core\Models\Devis;

abstract class TestCase extends BaseTestCase
{
    /**
     * ARCHI-L4-ADDENDUM § seuils_qualite.ecritures_de_suivi_sur_core_devis_hors_liste_fermee
     * — CTRL-L4-B. Garde DYNAMIQUE sur l'evenement Eloquent 'saving' de
     * core.devis, enregistree ici, point d'entree UNIQUE de toute la suite
     * (tests/Pest.php lie chaque test de Feature a cette classe).
     *
     * POURQUOI 'saving' ET getDirty(), PAS UN GREP : un grep ne voit que la
     * SYNTAXE d'ecriture (create(), save()...) ; getDirty() voit L'EFFET
     * reel — les colonnes REELLEMENT modifiees, quel que soit le chemin
     * emprunte (create, update, fill, setAttribute, affectation directe).
     *
     * ATTRIBUTION DU MODULE ECRIVAIN : la PREMIERE frame de la pile d'appel
     * dont la classe commence par 'Modules\' est le service qui TIENT LA
     * PLUME au moment de l'ecriture — pas celui qui l'a demandee. Un appel
     * de suivi vers un service de core (ex. Suivi\VersionDevis appelant
     * Core\ServiceDevis::creerVersion()) est ainsi correctement attribue a
     * CORE : c'est exactement la regle que ce controle doit mesurer.
     *
     * COLONNES D'AUDIT : updated_by et updated_at ACCOMPAGNENT une ecriture
     * autorisee, elles n'en CONSTITUENT pas une
     * (ARCHI-L4-ADDENDUM standards.qui_ecrit_dans_une_table_de_core.colonnes_d_audit).
     * Elles figurent dans la liste autorisee pour cette seule raison.
     */
    protected function setUp(): void
    {
        parent::setUp();

        Devis::saving(function (Devis $devis): void {
            $frame = $this->premiereFrameDeModule();

            if ($frame === null || ! str_starts_with($frame['class'], 'Modules\\Suivi\\')) {
                return;
            }

            $colonnesAutoriseesSuivi = [
                'total_ht',
                'total_tva',
                'total_ttc',
                'total_recurrent_mensuel_ht',
                'remise_globale',
                'numero',
                'statut',
                'pdf_path',
                'updated_by',
                'updated_at',
            ];

            $colonnesEcrites = array_keys($devis->getDirty());
            $colonnesFautives = array_values(array_diff($colonnesEcrites, $colonnesAutoriseesSuivi));

            if ($colonnesFautives !== []) {
                $liste = implode(', ', $colonnesFautives);
                $origine = ($frame['file'] ?? 'fichier inconnu').':'.($frame['line'] ?? '?');

                self::fail(
                    'CTRL-L4-B (ARCHI-L4-ADDENDUM seuils_qualite.ecritures_de_suivi_sur_core_devis_hors_liste_fermee) : '.
                    "{$frame['class']} ecrit sur core.devis des colonnes hors de la liste fermee d'ARCHI-L4 : ".
                    "{$liste} (appel depuis {$origine})."
                );
            }
        });
    }

    /**
     * Remonte la pile d'appel courante et rend la PREMIERE frame dont la
     * classe appartient a un namespace 'Modules\' — c'est-a-dire le service
     * applicatif le plus proche de l'ecriture en cours, celui qui l'a
     * effectivement emise.
     *
     * FICHIER ET LIGNE : debug_backtrace rend, pour une frame donnee, le
     * fichier et la ligne D'OU CETTE FRAME A ETE APPELEE (pas d'ou son
     * propre code s'execute). Pour pointer sur la ligne d'ORIGINE de
     * l'ecriture — a l'INTERIEUR du service fautif, pas dans le framework
     * qui a invoque sa closure — on rend le fichier/ligne de la frame
     * PRECEDENTE dans l'iteration (plus imbriquee), qui est l'appel emis
     * DEPUIS le code du service trouve (typiquement Devis::query()->create()
     * ou ->save()).
     *
     * @return array{class: string, file: string|null, line: int|null}|null
     */
    private function premiereFrameDeModule(): ?array
    {
        $pile = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
        $frameAppelee = null;

        foreach ($pile as $frame) {
            $classe = $frame['class'] ?? null;

            if ($classe !== null && str_starts_with($classe, 'Modules\\')) {
                return [
                    'class' => $classe,
                    'file' => $frameAppelee['file'] ?? $frame['file'] ?? null,
                    'line' => $frameAppelee['line'] ?? $frame['line'] ?? null,
                ];
            }

            $frameAppelee = $frame;
        }

        return null;
    }
}
