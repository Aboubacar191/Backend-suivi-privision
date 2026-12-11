<?php

namespace Modules\Pilotage\Models;

use Database\Factories\Pilotage\JeuHypothesesFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L6 § modele_donnees « pilotage_jeu_hypotheses » —
 * docs/schema-donnees.md lignes 577-583. EF-P6.1, EF-P6.2, EF-P6.5, EF-P6.6,
 * EF-P6.7, EF-P6.9, RG-P14, RG-P19, RG-P20. TABLE CENTRALE DU LOT.
 *
 * CONTRAINTE D'EXCLUSION ex_jeu_hypotheses_periode_active (ADR-L6-02,
 * RG-P14), et GEL PAR COLONNE trg_jeu_hypotheses_gel (ADR-L6-05, EF-P6.6) —
 * poses par les migrations 2026_09_23_000416 et 2026_09_23_000422, hors de
 * portee de ce modele.
 *
 * CAST 'string' IMPOSE sur taux_closing, taux_piste_offre et
 * rdv_moyens_par_offre (ADR-L6-01, standards.taux_parts_et_poids) : jamais
 * 'float', 'double' ni 'decimal:N'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property string $libelle
 * @property Carbon $date_debut
 * @property Carbon $date_fin
 * @property int $objectif_ca
 * @property string $taux_closing
 * @property string $taux_piste_offre
 * @property string $rdv_moyens_par_offre
 * @property string $scenario
 * @property string $statut
 * @property int|null $valide_par
 * @property Carbon|null $valide_at
 * @property string|null $commentaire
 * @property int|null $revision_de_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class JeuHypotheses extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<JeuHypothesesFactory> */
    use HasFactory;

    protected $table = 'pilotage_jeu_hypotheses';

    protected $fillable = [
        'filiale_id',
        'libelle',
        'date_debut',
        'date_fin',
        'objectif_ca',
        'taux_closing',
        'taux_piste_offre',
        'rdv_moyens_par_offre',
        'scenario',
        'statut',
        'valide_par',
        'valide_at',
        'commentaire',
        'revision_de_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_debut' => 'date',
            'date_fin' => 'date',
            'objectif_ca' => 'integer',
            'taux_closing' => 'string',
            'taux_piste_offre' => 'string',
            'rdv_moyens_par_offre' => 'string',
            'valide_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L6 § conventions.nature_de_cloisonnement_des_six_tables_de_L6.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): JeuHypothesesFactory
    {
        return JeuHypothesesFactory::new();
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
    public function valideur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'valide_par');
    }

    /**
     * EF-P6.6 — auto-reference : une revision pointe vers le jeu dont elle
     * derive.
     *
     * @return BelongsTo<JeuHypotheses, $this>
     */
    public function revisionDe(): BelongsTo
    {
        return $this->belongsTo(JeuHypotheses::class, 'revision_de_id');
    }

    /**
     * @return HasMany<JeuHypotheses, $this>
     */
    public function revisions(): HasMany
    {
        return $this->hasMany(JeuHypotheses::class, 'revision_de_id');
    }

    /**
     * @return HasMany<HypotheseLigne, $this>
     */
    public function lignes(): HasMany
    {
        return $this->hasMany(HypotheseLigne::class, 'jeu_id');
    }

    /**
     * @return HasMany<RepartitionMensuelle, $this>
     */
    public function repartitionMensuelle(): HasMany
    {
        return $this->hasMany(RepartitionMensuelle::class, 'jeu_id');
    }

    /**
     * @return HasMany<RepartitionCommercial, $this>
     */
    public function repartitionCommercial(): HasMany
    {
        return $this->hasMany(RepartitionCommercial::class, 'jeu_id');
    }

    /**
     * @return HasMany<CascadeCalculee, $this>
     */
    public function cascade(): HasMany
    {
        return $this->hasMany(CascadeCalculee::class, 'jeu_id');
    }

    /**
     * @return HasMany<SuiviPeriode, $this>
     */
    public function suiviPeriode(): HasMany
    {
        return $this->hasMany(SuiviPeriode::class, 'jeu_id');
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
