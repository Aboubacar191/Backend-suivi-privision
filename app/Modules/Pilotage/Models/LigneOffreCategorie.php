<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_ligne_offre_categorie » —
 * docs/schema-donnees.md ligne 539. EF-P2.2 (Should) : rattachement d'une
 * ligne d'offre a une ou plusieurs categories de solutions du CRM, pour
 * PROPOSER automatiquement la ligne d'offre d'une piste (RG-P02).
 *
 * core_categorie_solution est la table PIVOT entre ce qui est INSTALLE
 * (suivi) et ce qui est VENDU (pilotage) : les deux pointent vers core,
 * jamais l'un vers l'autre (regle 1 de CLAUDE.md).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $ligne_offre_id
 * @property int $categorie_solution_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class LigneOffreCategorie extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_ligne_offre_categorie';

    protected $fillable = [
        'filiale_id',
        'ligne_offre_id',
        'categorie_solution_id',
        'created_by',
        'updated_by',
    ];

    /**
     * ARCHI-L5 § conventions.nature_de_cloisonnement_des_onze_tables_de_L5.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<LigneOffre, $this>
     */
    public function ligneOffre(): BelongsTo
    {
        return $this->belongsTo(LigneOffre::class, 'ligne_offre_id');
    }

    /**
     * @return BelongsTo<CategorieSolution, $this>
     */
    public function categorieSolution(): BelongsTo
    {
        return $this->belongsTo(CategorieSolution::class, 'categorie_solution_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function createur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'created_by');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function modificateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'updated_by');
    }
}
