<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_detail_evaluation » —
 * docs/schema-donnees.md ligne 569. EF-P4.4 : une option retenue par
 * critere, et les points correspondants.
 *
 * points est une COPIE des points de l'option au moment de l'evaluation
 * (second filet). AUCUNE CONTRAINTE DE BASE ne verifie que critere_id et
 * option_id appartiennent a la grille de l'evaluation : contrainte de
 * CHEMIN, portee par Pilotage\Services\Evaluation (mission separee).
 *
 * AUCUNE SUPPRESSION PHYSIQUE (RG-P20, le detail suit son evaluation).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $evaluation_id
 * @property int $critere_id
 * @property int $option_id
 * @property int $points
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class DetailEvaluation extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_detail_evaluation';

    protected $fillable = [
        'filiale_id',
        'evaluation_id',
        'critere_id',
        'option_id',
        'points',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
        ];
    }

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
     * @return BelongsTo<Evaluation, $this>
     */
    public function evaluation(): BelongsTo
    {
        return $this->belongsTo(Evaluation::class, 'evaluation_id');
    }

    /**
     * @return BelongsTo<CritereScoring, $this>
     */
    public function critere(): BelongsTo
    {
        return $this->belongsTo(CritereScoring::class, 'critere_id');
    }

    /**
     * @return BelongsTo<OptionCritere, $this>
     */
    public function option(): BelongsTo
    {
        return $this->belongsTo(OptionCritere::class, 'option_id');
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
