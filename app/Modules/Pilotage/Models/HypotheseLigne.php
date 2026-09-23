<?php

namespace Modules\Pilotage\Models;

use Database\Factories\Pilotage\HypotheseLigneFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L6 § modele_donnees « pilotage.hypothese_ligne » —
 * docs/schema-donnees.md ligne 585-586. EF-P6.1, EF-P6.2, RG-P18, RG-P19.
 *
 * SOMME DES PARTS = 1,0000 : contrainte d'AGREGAT portee par
 * Pilotage\Services\AgregatJeuHypotheses (mission separee), jamais par ce
 * modele. GEL trg_hypothese_ligne_gel (ADR-L6-05) pose par la migration
 * 2026_09_23_000423.
 *
 * CAST 'string' IMPOSE sur part (ADR-L6-01) : jamais 'float' ni 'decimal:N'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $jeu_id
 * @property int $ligne_offre_id
 * @property string $part
 * @property int $ticket_moyen
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class HypotheseLigne extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<HypotheseLigneFactory> */
    use HasFactory;

    protected $table = 'pilotage.hypothese_ligne';

    protected $fillable = [
        'filiale_id',
        'jeu_id',
        'ligne_offre_id',
        'part',
        'ticket_moyen',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'part' => 'string',
            'ticket_moyen' => 'integer',
        ];
    }

    /**
     * ARCHI-L6 § conventions.nature_de_cloisonnement_des_six_tables_de_L6.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): HypotheseLigneFactory
    {
        return HypotheseLigneFactory::new();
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
     * @return BelongsTo<LigneOffre, $this>
     */
    public function ligneOffre(): BelongsTo
    {
        return $this->belongsTo(LigneOffre::class, 'ligne_offre_id');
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
