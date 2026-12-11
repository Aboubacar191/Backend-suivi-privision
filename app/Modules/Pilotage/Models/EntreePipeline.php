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
 * ARCHI-L5 § modele_donnees « pilotage_entree_pipeline » —
 * docs/schema-donnees.md lignes 558-563. RG-P03, RG-P04, RG-P05, EF-P3.4,
 * EF-P3.6, EF-P5.3. TABLE CENTRALE DU LOT : c'est elle qui porte le gel de
 * RG-P04.
 *
 * GEL PAR COLONNE (ADR-L5-02) : trigger PostgreSQL trg_entree_pipeline_gel
 * (BEFORE UPDATE), pose par
 * database/migrations/pilotage/2026_09_18_000414_create_pilotage_trigger_gel_entree_pipeline.php
 * — refuse toute modification de piste_id, bareme_id, etape_bareme_id,
 * concurrence_a_entree, plafond et date_entree, SANS EXCEPTION ; refuse la
 * modification de probabilite_base SAUF si corrige_par et
 * motif_correction sont renseignes par le MEME UPDATE (EF-P3.6). Restent
 * librement modifiables : ligne_offre_id (RG-P02) et montant_estime
 * (EF-P5.3).
 *
 * CAST 'string' IMPOSE sur probabilite_base et plafond (ADR-L5-01) : jamais
 * 'float', 'double' ni 'decimal:4'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property int $ligne_offre_id
 * @property Carbon $date_entree
 * @property int $bareme_id
 * @property int $etape_bareme_id
 * @property string $concurrence_a_entree
 * @property string $probabilite_base
 * @property string $plafond
 * @property int $auteur_id
 * @property int $montant_estime
 * @property int|null $corrige_par
 * @property string|null $motif_correction
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class EntreePipeline extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_entree_pipeline';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'ligne_offre_id',
        'date_entree',
        'bareme_id',
        'etape_bareme_id',
        'concurrence_a_entree',
        'probabilite_base',
        'plafond',
        'auteur_id',
        'montant_estime',
        'corrige_par',
        'motif_correction',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_entree' => 'date',
            'probabilite_base' => 'string',
            'plafond' => 'string',
            'montant_estime' => 'integer',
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
     * @return BelongsTo<LigneOffre, $this>
     */
    public function ligneOffre(): BelongsTo
    {
        return $this->belongsTo(LigneOffre::class, 'ligne_offre_id');
    }

    /**
     * @return BelongsTo<BaremeEntree, $this>
     */
    public function bareme(): BelongsTo
    {
        return $this->belongsTo(BaremeEntree::class, 'bareme_id');
    }

    /**
     * @return BelongsTo<EtapeBareme, $this>
     */
    public function etapeBareme(): BelongsTo
    {
        return $this->belongsTo(EtapeBareme::class, 'etape_bareme_id');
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
    public function corrigePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'corrige_par');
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
