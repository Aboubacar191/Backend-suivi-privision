<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ARCHI-L1 § modele_donnees « core.module_filiale » — US-14, RGL1-02,
 * CA-18, ET-P06.
 *
 * N'utilise PAS AppartientAFiliale : le middleware module: doit pouvoir lire
 * l'activation d'une filiale AVANT que le contexte de filiale ne soit
 * resolu.
 */
class ModuleFiliale extends Model
{
    protected $table = 'core.module_filiale';

    protected $fillable = [
        'filiale_id',
        'module',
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
