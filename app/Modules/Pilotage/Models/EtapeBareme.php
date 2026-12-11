<?php

namespace Modules\Pilotage\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L5 § modele_donnees « pilotage_etape_bareme » —
 * docs/schema-donnees.md lignes 544-546. EF-P3.1, EF-P3.2. Etapes ordonnees
 * d'une VERSION de barème.
 *
 * CAST 'string' IMPOSE SUR LES PROBABILITES (ADR-L5-01) : 'float', 'double'
 * et 'decimal:4' sont INTERDITS sur proba_avec_concurrence et
 * proba_sans_concurrence — le cast 'string' est un non-changement sur ce
 * que PDO rend deja pour un numeric PostgreSQL.
 *
 * IMMUABILITE (ADR-L5-03) : trigger trg_etape_bareme_immuable (BEFORE
 * UPDATE/DELETE), pose par
 * 2026_09_18_000412_create_pilotage_trigger_immuabilite_bareme.php — refuse
 * toute ecriture des que le barème parent n'est plus en 'brouillon'.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $bareme_id
 * @property int $rang
 * @property string $libelle
 * @property string $proba_avec_concurrence
 * @property string $proba_sans_concurrence
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class EtapeBareme extends Model
{
    use AppartientAFiliale;

    protected $table = 'pilotage_etape_bareme';

    protected $fillable = [
        'filiale_id',
        'bareme_id',
        'rang',
        'libelle',
        'proba_avec_concurrence',
        'proba_sans_concurrence',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'rang' => 'integer',
            'proba_avec_concurrence' => 'string',
            'proba_sans_concurrence' => 'string',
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
     * @return BelongsTo<BaremeEntree, $this>
     */
    public function bareme(): BelongsTo
    {
        return $this->belongsTo(BaremeEntree::class, 'bareme_id');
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
