<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage.ligne_offre » —
 * docs/schema-donnees.md lignes 535-536. EF-P2.1, EF-P2.4, RG-P02.
 * Referentiel de filiale : l'axe d'analyse de tout Pilocom.
 *
 * EF-P2.4 — AUCUNE SUPPRESSION PHYSIQUE : une ligne d'offre utilisee se
 * DESACTIVE (actif = false).
 *
 * @property int $id
 * @property int $filiale_id
 * @property string $libelle
 * @property string|null $description
 * @property int $ordre
 * @property bool $actif
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class LigneOffre extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage.ligne_offre';

    protected $fillable = [
        'filiale_id',
        'libelle',
        'description',
        'ordre',
        'actif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'ordre' => 'integer',
            'actif' => 'boolean',
        ];
    }

    /**
     * ARCHI-L5 § conventions.nature_de_cloisonnement_des_onze_tables_de_L5 :
     * les ONZE tables de L5 sont de nature Commerciale, y compris les
     * tables de parametrage — admin_groupe porte un tiret sur les lignes
     * d'offre (matrice CDC Pilocom § 9).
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
