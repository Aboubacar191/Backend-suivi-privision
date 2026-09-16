<?php

namespace Modules\Core\Models;

use Database\Factories\Core\AffectationPisteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.affectation_piste » —
 * docs/schema-donnees.md lignes 233-271. RG-02, EF-7.2, EF-7.6. C'est la
 * table que estCoCommercial() interroge (docs/securite-droits.md, mission
 * separee).
 *
 * AUCUNE ligne n'est supprimee (RG-22, EF-7.6) : une reaffectation renseigne
 * date_fin et cree une nouvelle ligne. date_fin est la SEULE colonne
 * modifiable apres insertion.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property int $utilisateur_id
 * @property string $role
 * @property Carbon $date_debut
 * @property Carbon|null $date_fin
 * @property int $attribue_par
 * @property string|null $motif
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class AffectationPiste extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<AffectationPisteFactory> */
    use HasFactory;

    protected $table = 'core.affectation_piste';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'utilisateur_id',
        'role',
        'date_debut',
        'date_fin',
        'attribue_par',
        'motif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_debut' => 'date',
            'date_fin' => 'date',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): AffectationPisteFactory
    {
        return AffectationPisteFactory::new();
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
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function attribuePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'attribue_par');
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
