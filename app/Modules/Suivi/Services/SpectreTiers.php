<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\SpectreDecision;

/**
 * ARCHI-L3 § conventions.structure_des_services_de_L3 — spectre de
 * REFERENCE du tiers (PUT). N'EMET AUCUN EVENEMENT : le spectre du tiers
 * n'est pas celui d'une piste et ne change aucune couverture DEJA COPIEE
 * (RG-08, « ajustable sans impact sur le tiers » et reciproquement).
 *
 * Meme exception nommee que Suivi\Services\SpectrePiste sur la suppression
 * physique des lignes retirees (standards.suppression_physique).
 */
class SpectreTiers
{
    /**
     * @param  list<array{fonction_decisionnelle_id: int, contact_id: ?int, poids: int}>  $lignes
     */
    public function remplacer(Tiers $tiers, array $lignes, Utilisateur $auteur): void
    {
        $this->validerLignes($tiers->getKey(), $lignes);

        DB::transaction(function () use ($tiers, $lignes, $auteur): void {
            SpectreDecision::query()->where('tiers_id', $tiers->getKey())->delete();

            foreach ($lignes as $ligne) {
                SpectreDecision::query()->create([
                    'filiale_id' => $tiers->filiale_id,
                    'tiers_id' => $tiers->getKey(),
                    'fonction_decisionnelle_id' => $ligne['fonction_decisionnelle_id'],
                    'contact_id' => $ligne['contact_id'] ?? null,
                    'poids' => $ligne['poids'],
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            }
        });
    }

    /**
     * @param  list<array{fonction_decisionnelle_id: int, contact_id: ?int, poids: int}>  $lignes
     */
    private function validerLignes(int $tiersId, array $lignes): void
    {
        foreach ($lignes as $ligne) {
            if ($ligne['poids'] < 0 || $ligne['poids'] > 4) {
                throw new DonneeInvalideMetier('poids_hors_bornes', 'Le poids d\'un decideur doit etre compris entre 0 et 4 (RG-07).');
            }

            $contactId = $ligne['contact_id'] ?? null;

            if ($contactId !== null && ! Contact::query()->where('id', $contactId)->where('tiers_id', $tiersId)->exists()) {
                throw new DonneeInvalideMetier('contact_hors_tiers', 'Ce contact n\'appartient pas a ce tiers.');
            }
        }
    }
}
