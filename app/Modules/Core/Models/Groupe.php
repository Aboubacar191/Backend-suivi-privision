<?php

namespace Modules\Core\Models;

use Database\Factories\Core\GroupeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ARCHI-L1 § modele_donnees « core.groupe » — EF-1.1, US-12.
 *
 * DEROGATION MOTIVEE (contrat) : pas de filiale_id (le groupe est au-dessus
 * de la filiale), pas de created_by/updated_by (cree a l'installation, avant
 * qu'aucun utilisateur n'existe). Le trait AppartientAFiliale ne s'y
 * applique pas.
 */
class Groupe extends Model
{
    /** @use HasFactory<GroupeFactory> */
    use HasFactory;

    protected $table = 'core.groupe';

    protected $fillable = [
        'raison_sociale',
        'devise_consolidation',
        'logo_path',
        'actif',
    ];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
        ];
    }

    /**
     * @return HasMany<Filiale, $this>
     */
    public function filiales(): HasMany
    {
        return $this->hasMany(Filiale::class, 'groupe_id');
    }

    protected static function newFactory(): GroupeFactory
    {
        return GroupeFactory::new();
    }
}
