<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\SpectrePiste as SpectrePisteModele;

/**
 * ARCHI-L3 § conventions.structure_des_services_de_L3 — RG-08 cote ECRITURE :
 * remplacement du spectre d'une piste (PUT), appel a PublicationCouverture
 * APRES COMMIT.
 *
 * EXCEPTION NOMMEE (standards.suppression_physique) : le remplacement
 * supprime PHYSIQUEMENT les lignes retirees de suivi.spectre_piste — ce sont
 * des lignes de PARAMETRAGE d'un ensemble, pas des faits commerciaux
 * historises (RG-22 nomme limitativement pistes, activites, devis,
 * evaluations).
 */
class SpectrePiste
{
    public function __construct(private readonly PublicationCouverture $publicationCouverture) {}

    /**
     * @param  list<array{fonction_decisionnelle_id: int, contact_id: ?int, poids: int}>  $lignes
     */
    public function remplacer(Piste $piste, array $lignes, Utilisateur $auteur): void
    {
        $this->validerLignes($piste->tiers_id, $lignes);

        DB::transaction(function () use ($piste, $lignes, $auteur): void {
            SpectrePisteModele::query()->where('piste_id', $piste->getKey())->delete();

            foreach ($lignes as $ligne) {
                SpectrePisteModele::query()->create([
                    'filiale_id' => $piste->filiale_id,
                    'piste_id' => $piste->getKey(),
                    'fonction_decisionnelle_id' => $ligne['fonction_decisionnelle_id'],
                    'contact_id' => $ligne['contact_id'] ?? null,
                    'poids' => $ligne['poids'],
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            }
        });

        // Hors de la transaction : l'evenement part APRES COMMIT
        // (conventions.structure_des_services_de_L2).
        $this->publicationCouverture->publierPour($piste->getKey(), $piste->filiale_id, $auteur->getKey());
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
                throw new DonneeInvalideMetier('contact_hors_tiers', 'Ce contact n\'appartient pas au tiers de la piste.');
            }
        }
    }
}
