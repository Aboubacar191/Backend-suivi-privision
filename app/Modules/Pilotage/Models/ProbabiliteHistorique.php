<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_probabilite_historique » —
 * docs/schema-donnees.md lignes 572-575. EF-P5.7 (« une ligne a chaque
 * changement »), RG-P20. Table EN AJOUT SEUL, la plus volumineuse du
 * module.
 *
 * EXACTEMENT UN ECRIVAIN (seuils_qualite.ecrivains_de_probabilite_historique) :
 * Pilotage\Listeners\HistoriqueProbabilite (mission separee). Aucun autre
 * Service ni Listener n'ecrit dans cette table.
 *
 * date porte la DATE METIER TRANSPORTEE PAR L'EVENEMENT (ADR-L5-05),
 * jamais now() — c'est elle, combinee a piste_id et declencheur, qui rend
 * l'upsert d'idempotence possible (uq_probabilite_historique_evenement).
 *
 * CAST 'string' IMPOSE sur probabilite (ADR-L5-01).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property Carbon $date
 * @property string $probabilite
 * @property int|null $score
 * @property int $valeur_piste
 * @property int $ca_pondere
 * @property string $declencheur
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class ProbabiliteHistorique extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_probabilite_historique';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'date',
        'probabilite',
        'score',
        'valeur_piste',
        'ca_pondere',
        'declencheur',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'datetime',
            'probabilite' => 'string',
            'score' => 'integer',
            'valeur_piste' => 'integer',
            'ca_pondere' => 'integer',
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
