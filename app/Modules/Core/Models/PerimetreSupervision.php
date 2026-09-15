<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ARCHI-L1 § modele_donnees « core.perimetre_supervision » — EF-1.4, RG-06,
 * US-13, CA-14, CA-15.
 *
 * DEROGATION MOTIVEE (contrat) : $timestamps = false — attribue_par et
 * attribue_at tiennent lieu de created_by/created_at ; pas d'updated_by, une
 * ligne de perimetre ne se modifie pas, elle est creee ou supprimee.
 *
 * DEROGATION MOTIVEE : filiale_id est ici la filiale SUPERVISEE, pas la
 * filiale de rattachement. Le trait AppartientAFiliale ne s'y applique
 * SURTOUT PAS : Utilisateur::filialesAutorisees() lit cette table, et un
 * Global Scope qui appellerait filialesAutorisees() sur elle boucle a
 * l'infini.
 */
class PerimetreSupervision extends Model
{
    public $timestamps = false;

    protected $table = 'core.perimetre_supervision';

    protected $fillable = [
        'utilisateur_id',
        'filiale_id',
        'attribue_par',
        'attribue_at',
    ];

    protected function casts(): array
    {
        return [
            'attribue_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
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
    public function attribuePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'attribue_par');
    }
}
