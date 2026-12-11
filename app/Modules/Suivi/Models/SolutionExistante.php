<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\SolutionExistanteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\CategorieSolution;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Concerns\AccessibleParTiersCommercial;

/**
 * ARCHI-L3 § modele_donnees « suivi_solution_existante » —
 * docs/schema-donnees.md lignes 498-499. Solutions EN PLACE chez le tiers, a
 * ne jamais confondre avec core_piste_categorie_solution (ce qui est VISE).
 *
 * AMB-L3-02 : CLOSE — GET /suivi/tiers/{id}/environnement (API-L3 tag
 * Environnement, mission dev-backend du 2026-10-07) publie la LECTURE ;
 * POST /suivi/tiers/{id}/environnement (meme tag, meme jour, bouton
 * « Ajouter une solution » du frontend) publie la CREATION. Aucun
 * PATCH/DELETE n'est publie : mission ulterieure separee.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property int $categorie_solution_id
 * @property string|null $detail
 * @property Carbon|null $date_acquisition
 * @property string|null $fournisseur
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class SolutionExistante extends Model
{
    use AccessibleParTiersCommercial;
    use AppartientAFiliale;

    /** @use HasFactory<SolutionExistanteFactory> */
    use HasFactory;

    protected $table = 'suivi_solution_existante';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'categorie_solution_id',
        'detail',
        'date_acquisition',
        'fournisseur',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_acquisition' => 'date',
        ];
    }

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): SolutionExistanteFactory
    {
        return SolutionExistanteFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Tiers, $this>
     */
    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class, 'tiers_id');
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
