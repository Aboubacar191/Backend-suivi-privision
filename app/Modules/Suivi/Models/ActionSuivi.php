<?php

namespace Modules\Suivi\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L3 § modele_donnees « suivi.action_suivi » —
 * docs/schema-donnees.md lignes 501-505. Actions a suivre — le « quoi
 * ensuite » du CRM, jamais purgees (RG-22).
 *
 * AMB-L3-03 : aucun CHECK n'impose piste_id OU affectation_id renseigne —
 * regle non tranchee par la MOA, portee par la FormRequest et le service
 * (mission separee), pas par la base.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int|null $piste_id
 * @property int|null $affectation_id
 * @property int|null $activite_origine_id
 * @property int|null $activite_realisation_id
 * @property string $libelle
 * @property int $responsable_id
 * @property int|null $assigne_par
 * @property Carbon $echeance
 * @property string $priorite
 * @property string $statut
 * @property int $nb_reports
 * @property string|null $motif
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class ActionSuivi extends Model
{
    use AppartientAFiliale;

    protected $table = 'suivi.action_suivi';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'affectation_id',
        'activite_origine_id',
        'activite_realisation_id',
        'libelle',
        'responsable_id',
        'assigne_par',
        'echeance',
        'priorite',
        'statut',
        'nb_reports',
        'motif',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'echeance' => 'date',
            'nb_reports' => 'integer',
        ];
    }

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3.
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
     * @return BelongsTo<Piste, $this>
     */
    public function piste(): BelongsTo
    {
        return $this->belongsTo(Piste::class, 'piste_id');
    }

    /**
     * @return BelongsTo<AffectationCompte, $this>
     */
    public function affectation(): BelongsTo
    {
        return $this->belongsTo(AffectationCompte::class, 'affectation_id');
    }

    /**
     * @return BelongsTo<Activite, $this>
     */
    public function activiteOrigine(): BelongsTo
    {
        return $this->belongsTo(Activite::class, 'activite_origine_id');
    }

    /**
     * @return BelongsTo<Activite, $this>
     */
    public function activiteRealisation(): BelongsTo
    {
        return $this->belongsTo(Activite::class, 'activite_realisation_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function responsable(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'responsable_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function assignePar(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'assigne_par');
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
