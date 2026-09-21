<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage.grille_scoring » —
 * docs/schema-donnees.md lignes 548-550. EF-P4.1, EF-P4.2, EF-P4.3, RG-P06.
 * En-tete de VERSION, meme patron que pilotage.bareme_entree (ADR-L5-03).
 *
 * score_min est une valeur CALCULEE par Pilotage\Services\ActivationGrille
 * a l'activation (ADR-L5-04, mission separee), jamais saisie ici.
 *
 * IMMUABILITE DE LA VERSION ACTIVEE : trigger trg_grille_scoring_immuable
 * (BEFORE UPDATE/DELETE), pose par
 * 2026_09_18_000413_create_pilotage_trigger_immuabilite_grille.php.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $auteur_id
 * @property int $version
 * @property Carbon|null $date_effet
 * @property int $score_min
 * @property string $statut
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class GrilleScoring extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage.grille_scoring';

    protected $fillable = [
        'filiale_id',
        'auteur_id',
        'version',
        'date_effet',
        'score_min',
        'statut',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'date_effet' => 'date',
            'score_min' => 'integer',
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
     * @return BelongsTo<Utilisateur, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
    }

    /**
     * @return HasMany<CritereScoring, $this>
     */
    public function criteres(): HasMany
    {
        return $this->hasMany(CritereScoring::class, 'grille_id');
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
