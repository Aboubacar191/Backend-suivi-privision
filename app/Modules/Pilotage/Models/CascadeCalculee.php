<?php

namespace Modules\Pilotage\Models;

use Database\Factories\Pilotage\CascadeCalculeeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L6 § modele_donnees « pilotage_cascade_calculee » —
 * docs/schema-donnees.md lignes 594-596. EF-P7.1, EF-P7.2, EF-P7.9, RG-P18,
 * ET-P04. Table de RESULTAT (ADR-L6-03) : figee avec son jeu des
 * l'activation.
 *
 * ligne_offre_id NULL = LIGNE DE TOTAL DE LA FILIALE (dictionnaire ligne
 * 595) : null porte ici une valeur metier, jamais une absence.
 *
 * SEUL ECRIVAIN : Pilotage\Services\EnregistrementCascade (mission
 * separee, seuils_qualite.ecrivains_de_cascade_calculee = 1). GEL
 * trg_cascade_calculee_gel (ADR-L6-05) pose par la migration
 * 2026_09_23_000424.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $jeu_id
 * @property int|null $ligne_offre_id
 * @property int $objectif_ligne
 * @property int $affaires
 * @property int $offres
 * @property int $pipeline_requis
 * @property int $rdv_requis
 * @property int $pistes_requises
 * @property Carbon $calcule_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class CascadeCalculee extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<CascadeCalculeeFactory> */
    use HasFactory;

    protected $table = 'pilotage_cascade_calculee';

    protected $fillable = [
        'filiale_id',
        'jeu_id',
        'ligne_offre_id',
        'objectif_ligne',
        'affaires',
        'offres',
        'pipeline_requis',
        'rdv_requis',
        'pistes_requises',
        'calcule_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'objectif_ligne' => 'integer',
            'affaires' => 'integer',
            'offres' => 'integer',
            'pipeline_requis' => 'integer',
            'rdv_requis' => 'integer',
            'pistes_requises' => 'integer',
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

    protected static function newFactory(): CascadeCalculeeFactory
    {
        return CascadeCalculeeFactory::new();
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
