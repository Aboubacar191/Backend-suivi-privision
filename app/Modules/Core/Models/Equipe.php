<?php

namespace Modules\Core\Models;

use Database\Factories\Core\EquipeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L1 § modele_donnees « core.equipe » — EF-1.2, US-12.
 *
 * Table metier cloisonnee par filiale : utilise AppartientAFiliale
 * (filiale_id NOT NULL).
 */
class Equipe extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<EquipeFactory> */
    use HasFactory;

    protected $table = 'core.equipe';

    protected $fillable = [
        'filiale_id',
        'libelle',
        'responsable_id',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'actif' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * NULL a la creation : une equipe peut exister avant que son responsable
     * ne soit nomme (EF-1.2).
     *
     * @return BelongsTo<Utilisateur, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'responsable_id');
    }

    /**
     * @return HasMany<Utilisateur, $this>
     */
    public function membres(): HasMany
    {
        return $this->hasMany(Utilisateur::class, 'equipe_id');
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

    protected static function newFactory(): EquipeFactory
    {
        return EquipeFactory::new();
    }

    /**
     * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
     * ADR-L1-11 point (5) — la matrice du CDC section 6 donne a
     * admin_groupe C L M A sur les equipes : ce n'est pas du contenu
     * commercial.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }
}
