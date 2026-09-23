<?php

namespace Modules\Pilotage\Models;

use Database\Factories\Pilotage\RepartitionMensuelleFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L6 § modele_donnees « pilotage.repartition_mensuelle » —
 * docs/schema-donnees.md ligne 588-589. EF-P6.3.
 *
 * UN MOIS EST LE PREMIER JOUR DU MOIS (standards.format_date). SOMME DES
 * POIDS = 1,0000 : contrainte d'AGREGAT portee par
 * Pilotage\Services\AgregatJeuHypotheses (mission separee). GEL
 * trg_repartition_mensuelle_gel (ADR-L6-05) pose par la migration
 * 2026_09_23_000423.
 *
 * CAST 'string' IMPOSE sur poids (ADR-L6-01) : jamais 'float' ni
 * 'decimal:N'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $jeu_id
 * @property Carbon $mois
 * @property string $poids
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class RepartitionMensuelle extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<RepartitionMensuelleFactory> */
    use HasFactory;

    protected $table = 'pilotage.repartition_mensuelle';

    protected $fillable = [
        'filiale_id',
        'jeu_id',
        'mois',
        'poids',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'mois' => 'date',
            'poids' => 'string',
        ];
    }

    /**
     * ARCHI-L6 § conventions.nature_de_cloisonnement_des_six_tables_de_L6.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): RepartitionMensuelleFactory
    {
        return RepartitionMensuelleFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<JeuHypotheses, $this>
     */
    public function jeu(): BelongsTo
    {
        return $this->belongsTo(JeuHypotheses::class, 'jeu_id');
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
