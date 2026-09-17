<?php

namespace Modules\Suivi\Models;

use Database\Factories\Suivi\ActionSuiviFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Core\Models\Utilisateur;
use Modules\Core\Policies\Concerns\RolesCumules;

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

    /** @use HasFactory<ActionSuiviFactory> */
    use HasFactory;

    /**
     * ARB-L3-03 — partition des statuts NON TERMINAUX (a_faire, en_cours),
     * celle-la meme qui definit le retard (RG-12) : « en_retard = statut
     * dans STATUTS_OUVERTS ET echeance < aujourd'hui ». Source UNIQUE,
     * reprise par Suivi\Services\ChargePortefeuille (indicateur
     * actions_en_retard) et par le futur filtre en_retard de GET
     * /suivi/actions (L4, hors perimetre) : une seule regle, deux lecteurs,
     * jamais deux chiffres differents pour la meme notion de retard.
     *
     * @var list<string>
     */
    public const STATUTS_OUVERTS = ['a_faire', 'en_cours'];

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

    protected static function newFactory(): ActionSuiviFactory
    {
        return ActionSuiviFactory::new();
    }

    /**
     * ARCHI-L3 § ADR-L3-06, branche 'commercial' d'ActionSuiviPolicy —
     * UNION du rattachement PERSONNEL (responsable ou assignateur) et de
     * l'acces au PARENT (piste ou affectation) quand il existe. Sans
     * parent (AMB-L3-03, action « libre »), seul le rattachement personnel
     * compte : « mes actions » est litteralement responsable_id = moi.
     */
    public function accessibleParCommercial(Utilisateur $utilisateur): bool
    {
        if ($this->responsable_id === $utilisateur->getKey() || $this->assigne_par === $utilisateur->getKey()) {
            return true;
        }

        if ($this->piste !== null
            && ($this->piste->porteur_id === $utilisateur->getKey() || $this->piste->estCoCommercial($utilisateur))) {
            return true;
        }

        return $this->affectation !== null && $this->affectation->commercial_id === $utilisateur->getKey();
    }

    /**
     * Branche 'responsable_commercial' — releve de l'equipe si la piste ou
     * l'affectation en relevent, ou a defaut si le responsable en fait
     * partie (action sans parent, AMB-L3-03).
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        if ($equipeId === null) {
            return false;
        }

        if ($this->piste !== null && $this->piste->releveDeLequipe($equipeId)) {
            return true;
        }

        if ($this->affectation !== null && $this->affectation->releveDeLequipe($equipeId)) {
            return true;
        }

        return $this->responsable?->equipe_id === $equipeId;
    }

    /**
     * Mission BACKEND-L3c2 (couche HTTP) — scope de VISIBILITE de
     * GET /suivi/actions, MEME PATRON que
     * Modules\Suivi\Models\AffectationCompte::visiblesPar() et
     * Modules\Suivi\Models\DemandeAttribution::visiblesPar() : le Global
     * Scope de filiale (nature Commerciale, perimetreCommercial) reste
     * applique en amont, jamais retire ; cette methode le RESTREINT encore
     * pour 'commercial' (rattachement personnel OU acces au parent — meme
     * union que accessibleParCommercial(), transposee en requete) et
     * 'responsable_commercial' (equipe, meme union que releveDeLequipe()).
     * 'dg_filiale' et 'dirigeant_groupe' s'arretent au filtre de filiale
     * deja pose par le Global Scope. 'admin_groupe' seul : aucune branche
     * ne matche, l'ancre '1 = 0' ferme.
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->where(function (Builder $requete) use ($utilisateur): void {
            $requete->whereRaw('1 = 0');

            if (RolesCumules::unRoleParmi($utilisateur, ['commercial'])) {
                self::restreindrePourCommercial($requete, $utilisateur);
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial']) && $utilisateur->equipe_id !== null) {
                self::restreindrePourResponsable($requete, $utilisateur);
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale', 'dirigeant_groupe'])) {
                $requete->orWhereNotNull('filiale_id');
            }
        });
    }

    /**
     * Branche 'commercial' de visiblesPar() — extraite pour rester sous le
     * seuil de longueur de methode (PHPMD ExcessiveMethodLength). MEME
     * union que accessibleParCommercial() : rattachement personnel
     * (responsable ou assignateur) OU acces au parent (piste, via
     * core.affectation_piste, OU affectation, via
     * suivi.affectation_compte).
     *
     * @param  Builder<self>  $requete
     */
    private static function restreindrePourCommercial(Builder $requete, Utilisateur $utilisateur): void
    {
        $requete->orWhere('responsable_id', $utilisateur->getKey());
        $requete->orWhere('assigne_par', $utilisateur->getKey());

        $requete->orWhereExists(function ($sous) use ($utilisateur): void {
            $sous->selectRaw('1')
                ->from('core.affectation_piste as ap')
                ->whereColumn('ap.piste_id', 'suivi.action_suivi.piste_id')
                ->whereNull('ap.date_fin')
                ->where('ap.utilisateur_id', $utilisateur->getKey());
        });

        $requete->orWhereExists(function ($sous) use ($utilisateur): void {
            $sous->selectRaw('1')
                ->from('suivi.affectation_compte as ac')
                ->whereColumn('ac.id', 'suivi.action_suivi.affectation_id')
                ->where('ac.commercial_id', $utilisateur->getKey());
        });
    }

    /**
     * Branche 'responsable_commercial' de visiblesPar() — extraite pour la
     * meme raison. MEME union que releveDeLequipe() : responsable membre
     * de l'equipe, OU parent (piste/affectation) relevant de l'equipe.
     *
     * @param  Builder<self>  $requete
     */
    private static function restreindrePourResponsable(Builder $requete, Utilisateur $utilisateur): void
    {
        $requete->orWhereExists(function ($sous) use ($utilisateur): void {
            $sous->selectRaw('1')
                ->from('core.utilisateur as u')
                ->whereColumn('u.id', 'suivi.action_suivi.responsable_id')
                ->where('u.equipe_id', $utilisateur->equipe_id);
        });

        $requete->orWhereExists(function ($sous) use ($utilisateur): void {
            $sous->selectRaw('1')
                ->from('core.affectation_piste as ap')
                ->join('core.utilisateur as u', 'u.id', '=', 'ap.utilisateur_id')
                ->whereColumn('ap.piste_id', 'suivi.action_suivi.piste_id')
                ->whereNull('ap.date_fin')
                ->where('u.equipe_id', $utilisateur->equipe_id);
        });

        $requete->orWhereExists(function ($sous) use ($utilisateur): void {
            $sous->selectRaw('1')
                ->from('suivi.affectation_compte as ac')
                ->join('core.utilisateur as u', 'u.id', '=', 'ac.commercial_id')
                ->whereColumn('ac.id', 'suivi.action_suivi.affectation_id')
                ->where('u.equipe_id', $utilisateur->equipe_id);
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
