<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\ValidationDevisFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L4 § modele_donnees « suivi.validation_devis » —
 * docs/schema-donnees.md lignes 523-525. Circuit de validation d'un devis
 * (RG-31), une ligne par NIVEAU et par cycle de soumission
 * (Suivi\Services\CircuitValidationDevis, mission separee).
 *
 * SEPARATION DES TACHES ET IMMUTABILITE GARANTIES PAR DES TRIGGERS
 * (migrations 000330 et 000340, ADR-L4-04, ADR-L4-05) : un valideur ne peut
 * pas valider un devis dont il est l'auteur ; une ligne decidee
 * (decide_at IS NOT NULL) n'est plus modifiable et ne se supprime jamais.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $devis_id
 * @property int|null $valideur_id
 * @property int $niveau
 * @property string $decision
 * @property string|null $commentaire
 * @property string $motif_declenchement
 * @property Carbon|null $decide_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class ValidationDevis extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ValidationDevisFactory> */
    use HasFactory;

    protected $table = 'suivi.validation_devis';

    protected $fillable = [
        'filiale_id',
        'devis_id',
        'valideur_id',
        'niveau',
        'decision',
        'commentaire',
        'motif_declenchement',
        'decide_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'niveau' => 'integer',
            'decide_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L4 § ADR-L4-08 — Commerciale.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): ValidationDevisFactory
    {
        return ValidationDevisFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Devis, $this>
     */
    public function devis(): BelongsTo
    {
        return $this->belongsTo(Devis::class, 'devis_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function valideur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'valideur_id');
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
