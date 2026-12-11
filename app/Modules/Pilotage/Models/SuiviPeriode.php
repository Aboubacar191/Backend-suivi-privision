<?php

namespace Modules\Pilotage\Models;

use Database\Factories\Pilotage\SuiviPeriodeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L6 § modele_donnees « pilotage_suivi_periode » —
 * docs/schema-donnees.md lignes 598-601. EF-P7.3 a EF-P7.6, RG-P15, RG-P16,
 * RG-P17, ET-P04. Table de SNAPSHOT (ADR-L6-03) : REECRITE (upsert) sur la
 * cle naturelle (jeu_id, mois), jamais accumulee, jamais supprimee
 * (RG-P20).
 *
 * SEUL ECRIVAIN : Pilotage\Services\SuiviDePeriode (mission separee,
 * seuils_qualite.ecrivains_de_suivi_periode = 1). GEL trg_suivi_periode_gel
 * (ADR-L6-05) pose par la migration 2026_09_23_000425.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $jeu_id
 * @property Carbon $mois
 * @property int $ca_signe
 * @property int $affaires
 * @property int $offres_emises
 * @property int $rdv_effectues
 * @property int $pistes_qualifiees
 * @property int $pipeline_brut
 * @property int $pipeline_pondere
 * @property string $statut
 * @property Carbon $calcule_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class SuiviPeriode extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<SuiviPeriodeFactory> */
    use HasFactory;

    protected $table = 'pilotage_suivi_periode';

    protected $fillable = [
        'filiale_id',
        'jeu_id',
        'mois',
        'ca_signe',
        'affaires',
        'offres_emises',
        'rdv_effectues',
        'pistes_qualifiees',
        'pipeline_brut',
        'pipeline_pondere',
        'statut',
        'calcule_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'mois' => 'date',
            'ca_signe' => 'integer',
            'affaires' => 'integer',
            'offres_emises' => 'integer',
            'rdv_effectues' => 'integer',
            'pistes_qualifiees' => 'integer',
            'pipeline_brut' => 'integer',
            'pipeline_pondere' => 'integer',
            'calcule_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L6 § conventions.nature_de_cloisonnement_des_six_tables_de_L6.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): SuiviPeriodeFactory
    {
        return SuiviPeriodeFactory::new();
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
