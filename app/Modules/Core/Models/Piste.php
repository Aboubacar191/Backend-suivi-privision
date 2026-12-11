<?php

namespace Modules\Core\Models;

use Database\Factories\Core\PisteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § modele_donnees « core_piste » — docs/schema-donnees.md
 * lignes 219-227.
 *
 * AUCUNE colonne equipe_id (ADR-L0-11) : l'equipe d'une piste se DERIVE des
 * intervenants actifs de core_affectation_piste. Pas de scope de derivation
 * ici : hors perimetre de cette mission (Policies/Services).
 *
 * porteur_id est une valeur COURANTE DENORMALISEE, la source de verite etant
 * core_affectation_piste. L'invariant (porteur_id == utilisateur_id de
 * l'unique ligne role='porteur' AND date_fin IS NULL) est verrouille par
 * Core\Services\AffectationPiste (mission separee), pas par ce modele.
 *
 * SUPPRESSION PHYSIQUE INTERDITE (RG-22) : archive = true, aucun SoftDeletes.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $tiers_id
 * @property string $intitule
 * @property string|null $besoin
 * @property int|null $budget_alloue
 * @property string|null $contraintes
 * @property Carbon|null $date_decision_estimee
 * @property int|null $origine_contact_id
 * @property string|null $premier_contact_nom
 * @property string|null $premier_contact_fonction
 * @property int|null $premier_contact_pouvoir
 * @property Carbon|null $date_premier_contact
 * @property string $statut
 * @property int|null $motif_id
 * @property string $concurrence
 * @property int $porteur_id
 * @property bool $archive
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Piste extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<PisteFactory> */
    use HasFactory;

    protected $table = 'core_piste';

    protected $fillable = [
        'filiale_id',
        'tiers_id',
        'intitule',
        'besoin',
        'budget_alloue',
        'contraintes',
        'date_decision_estimee',
        'origine_contact_id',
        'premier_contact_nom',
        'premier_contact_fonction',
        'premier_contact_pouvoir',
        'date_premier_contact',
        'statut',
        'motif_id',
        'concurrence',
        'porteur_id',
        'archive',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'budget_alloue' => 'integer',
            'date_decision_estimee' => 'date',
            'premier_contact_pouvoir' => 'integer',
            'date_premier_contact' => 'date',
            'archive' => 'boolean',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): PisteFactory
    {
        return PisteFactory::new();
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
     * @return BelongsTo<OrigineContact, $this>
     */
    public function origineContact(): BelongsTo
    {
        return $this->belongsTo(OrigineContact::class, 'origine_contact_id');
    }

    /**
     * @return BelongsTo<MotifPerte, $this>
     */
    public function motif(): BelongsTo
    {
        return $this->belongsTo(MotifPerte::class, 'motif_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function porteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'porteur_id');
    }

    /**
     * @return HasMany<AffectationPiste, $this>
     */
    public function affectations(): HasMany
    {
        return $this->hasMany(AffectationPiste::class, 'piste_id');
    }

    /**
     * docs/securite-droits.md § « Derivation de l'equipe d'une piste »
     * (ADR-L0-11) — intervenants ACTIFS (date_fin IS NULL), porteur et
     * co-commerciaux. Source de PistePolicy::estCoCommercial() et
     * ::releveDeLequipe() : jamais une colonne denormalisee.
     *
     * @return HasMany<AffectationPiste, $this>
     */
    public function affectationsActives(): HasMany
    {
        return $this->hasMany(AffectationPiste::class, 'piste_id')->whereNull('date_fin');
    }

    /**
     * @return HasMany<PisteCategorieSolution, $this>
     */
    public function categoriesSolution(): HasMany
    {
        return $this->hasMany(PisteCategorieSolution::class, 'piste_id');
    }

    /**
     * @return HasMany<HistoriqueStatutPiste, $this>
     */
    public function historiqueStatuts(): HasMany
    {
        return $this->hasMany(HistoriqueStatutPiste::class, 'piste_id');
    }

    /**
     * Audit du 2026-12-02 (pipeline commercial, KPI « Gagné ce mois ») —
     * date REELLE du passage au statut 'gagnee', jamais 'updated_at' (qui se
     * rafraichit sur TOUTE modification ulterieure de la piste, pas
     * seulement le gain). latestOfMany() : relation eager-chargeable SANS
     * N+1 (une seule requete groupee via loadMissing, meme patron que les
     * autres relations de ce modele).
     *
     * @return HasOne<HistoriqueStatutPiste, $this>
     */
    public function derniereTransitionGagnee(): HasOne
    {
        return $this->hasOne(HistoriqueStatutPiste::class, 'piste_id')
            ->where('nouveau_statut', 'gagnee')
            ->latestOfMany('date');
    }

    /**
     * @return HasMany<Activite, $this>
     */
    public function activites(): HasMany
    {
        return $this->hasMany(Activite::class, 'piste_id');
    }

    /**
     * @return HasMany<Devis, $this>
     */
    public function devis(): HasMany
    {
        return $this->hasMany(Devis::class, 'piste_id');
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

    /**
     * RG-02, EF-7.2 — ARCHI-L2 § ADR-L2-02, appelee depuis la branche
     * 'commercial' de PistePolicy. $utilisateur est co-commercial (pas
     * porteur) si une affectation ACTIVE role='co_commercial' le rattache.
     * Predicat du MODELE, pas de la Policy : GARDE 1 (aucun flot de
     * controle dans un fichier de Policy) ne s'applique pas ici.
     */
    public function estCoCommercial(Utilisateur $utilisateur): bool
    {
        return $this->affectationsActives
            ->where('role', 'co_commercial')
            ->contains(fn (AffectationPiste $affectation): bool => $affectation->utilisateur_id === $utilisateur->getKey());
    }

    /**
     * ARCHI-L5 § ADR-L5-07 — predicat 'commercial' des Policies de pilotage
     * portant sur un objet « de piste » (entree_pipeline, evaluation,
     * probabilite_historique) : $objet->piste->estIntervenantActif($u),
     * derive de core_affectation_piste SANS date_fin, porteur OU
     * co-commercial, jamais une colonne denormalisee. Union de
     * porteur_id === $utilisateur->id et estCoCommercial(), EXACTEMENT le
     * predicat deja recopie six fois dans PistePolicy (view/update/
     * changerStatut/archiver) : nomme ici pour que pilotage n'ait pas a le
     * reecrire depuis zero.
     */
    public function estIntervenantActif(Utilisateur $utilisateur): bool
    {
        return $this->porteur_id === $utilisateur->getKey() || $this->estCoCommercial($utilisateur);
    }

    /**
     * docs/securite-droits.md § « Derivation de l'equipe d'une piste »
     * (ADR-L0-11, correction du 14/09/2026) — une piste RELEVE D'UNE EQUIPE
     * si au moins un de ses intervenants actifs (porteur OU co-commercial)
     * appartient a cette equipe. AUCUNE colonne equipe_id : $equipeId===null
     * refuse toujours (un responsable_commercial sans equipe ne voit rien).
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        return $equipeId !== null
            && $this->affectationsActives->contains(
                fn (AffectationPiste $affectation): bool => $affectation->utilisateur?->equipe_id === $equipeId
            );
    }

    /**
     * Variante de releveDeLequipe() pour un responsable_commercial, dont
     * l'equipe pertinente n'est PAS $utilisateur->equipe_id (appartenance
     * d'un membre) mais les equipes qu'il DIRIGE
     * (Utilisateur::equipeIdsDirigees(), core_equipe.responsable_id) —
     * correctif audit-UX F-05 : un responsable n'est pas necessairement
     * lui-meme membre de l'equipe qu'il dirige, et passer son equipe_id
     * (souvent NULL) a releveDeLequipe() la faisait toujours echouer.
     *
     * @param  list<int>  $equipeIds
     */
    public function releveDUneDesEquipes(array $equipeIds): bool
    {
        if ($equipeIds === []) {
            return false;
        }

        return $this->affectationsActives->contains(
            fn (AffectationPiste $affectation): bool => in_array($affectation->utilisateur?->equipe_id, $equipeIds, true)
        );
    }

    /**
     * API-L2 operationId=listerPistes — « LA VISIBILITE N'EST PAS UN FILTRE
     * DE CONFORT : un commercial ne voit que les pistes dont il est porteur
     * ou co-commercial ; un responsable, celles de son equipe DERIVEE des
     * intervenants actifs. » MEME semantique que PistePolicy::view()
     * (non reecrite, elle-meme sur des instances uniques), transposee en
     * requete pour la LISTE paginee. Meme geste et meme raison que
     * Modules\Core\Models\Utilisateur::visiblesPar() (deja livre) : le
     * Global Scope Modules\Core\Models\Scopes\FiltragePerimetreFiliale ne
     * filtre QUE par filiale (perimetreCommercial()), jamais par
     * intervenant — il reste applique en AMONT de cette methode (elle
     * n'appelle jamais withoutGlobalScope()), cette methode le RESTREINT
     * encore pour commercial/responsable_commercial. dg_filiale et
     * dirigeant_groupe s'arretent au filtre de filiale deja pose par le
     * Global Scope (aucune restriction supplementaire ici). admin_groupe :
     * aucune branche ne matche, l'ancre '1 = 0' ferme — coherent avec
     * perimetreCommercial() qui lui rend deja l'ensemble vide.
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->where(function (Builder $requete) use ($utilisateur): void {
            $requete->whereRaw('1 = 0');

            if (RolesCumules::unRoleParmi($utilisateur, ['commercial'])) {
                $requete->orWhere('porteur_id', $utilisateur->getKey());
                $requete->orWhereExists(function ($sous) use ($utilisateur): void {
                    $sous->selectRaw('1')
                        ->from('core_affectation_piste as ap')
                        ->whereColumn('ap.piste_id', 'core_piste.id')
                        ->where('ap.role', 'co_commercial')
                        ->whereNull('ap.date_fin')
                        ->where('ap.utilisateur_id', $utilisateur->getKey());
                });
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial'])) {
                $equipeIdsDirigees = $utilisateur->equipeIdsDirigees();

                if ($equipeIdsDirigees !== []) {
                    $requete->orWhereExists(function ($sous) use ($equipeIdsDirigees): void {
                        $sous->selectRaw('1')
                            ->from('core_affectation_piste as ap')
                            ->join('core_utilisateur as u', 'u.id', '=', 'ap.utilisateur_id')
                            ->whereColumn('ap.piste_id', 'core_piste.id')
                            ->whereNull('ap.date_fin')
                            ->whereIn('u.equipe_id', $equipeIdsDirigees);
                    });
                }
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale', 'dirigeant_groupe'])) {
                $requete->orWhereNotNull('filiale_id');
            }
        });
    }
}
