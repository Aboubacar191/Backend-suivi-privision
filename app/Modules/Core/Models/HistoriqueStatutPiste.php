<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L2 § modele_donnees « core.historique_statut_piste » —
 * docs/schema-donnees.md lignes 230-231.
 *
 * Table en AJOUT SEUL (append-only) : ni UPDATE ni DELETE. C'est la trace
 * d'historisation exigee par RG-22 en contrepartie de l'absence de
 * suppression physique sur core.piste.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property string $ancien_statut
 * @property string $nouveau_statut
 * @property int|null $motif_id
 * @property string|null $commentaire
 * @property Carbon $date
 * @property int $auteur_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class HistoriqueStatutPiste extends Model
{
    use AppartientAFiliale;

    protected $table = 'core.historique_statut_piste';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'ancien_statut',
        'nouveau_statut',
        'motif_id',
        'commentaire',
        'date',
        'auteur_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'datetime',
        ];
    }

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
     * @return BelongsTo<MotifPerte, $this>
     */
    public function motif(): BelongsTo
    {
        return $this->belongsTo(MotifPerte::class, 'motif_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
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
