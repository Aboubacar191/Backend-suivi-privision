<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * ARCHI-L1 § modele_donnees « core.journal_audit » — ET-06, RG-06, CA-14,
 * CA-17, CA-20.
 *
 * DEROGATION MOTIVEE (contrat), la plus importante d'ARCHI-L1 : PAS de
 * filiale_id, PAS du trait AppartientAFiliale. Un refus de perimetre
 * concerne par definition une filiale que l'utilisateur n'a PAS le droit de
 * voir ; cloisonner le journal par filiale masquerait exactement les lignes
 * qu'il est fait pour conserver. $timestamps = false : utilisateur_id et
 * date tiennent lieu de tracabilite, une ligne de journal ne se modifie et
 * ne se supprime jamais (TABLE EN AJOUT SEUL).
 */
class JournalAudit extends Model
{
    public $timestamps = false;

    protected $table = 'core.journal_audit';

    protected $fillable = [
        'utilisateur_id',
        'action',
        'objet_type',
        'objet_id',
        'avant',
        'apres',
        'ip',
        'date',
    ];

    protected function casts(): array
    {
        return [
            'avant' => 'array',
            'apres' => 'array',
            'date' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function utilisateur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'utilisateur_id');
    }
}
