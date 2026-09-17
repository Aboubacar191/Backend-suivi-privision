<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\DemandeAttributionFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L3 § modele_donnees « suivi.demande_attribution » —
 * docs/schema-donnees.md lignes 446-489. EF-5.7, RG-29.
 *
 * L'approbation N'AUTORISE PAS elle-meme la creation de l'affectation ou de
 * la piste : cet acte reste explicite (Suivi\Services\DemandeAttribution,
 * mission separee).
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property int $demandeur_id
 * @property string $type
 * @property string|null $role_demande
 * @property string $justification
 * @property string $statut
 * @property int|null $decideur_id
 * @property string|null $motif_decision
 * @property Carbon|null $decide_at
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class DemandeAttribution extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<DemandeAttributionFactory> */
    use HasFactory;

    protected $table = 'suivi.demande_attribution';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'demandeur_id',
        'type',
        'role_demande',
        'justification',
        'statut',
        'decideur_id',
        'motif_decision',
        'decide_at',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'decide_at' => 'datetime',
        ];
    }

    /**
     * ARCHI-L3 § conventions.nature_de_cloisonnement_des_six_tables_de_L3.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): DemandeAttributionFactory
    {
        return DemandeAttributionFactory::new();
    }

    /**
     * ARCHI-L3 § ADR-L3-06, branche 'responsable_commercial' de
     * DemandeAttributionPolicy — une demande releve de l'equipe du
     * DEMANDEUR.
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null && $this->demandeur?->equipe_id === $equipeId;
    }

    /**
     * Mission BACKEND-L3c1 (couche HTTP) — scope de VISIBILITE de
     * GET /suivi/demandes-attribution, MEME PATRON que
     * AffectationCompte::visiblesPar() et Modules\Core\Models\Piste::
     * visiblesPar() : le Global Scope de filiale reste applique en amont ;
     * 'commercial' ne voit que SES demandes (demandeur_id = lui),
     * 'responsable_commercial' celles de son equipe (releveDeLequipe, sur
     * l'equipe DU DEMANDEUR), 'dg_filiale' et 'dirigeant_groupe' s'arretent
     * au filtre de filiale deja pose par le Global Scope. 'admin_groupe'
     * seul : aucune branche, ensemble vide (ADR-L3-06).
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->where(function (Builder $requete) use ($utilisateur): void {
            $requete->whereRaw('1 = 0');

            if (RolesCumules::unRoleParmi($utilisateur, ['commercial'])) {
                $requete->orWhere('demandeur_id', $utilisateur->getKey());
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial']) && $utilisateur->equipe_id !== null) {
                $requete->orWhereExists(function ($sous) use ($utilisateur): void {
                    $sous->selectRaw('1')
                        ->from('core.utilisateur as u')
                        ->whereColumn('u.id', 'suivi.demande_attribution.demandeur_id')
                        ->where('u.equipe_id', $utilisateur->equipe_id);
                });
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale', 'dirigeant_groupe'])) {
                $requete->orWhereNotNull('filiale_id');
            }
        });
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
     * @return BelongsTo<Utilisateur, $this>
     */
    public function demandeur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'demandeur_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function decideur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'decideur_id');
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
