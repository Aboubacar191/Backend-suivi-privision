<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\SpectrePisteFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\FonctionDecisionnelle;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Contracts\SpectreAccessible;
use Modules\Suivi\Models\Concerns\AccessibleParPisteCommercial;

/**
 * ARCHI-L3 § modele_donnees « suivi.spectre_piste » —
 * docs/schema-donnees.md lignes 494-496. Spectre DE LA PISTE, copie du tiers
 * a la creation, ajustable sans impact sur le tiers (RG-08). Table LUE a
 * chaque calcul de couverture (RG-09).
 *
 * AUCUNE FK vers suivi.spectre_decision : la ligne copiee ne sait pas de
 * quelle ligne source elle vient, et n'a pas a le savoir.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property int $fonction_decisionnelle_id
 * @property int|null $contact_id
 * @property int $poids
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class SpectrePiste extends Model implements SpectreAccessible
{
    use AccessibleParPisteCommercial;
    use AppartientAFiliale;

    /** @use HasFactory<SpectrePisteFactory> */
    use HasFactory;

    protected $table = 'suivi.spectre_piste';

    protected $fillable = [
        'filiale_id',
        'piste_id',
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

    protected static function newFactory(): SpectrePisteFactory
    {
        return SpectrePisteFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Piste, $this>
     */
    public function piste(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_id');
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
