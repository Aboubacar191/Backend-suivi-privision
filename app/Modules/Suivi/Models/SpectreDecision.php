<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\SpectreDecisionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Contracts\SpectreAccessible;
use Modules\Suivi\Models\Concerns\AccessibleParTiersCommercial;

/**
 * ARCHI-L3 § modele_donnees « suivi_spectre_decision » —
 * docs/schema-donnees.md lignes 491-492. Spectre de decision DU TIERS — le
 * modele de reference, copie vers suivi_spectre_piste sans impact reciproque
 * (RG-08).
 *
 * contact_id NULL AUTORISE : une fonction decisionnelle peut etre identifiee
 * sans que la personne le soit. Une ligne sans contact_id ne compte jamais
 * au numerateur de RG-09, seulement au denominateur (regle portee par
 * Suivi\Services\CouvertureDecisionnelle, mission separee).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property int $fonction_decisionnelle_id
 * @property int|null $contact_id
 * @property int $poids
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class SpectreDecision extends Model implements SpectreAccessible
{
    use AccessibleParTiersCommercial;
    use AppartientAFiliale;

    /** @use HasFactory<SpectreDecisionFactory> */
    use HasFactory;

    protected $table = 'suivi_spectre_decision';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'fonction_decisionnelle_id',
        'contact_id',
        'poids',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'poids' => 'integer',
        ];
    }

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): SpectreDecisionFactory
    {
        return SpectreDecisionFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Tiers, $this>
     */
    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class, 'tiers_id');
    }

    /**
     * @return BelongsTo<FonctionDecisionnelle, $this>
     */
    public function fonctionDecisionnelle(): BelongsTo
    {
        return $this->belongsTo(FonctionDecisionnelle::class, 'fonction_decisionnelle_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contact(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_id');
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
