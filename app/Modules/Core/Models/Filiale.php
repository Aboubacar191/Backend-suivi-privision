<?php

namespace Modules\Core\Models;

use Database\Factories\Core\FilialeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * ARCHI-L1 § modele_donnees « core.filiale » — EF-1.1, US-12, RG-01.
 *
 * DEROGATION MOTIVEE (contrat) : pas de filiale_id (elle EST la filiale),
 * pas de created_by/updated_by (la premiere filiale precede le premier
 * utilisateur). Le trait AppartientAFiliale ne s'y applique pas ; la
 * restriction de lecture releve de FilialePolicy (hors perimetre de ce lot).
 */
class Filiale extends Model
{
    /** @use HasFactory<FilialeFactory> */
    use HasFactory;

    protected $table = 'core.filiale';

    protected $fillable = [
        'groupe_id',
        'code',
        'raison_sociale',
        'pays',
        'devise',
        'rccm',
        'compte_contribuable',
        'adresse',
        'telephone',
        'email',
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
     * @return BelongsTo<Groupe, $this>
     */
    public function groupe(): BelongsTo
    {
        return $this->belongsTo(Groupe::class, 'groupe_id');
    }

    /**
     * @return HasMany<Equipe, $this>
     */
    public function equipes(): HasMany
    {
        return $this->hasMany(Equipe::class, 'filiale_id');
    }

    /**
     * @return HasMany<Utilisateur, $this>
     */
    public function utilisateurs(): HasMany
    {
        return $this->hasMany(Utilisateur::class, 'filiale_id');
    }

    protected static function newFactory(): FilialeFactory
    {
        return FilialeFactory::new();
    }
}
