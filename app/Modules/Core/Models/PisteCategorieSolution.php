<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core_piste_categorie_solution » —
 * docs/schema-donnees.md lignes 275-303. EF-7.8.
 *
 * ELLE VIT DANS core, PAS DANS suivi : pilotage doit la lire pour proposer
 * la ligne d'offre (EF-P2.2, EF-P2.3), et pilotage ne reference jamais
 * suivi (regle 1 de CLAUDE.md).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property int $categorie_solution_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class PisteCategorieSolution extends Model
{
    use AppartientAFiliale;

    protected $table = 'core_piste_categorie_solution';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'categorie_solution_id',
        'created_by',
        'updated_by',
    ];

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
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
     * @return BelongsTo<Piste, $this>
     */
    public function piste(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_id');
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
