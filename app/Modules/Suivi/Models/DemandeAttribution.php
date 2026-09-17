<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\DemandeAttributionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L3 § modele_donnees « suivi.demande_attribution » —
 * docs/schema-donnees.md lignes 446-489. EF-5.7, RG-29.
 *
 * L'approbation N'AUTORISE PAS elle-meme la creation de l'affectation ou de
 * la piste : cet acte reste explicite (Suivi\Services\DemandeAttribution,
 * mission separee).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property int $demandeur_id
 * @property string $type
 * @property string|null $role_demande
 * @property string $justification
 * @property string $statut
 * @property int|null $decideur_id
 * @property string|null $motif_decision
 * @property Carbon|null $decide_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class DemandeAttribution extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<DemandeAttributionFactory> */
    use HasFactory;

    protected $table = 'suivi.demande_attribution';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'demandeur_id',
        'type',
        'role_demande',
        'justification',
        'statut',
        'decideur_id',
        'motif_decision',
        'decide_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'decide_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): DemandeAttributionFactory
    {
        return DemandeAttributionFactory::new();
    }

    /**
     * ARCHI-L3 § ADR-L3-06, branche 'responsable_commercial' de
     * DemandeAttributionPolicy — une demande releve de l'equipe du
     * DEMANDEUR.
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null && $this->demandeur?->equipe_id === $equipeId;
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
     * @return BelongsTo<Utilisateur, $this>
     */
    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'demandeur_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function decideur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'decideur_id');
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
