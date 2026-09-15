<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Exceptions\SuppressionReferentielInterdite;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L1 § modele_donnees — base commune aux cinq referentiels de filiale
 * (origine_contact, fonction_decisionnelle, categorie_solution, motif_perte,
 * type_activite) : EF-2.1 a EF-2.5, US-17, RG-18.
 *
 * AUCUNE suppression physique, jamais (RG-18, CA-24) : aucune route DELETE
 * n'est exposee au contrat API-L1, et l'evenement Eloquent deleting() leve
 * SuppressionReferentielInterdite plutot que de laisser la ligne disparaitre.
 *
 * @property int $id
 * @property int $filiale_id
 * @property string $libelle
 * @property int $ordre
 * @property bool $actif
 * @property int|null $created_by
 * @property int|null $updated_by
 */
abstract class Referentiel extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<Factory<static>> */
    use HasFactory;

    protected $fillable = [
        'filiale_id',
        'libelle',
        'ordre',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
            'ordre' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::deleting(static function (self $referentiel): void {
            throw new SuppressionReferentielInterdite($referentiel::class, $referentiel->getKey());
        });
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
