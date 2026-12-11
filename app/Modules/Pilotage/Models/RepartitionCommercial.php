<?php

namespace Modules\Pilotage\Models;

use Database\Factories\Pilotage\RepartitionCommercialFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L6 § modele_donnees « pilotage_repartition_commercial » —
 * docs/schema-donnees.md ligne 591-592. EF-P6.4 (priorite Should), EF-P7.8.
 *
 * SOMME DES PARTS = 1,0000 SI LA TABLE EST NON VIDE (EF-P6.4 est Should) :
 * contrainte d'AGREGAT portee par Pilotage\Services\AgregatJeuHypotheses
 * (mission separee). GEL trg_repartition_commercial_gel (ADR-L6-05) pose
 * par la migration 2026_09_23_000423.
 *
 * C'est cette table qui porte JeuHypothesesPolicy::view pour un commercial
 * (ADR-L6-09, « les siens » = les jeux ou il a une part).
 *
 * CAST 'string' IMPOSE sur part (ADR-L6-01) : jamais 'float' ni 'decimal:N'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $jeu_id
 * @property int $utilisateur_id
 * @property string $part
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class RepartitionCommercial extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<RepartitionCommercialFactory> */
    use HasFactory;

    protected $table = 'pilotage_repartition_commercial';

    protected $fillable = [
        'filiale_id',
        'jeu_id',
        'utilisateur_id',
        'part',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'part' => 'string',
        ];
    }

    /**
     * ARCHI-L6 § conventions.nature_de_cloisonnement_des_six_tables_de_L6.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): RepartitionCommercialFactory
    {
        return RepartitionCommercialFactory::new();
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
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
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
