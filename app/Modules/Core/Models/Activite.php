<?php

namespace Modules\Core\Models;

use Database\Factories\Core\ActiviteFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Modules\Core\Enums\NatureCloisonnement;
use Modules\Core\Models\Concerns\AppartientAFiliale;
use Modules\Core\Policies\Concerns\RolesCumules;

/**
 * ARCHI-L2 § modele_donnees « core_activite » — docs/schema-donnees.md
 * lignes 304-309. TABLE LA PLUS VOLUMINEUSE DE L2.
 *
 * date_heure accepte le passe comme le futur (contrainte RG-10 « jamais
 * dans le futur » revoquee le 2026-12-02) : Modification libre pendant
 * delai_modification_activite_heures, puis correctif : une NOUVELLE ligne
 * portant correctif_de_id, la ligne d'origine n'est jamais ecrasee (RG-22).
 *
 * SUPPRESSION PHYSIQUE INTERDITE (RG-22) : aucun SoftDeletes. `statut`
 * (migration 2026_12_02_000057) porte desormais l'annulation d'une activite
 * PLANIFIEE (non encore passee) — ALIGNE sur suivi_action_suivi.statut
 * (realisee/annulee), calcule et stocke par Core\Services\
 * EnregistrementActivite, jamais recalcule a la lecture.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int|null $piste_id
 * @property int $tiers_id
 * @property int $type_activite_id
 * @property Carbon $date_heure
 * @property string $statut
 * @property string|null $motif_annulation
 * @property int|null $duree_minutes
 * @property string $objet
 * @property string|null $compte_rendu
 * @property int $auteur_id
 * @property float|null $latitude
 * @property float|null $longitude
 * @property int|null $correctif_de_id
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Activite extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<ActiviteFactory> */
    use HasFactory;

    protected $table = 'core_activite';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'tiers_id',
        'type_activite_id',
        'date_heure',
        'statut',
        'motif_annulation',
        'duree_minutes',
        'objet',
        'compte_rendu',
        'auteur_id',
        'latitude',
        'longitude',
        'correctif_de_id',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'date_heure' => 'datetime',
            'duree_minutes' => 'integer',
            'latitude' => 'decimal:7',
            'longitude' => 'decimal:7',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): ActiviteFactory
    {
        return ActiviteFactory::new();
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
     * @return BelongsTo<Tiers, $this>
     */
    public function tiers(): BelongsTo
    {
        return $this->belongsTo(Tiers::class, 'tiers_id');
    }

    /**
     * @return BelongsTo<TypeActivite, $this>
     */
    public function typeActivite(): BelongsTo
    {
        return $this->belongsTo(TypeActivite::class, 'type_activite_id');
    }

    /**
     * @return BelongsTo<Utilisateur, $this>
     */
    public function auteur(): BelongsTo
    {
        return $this->belongsTo(Utilisateur::class, 'auteur_id');
    }

    /**
     * @return BelongsTo<self, $this>
     */
    public function correctifDe(): BelongsTo
    {
        return $this->belongsTo(self::class, 'correctif_de_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function correctifs(): HasMany
    {
        return $this->hasMany(self::class, 'correctif_de_id');
    }

    /**
     * @return HasMany<ParticipantActivite, $this>
     */
    public function participants(): HasMany
    {
        return $this->hasMany(ParticipantActivite::class, 'activite_id');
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
     * ARCHI-L2 § ADR-L2-02, branche 'commercial' d'ActivitePolicy — l'auteur
     * voit toujours ce qu'il a saisi ; a defaut, l'acces se DERIVE de la
     * piste rattachee (porteur ou co-commercial), quand elle existe
     * (piste_id NULLABLE : prospection amont, EF-5.7). Predicat du MODELE.
     */
    public function appartientA(Utilisateur $utilisateur): bool
    {
        if ($this->auteur_id === $utilisateur->getKey()) {
            return true;
        }

        return $this->piste !== null
            && ($this->piste->porteur_id === $utilisateur->getKey() || $this->piste->estCoCommercial($utilisateur));
    }

    /**
     * Branche 'responsable_commercial' — l'activite releve de l'equipe si sa
     * piste en releve, ou a defaut si son auteur en fait partie (activite
     * sans piste, prospection amont).
     */
    public function releveDeLequipe(?int $equipeId): bool
    {
        if ($equipeId === null) {
            return false;
        }

        if ($this->piste !== null && $this->piste->releveDeLequipe($equipeId)) {
            return true;
        }

        return $this->auteur?->equipe_id === $equipeId;
    }

    /**
     * BUG DE SECURITE CORRIGE (fuite entre collegues de la meme filiale) —
     * Modules\Core\Http\Controllers\ActiviteController::index() ne filtrait
     * jusqu'ici QUE par filiale_id (Global Scope Modules\Core\Models\Scopes\
     * FiltragePerimetreFiliale, cf. Utilisateur::perimetreCommercial()) : un
     * commercial recevait TOUTES les activites de sa filiale, y compris
     * celles de ses collegues sur des pistes ou il n'est ni auteur, ni
     * porteur, ni co-commercial. Ce predicat FERME cette fuite en
     * transposant en requete, pour la LISTE paginee, EXACTEMENT la meme
     * semantique que appartientA() et releveDeLequipe() ci-dessus
     * (instances uniques, deja correctes et INCHANGEES) — MEME geste que
     * Modules\Core\Models\Piste::visiblesPar() (deja livre), reutilisant la
     * MEME definition de co-commercial (core_affectation_piste,
     * role='co_commercial', date_fin IS NULL) que Piste::estCoCommercial(),
     * sans en ecrire une variante parallele.
     *
     * Le Global Scope de filiale reste applique EN AMONT (cette methode
     * n'appelle jamais withoutGlobalScope()) et reste la PREMIERE couche :
     * - dg_filiale et dirigeant_groupe s'arretent deja a ce filtre de
     *   filiale (perimetreCommercial() / perimetreDeSupervision()) : leur
     *   branche ci-dessous n'ajoute donc AUCUNE restriction supplementaire,
     *   elle se contente de ne pas fermer l'ensemble deja borne.
     * - admin_groupe : aucune branche ne matche, l'ancre '1 = 0' ferme —
     *   coherent avec perimetreCommercial() qui lui rend deja l'ensemble
     *   vide (nature Commerciale, meme exclusion que partout ailleurs dans
     *   ce module).
     *
     * Les filtres optionnels de la requete (piste_id, tiers_id, type_id,
     * du, au) restent appliques par le controleur EN SUS (ET logique) de
     * cet ensemble deja restreint : ce ne sont que des raffinements, jamais
     * un remplacement de la borne de visibilite.
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->where(function (Builder $requete) use ($utilisateur): void {
            $requete->whereRaw('1 = 0');

            if (RolesCumules::unRoleParmi($utilisateur, ['commercial'])) {
                $requete->orWhere('auteur_id', $utilisateur->getKey());
                $requete->orWhereExists(function ($sous) use ($utilisateur): void {
                    $sous->selectRaw('1')
                        ->from('core_piste as p')
                        ->whereColumn('p.id', 'core_activite.piste_id')
                        ->where(function ($condition) use ($utilisateur): void {
                            $condition->where('p.porteur_id', $utilisateur->getKey())
                                ->orWhereExists(function ($sousSous) use ($utilisateur): void {
                                    $sousSous->selectRaw('1')
                                        ->from('core_affectation_piste as ap')
                                        ->whereColumn('ap.piste_id', 'p.id')
                                        ->where('ap.role', 'co_commercial')
                                        ->whereNull('ap.date_fin')
                                        ->where('ap.utilisateur_id', $utilisateur->getKey());
                                });
                        });
                });
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial']) && $utilisateur->equipe_id !== null) {
                $requete->orWhereExists(function ($sous) use ($utilisateur): void {
                    $sous->selectRaw('1')
                        ->from('core_utilisateur as au')
                        ->whereColumn('au.id', 'core_activite.auteur_id')
                        ->where('au.equipe_id', $utilisateur->equipe_id);
                });
                $requete->orWhereExists(function ($sous) use ($utilisateur): void {
                    $sous->selectRaw('1')
                        ->from('core_piste as p2')
                        ->join('core_affectation_piste as ap2', 'ap2.piste_id', '=', 'p2.id')
                        ->join('core_utilisateur as u2', 'u2.id', '=', 'ap2.utilisateur_id')
                        ->whereColumn('p2.id', 'core_activite.piste_id')
                        ->whereNull('ap2.date_fin')
                        ->where('u2.equipe_id', $utilisateur->equipe_id);
                });
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale', 'dirigeant_groupe'])) {
                $requete->orWhereNotNull('filiale_id');
            }
        });
    }
}
