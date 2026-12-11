<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_critere_scoring » —
 * docs/schema-donnees.md lignes 552-553. EF-P4.1, EF-P4.7, EF-P4.8, RG-P05,
 * RG-P06.
 *
 * source_preremplissage est une LISTE BLANCHE (ADR-L5-06) : elle dit DE
 * QUOI le critere se prerempli, jamais AVEC QUOI. Le lien vers la
 * couverture decisionnelle passe par
 * Core\Contracts\FournisseurCouvertureDecisionnelle, jamais par une FK vers
 * le schema suivi.
 *
 * IMMUABILITE : trigger trg_critere_scoring_immuable (BEFORE UPDATE/DELETE),
 * pose par 2026_09_18_000413_create_pilotage_trigger_immuabilite_grille.php
 * — refuse toute ecriture des que la grille parente n'est plus en
 * 'brouillon'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $grille_id
 * @property string $libelle
 * @property string|null $description
 * @property int $ordre
 * @property string|null $source_preremplissage
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class CritereScoring extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_critere_scoring';

    protected $fillable = [
        'filiale_id',
        'grille_id',
        'libelle',
        'description',
        'ordre',
        'source_preremplissage',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'ordre' => 'integer',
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
     * @return BelongsTo<GrilleScoring, $this>
     */
    public function grille(): BelongsTo
    {
        return $this->belongsTo(GrilleScoring::class, 'grille_id');
    }

    /**
     * @return HasMany<OptionCritere, $this>
     */
    public function options(): HasMany
    {
        return $this->hasMany(OptionCritere::class, 'critere_id');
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
