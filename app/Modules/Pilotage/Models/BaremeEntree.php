<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_bareme_entree » —
 * docs/schema-donnees.md lignes 541-542. EF-P3.1, EF-P3.3, RG-P04. En-tete
 * de VERSION : un barème = une version, jamais une entite mise a jour
 * (ADR-L5-03).
 *
 * IMMUABILITE DE LA VERSION ACTIVEE (ADR-L5-03, ADR-L5-02) : trigger
 * PostgreSQL trg_bareme_entree_immuable (BEFORE UPDATE/DELETE), pose par
 * database/migrations/pilotage/2026_09_18_000412_create_pilotage_trigger_immuabilite_bareme.php.
 * Une fois le statut 'actif' ou 'archive', seule la transition
 * 'actif' -> 'archive' reste possible ; toute autre ecriture est refusee
 * EN BASE, hors de portee de ce modele.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $auteur_id
 * @property int $version
 * @property Carbon|null $date_effet
 * @property string $statut
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class BaremeEntree extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_bareme_entree';

    protected $fillable = [
        'filiale_id',
        'auteur_id',
        'version',
        'date_effet',
        'statut',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'date_effet' => 'date',
        ];
    }

    /**
     * ARCHI-L5 § conventions.nature_de_cloisonnement_des_onze_tables_de_L5.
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
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
    }

    /**
     * @return HasMany<EtapeBareme, $this>
     */
    public function etapes(): HasMany
    {
        return $this->hasMany(EtapeBareme::class, 'bareme_id');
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
