<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage.option_critere » —
 * docs/schema-donnees.md lignes 555-556. EF-P4.1, RG-P06.
 *
 * points est borne EN LIGNE seulement (0..100) : la somme = 100 est une
 * contrainte d'AGREGAT sur trois tables, portee par
 * Pilotage\Services\ActivationGrille (ADR-L5-04, mission separee).
 *
 * IMMUABILITE : trigger trg_option_critere_immuable (BEFORE UPDATE/DELETE),
 * pose par 2026_09_18_000413_create_pilotage_trigger_immuabilite_grille.php
 * — refuse toute ecriture des que la grille (via le critere parent) n'est
 * plus en 'brouillon'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $critere_id
 * @property string $libelle
 * @property int $points
 * @property int $ordre
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class OptionCritere extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage.option_critere';

    protected $fillable = [
        'filiale_id',
        'critere_id',
        'libelle',
        'points',
        'ordre',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'points' => 'integer',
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
     * @return BelongsTo<CritereScoring, $this>
     */
    public function critere(): BelongsTo
    {
        return $this->belongsTo(CritereScoring::class, 'critere_id');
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
