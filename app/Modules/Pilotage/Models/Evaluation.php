<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_evaluation » —
 * docs/schema-donnees.md lignes 565-567. EF-P4.4, EF-P4.9, EF-P4.3, RG-P07,
 * RG-P20.
 *
 * grille_id NOT NULL : l'evaluation est attachee a la VERSION de grille
 * utilisee (EF-P4.3), jamais a « la grille active ».
 *
 * activite_declenchante_id NULL signifie « saisie spontanee », jamais
 * « inconnue ».
 *
 * AUCUNE SUPPRESSION PHYSIQUE, AUCUNE MODIFICATION (RG-P20) : une
 * evaluation erronee se corrige par une NOUVELLE evaluation. Ce modele
 * N'EXPOSE VOLONTAIREMENT AUCUNE ROUTE DE MISE A JOUR : la garde applicative
 * est portee par Pilotage\Policies (mission separee).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property int $grille_id
 * @property int|null $activite_declenchante_id
 * @property int $auteur_id
 * @property Carbon $date
 * @property int $score
 * @property string|null $commentaire
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Evaluation extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_evaluation';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'grille_id',
        'activite_declenchante_id',
        'auteur_id',
        'date',
        'score',
        'commentaire',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'datetime',
            'score' => 'integer',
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
     * @return BelongsTo<Piste, $this>
     */
    public function piste(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_id');
    }

    /**
     * @return BelongsTo<GrilleScoring, $this>
     */
    public function grille(): BelongsTo
    {
        return $this->belongsTo(GrilleScoring::class, 'grille_id');
    }

    /**
     * @return BelongsTo<Activite, $this>
     */
    public function activiteDeclenchante(): BelongsTo
    {
        return $this->belongsTo(Activite::class, 'activite_declenchante_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
    }

    /**
     * @return HasMany<DetailEvaluation, $this>
     */
    public function details(): HasMany
    {
        return $this->hasMany(DetailEvaluation::class, 'evaluation_id');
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
