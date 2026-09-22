<?php

namespace Modules\Core\Models;

use Database\Factories\Core\ParametreFilialeFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;

/**
 * ARCHI-L4 § modele_donnees « core.parametre_filiale » —
 * docs/schema-donnees.md lignes 123-178. Bloc [A MIGRER], VALIDE MOA le
 * 14/09/2026. L4 est le PREMIER lot qui en a besoin (seuil_validation_devis_
 * niveau_1 et _2, RG-31) et la migre EN ENTIER, avec sa liste blanche
 * complete de 13 cles (core, suivi, pilotage — ADR-L0-09).
 *
 * Nature Structure (ADR-L4-08) : le parametrage d'une filiale est
 * administre par son DG et par l'admin groupe. RESERVE ECRITE (AMB-L4-06,
 * a confirmer par la MOA) : seuil_validation_devis_niveau_1 et _2 sont des
 * montants, donc une information sur la taille des affaires de la filiale ;
 * retenu Structure malgre cela, l'alternative interdirait a l'admin groupe
 * d'ouvrir une filiale en saisissant ses seuils.
 *
 * AUCUN DEFAUT EN BASE : les onze cles qui en ont un le recoivent du CODE
 * qui les lit (Suivi\Services\ParametreFiliale, mission separee) ; les deux
 * seuils de RG-31 n'en ont aucun et leur absence fait lever une exception
 * metier.
 *
 * @property int $id
 * @property int $filiale_id
 * @property string $cle
 * @property string $valeur
 * @property string $type
 * @property string $module
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class ParametreFiliale extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ParametreFilialeFactory> */
    use HasFactory;

    protected $table = 'core.parametre_filiale';

    protected $fillable = [
        'filiale_id',
        'cle',
        'valeur',
        'type',
        'module',
        'created_by',
        'updated_by',
    ];

    /**
     * ARCHI-L4 § ADR-L4-08 — Structure.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Structure;
    }

    protected static function newFactory(): ParametreFilialeFactory
    {
        return ParametreFilialeFactory::new();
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
