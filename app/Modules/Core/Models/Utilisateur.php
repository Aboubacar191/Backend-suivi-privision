<?php

namespace Modules\Core\Models;

use Database\Factories\Core\UtilisateurFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Modules\Core\Contracts\ExposeFilialesAutorisees;
use Modules\Core\Policies\Concerns\RolesCumules;
use Spatie\Permission\Traits\HasRoles;

/**
 * ARCHI-L1 § modele_donnees « core_utilisateur » et ADR-L1-01 : SEUL modele
 * authentifiable de l'application. REMPLACE App\Models\User (supprime), qui
 * n'est plus reference nulle part.
 *
 * N'utilise PAS le trait Modules\Core\Models\Concerns\AppartientAFiliale
 * (ADR-L1-04) : filiale_id est nullable (comptes groupe), et le
 * cloisonnement de cette table suit une regle PAR ROLE (equipe, filiale, ou
 * tout) que le Global Scope generique ne sait pas exprimer. Ce modele porte
 * donc lui-meme filialesAutorisees()/filialeId() du contrat
 * ExposeFilialesAutorisees, lu par le Global Scope des AUTRES modeles
 * (Modules\Core\Models\Scopes\FiltragePerimetreFiliale).
 */
class Utilisateur extends Authenticatable implements ExposeFilialesAutorisees
{
    use HasApiTokens;

    /** @use HasFactory<UtilisateurFactory> */
    use HasFactory;

    use HasRoles;
    use Notifiable;

    protected $table = 'core_utilisateur';

    /**
     * AUCUNE colonne remember_token (docs/schema-donnees.md, non
     * documentee) : neutralise le mecanisme « se souvenir de moi » de
     * Illuminate\Auth\Authenticatable, qui chercherait sinon une colonne
     * inexistante.
     */
    protected $rememberTokenName = '';

    protected $fillable = [
        'filiale_id',
        'equipe_id',
        'nom',
        'prenom',
        'email',
        'telephone',
        'fonction',
        'password',
        'deux_facteurs',
        'taux_remise_max',
        'actif',
        'derniere_connexion_at',
        'created_by',
        'updated_by',
    ];

    /**
     * CA-13 — ne figure dans aucune Resource, aucun log, aucun schema
     * OpenAPI.
     */
    protected $hidden = [
        'password',
    ];

    /**
     * ADR-L1-03 — memoisation PAR REQUETE HTTP, et rien d'autre. Remplie au
     * premier appel de filialesAutorisees(), rendue ensuite depuis cette
     * propriete d'INSTANCE. L'instance meurt avec la requete (Auth::user()
     * rend la meme instance durant toute la requete) ; la requete suivante
     * relit la table. AUCUN cache partage entre deux requetes : c'est ce qui
     * rend la coupure d'acces (CA-15) immediate par construction et non par
     * reglage de duree.
     *
     * @var list<int>|null
     */
    private ?array $filialesAutoriseesMemoisees = null;

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3) — memoisation PROPRE de
     * perimetreDeSupervision(), independante de $filialesAutoriseesMemoisees.
     * Chacun des trois ensembles a sa propre propriete : melanger leur
     * memoisation reviendrait a réintroduire un seul « perimetre » generique
     * (interdit par conventions.nommage_des_ensembles).
     *
     * @var list<int>|null
     */
    private ?array $perimetreDeSupervisionMemoise = null;

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3) — memoisation propre de
     * perimetreCommercial().
     *
     * @var list<int>|null
     */
    private ?array $perimetreCommercialMemoise = null;

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'deux_facteurs' => 'boolean',
            'taux_remise_max' => 'decimal:2',
            'actif' => 'boolean',
            'derniere_connexion_at' => 'datetime',
        ];
    }

    /**
     * ADR-L1-01 consequence (5) — la resolution automatique de fabrique ne
     * trouve pas UtilisateurFactory hors de App\Models : declaree
     * explicitement.
     */
    protected static function newFactory(): UtilisateurFactory
    {
        return UtilisateurFactory::new();
    }

    /**
     * @return BelongsTo<Filiale, $this>
     */
    public function filiale(): BelongsTo
    {
        return $this->belongsTo(Filiale::class, 'filiale_id');
    }

    /**
     * @return BelongsTo<Equipe, $this>
     */
    public function equipe(): BelongsTo
    {
        return $this->belongsTo(Equipe::class, 'equipe_id');
    }

    /**
     * @return HasMany<Equipe, $this>
     */
    public function equipesResponsable(): HasMany
    {
        return $this->hasMany(Equipe::class, 'responsable_id');
    }

    /**
     * Identifiants des equipes DIRIGEES (core_equipe.responsable_id), par
     * opposition a $this->equipe_id qui decrit l'appartenance d'un MEMBRE.
     * Un responsable_commercial qui dirige une equipe n'est pas forcement
     * lui-meme membre de cette equipe : $this->equipe_id vaut alors NULL,
     * et toute Policy/scope qui l'utilise pour trouver « l'equipe du
     * responsable » ne trouve jamais rien (BUG audit-UX F-05/F-06).
     *
     * @return list<int>
     */
    public function equipeIdsDirigees(): array
    {
        return $this->equipesResponsable()->pluck('id')->all();
    }

    /**
     * @return HasMany<PerimetreSupervision, $this>
     */
    public function perimetreSupervision(): HasMany
    {
        return $this->hasMany(PerimetreSupervision::class, 'utilisateur_id');
    }

    /**
     * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.filialesAutorisees —
     * union des ensembles de chaque role porte (conventions.roles_cumules) :
     *   - admin_groupe : toutes les filiales (core_filiale) ;
     *   - dirigeant_groupe : core_perimetre_supervision (peut etre VIDE — il
     *     ne voit alors rien, et surtout pas tout, cas limite n.2) ;
     *   - commercial / responsable_commercial / dg_filiale : sa propre
     *     filiale.
     * Jamais whereIn('filiale_id', [null]) pour un compte groupe : la liste
     * est construite a partir des roles portes, jamais de la colonne
     * filiale_id (cas limite n.1 de SPEC-L1).
     *
     * @return list<int>
     */
    public function filialesAutorisees(): array
    {
        if ($this->filialesAutoriseesMemoisees !== null) {
            return $this->filialesAutoriseesMemoisees;
        }

        $filiales = [];

        if ($this->hasRole('admin_groupe')) {
            $filiales = array_merge($filiales, Filiale::query()->pluck('id')->all());
        }

        if ($this->hasRole('dirigeant_groupe')) {
            // ARCHI-L7-ADDENDUM, ADR-L7-11 decision (7) — appelle
            // perimetreDeSupervision() au lieu de relire
            // core_perimetre_supervision : STRICTEMENT EQUIVALENT a
            // l'interieur de ce `if` (meme table, meme filtre, meme
            // colonne), et l'appel partage desormais la memoisation de
            // perimetreDeSupervision() au lieu de relire la table une
            // seconde fois. SANS cette de-duplication, Modules\Core\Http\
            // Middleware\ModuleActifSurLePerimetre (qui appelle
            // perimetreDeSupervision()) suivi du Global Scope (qui appelle
            // filialesAutorisees()) liraient core_perimetre_supervision
            // DEUX FOIS sur le chemin de consolidation, aggravant
            // BUG-L1-12 sur les deux routes les plus lourdes du lot.
            $filiales = array_merge($filiales, $this->perimetreDeSupervision());
        }

        if ($this->filiale_id !== null && $this->hasAnyRole(['commercial', 'responsable_commercial', 'dg_filiale'])) {
            $filiales[] = $this->filiale_id;
        }

        return $this->filialesAutoriseesMemoisees = array_values(array_unique($filiales));
    }

    /**
     * NULL pour un compte groupe (dirigeant_groupe, admin_groupe) —
     * docs/schema-donnees.md § core_utilisateur.
     */
    public function filialeId(): ?int
    {
        return $this->filiale_id;
    }

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3) — lecture NUE de
     * core_perimetre_supervision pour cet utilisateur, SANS AUCUNE UNION.
     * Rend [] si le compte ne porte pas dirigeant_groupe (et pour tout
     * autre compte : cas limite n.2 de SPEC-L1, un perimetre vide est un
     * etat legitime). C'est la SEULE lecture SQL de perimetre du systeme :
     * perimetreCommercial() et superviseFiliale() la consomment sans jamais
     * relire la table (seuils_qualite.requetes_max_resolution_perimetre=1).
     *
     * @return list<int>
     */
    public function perimetreDeSupervision(): array
    {
        if ($this->perimetreDeSupervisionMemoise !== null) {
            return $this->perimetreDeSupervisionMemoise;
        }

        if (! $this->hasRole('dirigeant_groupe')) {
            return $this->perimetreDeSupervisionMemoise = [];
        }

        return $this->perimetreDeSupervisionMemoise = PerimetreSupervision::query()
            ->where('utilisateur_id', $this->getKey())
            ->pluck('filiale_id')
            ->all();
    }

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3) — perimetre de CONTENU
     * COMMERCIAL : union des CONTRIBUTIONS des seuls roles porteurs d'un
     * droit commercial (standards.regle_de_composition_des_filtres,
     * CA-19).
     *   - commercial / responsable_commercial / dg_filiale versent
     *     [filiale_id] (leur propre filiale) ;
     *   - dirigeant_groupe verse perimetreDeSupervision() ;
     *   - admin_groupe verse l'ENSEMBLE VIDE — absence d'octroi (matrice du
     *     CDC section 6 : le tiret d'admin_groupe sur tiers/piste/activite/
     *     devis n'est pas une interdiction), element NEUTRE de l'union :
     *     il n'apporte rien et ne retire rien a ce qu'un autre role du meme
     *     compte apporte. Un `if hasRole(admin_groupe) return false` serait
     *     au contraire un element ABSORBANT, qui casserait le cumul
     *     admin_groupe + dirigeant_groupe voulu par le CDC (cas limite n.7
     *     de SPEC-L1) : cette branche n'existe donc PAS ici, volontairement.
     *
     * N'execute AUCUNE requete que perimetreDeSupervision() n'ait deja
     * executee.
     *
     * @return list<int>
     */
    public function perimetreCommercial(): array
    {
        if ($this->perimetreCommercialMemoise !== null) {
            return $this->perimetreCommercialMemoise;
        }

        $filiales = [];

        if ($this->filiale_id !== null && $this->hasAnyRole(['commercial', 'responsable_commercial', 'dg_filiale'])) {
            $filiales[] = $this->filiale_id;
        }

        $filiales = array_merge($filiales, $this->perimetreDeSupervision());

        // admin_groupe : ABSENCE D'OCTROI volontaire, ensemble vide, jamais
        // une branche « return [] » anticipee — voir le docbloc ci-dessus.

        return $this->perimetreCommercialMemoise = array_values(array_unique($filiales));
    }

    /**
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3) — SEULE porte d'entree
     * autorisee de la branche 'dirigeant_groupe' d'une Policy commerciale
     * (standards.forme_imposee_des_policies_commerciales). Ne consulte que
     * perimetreDeSupervision() : jamais un ensemble uni entre plusieurs
     * roles (invariant de non-contamination).
     */
    public function superviseFiliale(int $filialeId): bool
    {
        return in_array($filialeId, $this->perimetreDeSupervision(), true);
    }

    /**
     * ARCHI-L1 § filtres_cumules.filtre_2_perimetre, resolution 5 et
     * ADR-L1-03.tenue_de_CA_15 — narrowing VOLONTAIRE du perimetre memoise
     * pour la duree de la requete HTTP courante, appele par
     * Modules\Core\Http\Middleware\ContexteFiliale APRES avoir verifie que
     * $filialeId figure dans le perimetre complet (filialesAutorisees()).
     * Ne relit JAMAIS la base : c'est un retrecissement en memoire, jamais
     * un elargissement — l'appelant est seul responsable d'avoir verifie
     * l'appartenance au perimetre avant d'appeler cette methode.
     *
     * ARCHI-L1-ADDENDUM, ADR-L1-11 point (3) — devient une INTERSECTION
     * appliquee aux TROIS ensembles memoises, jamais une simple
     * affectation : sans quoi un ensemble encore non resolu au moment du
     * retrecissement (ex. perimetreCommercial() jamais appelee avant)
     * repartirait large au premier appel qui le resoudrait APRES coup. On
     * force donc la resolution des trois AVANT de les intersecter.
     */
    public function restreindreFilialesAutoriseesA(int $filialeId): void
    {
        // Force la resolution des trois ensembles AVANT tout retrecissement
        // (piege documente ci-dessus) — captures en variables locales
        // (list<int> non nullable, jamais les proprietes memoisees
        // directement) pour que l'intersection reste correctement typee.
        $filialesAutorisees = $this->filialesAutorisees();
        $perimetreDeSupervision = $this->perimetreDeSupervision();
        $perimetreCommercial = $this->perimetreCommercial();

        $this->filialesAutoriseesMemoisees = array_values(array_intersect($filialesAutorisees, [$filialeId]));
        $this->perimetreDeSupervisionMemoise = array_values(array_intersect($perimetreDeSupervision, [$filialeId]));
        $this->perimetreCommercialMemoise = array_values(array_intersect($perimetreCommercial, [$filialeId]));
    }

    /**
     * ADR-L1-04 (contrat gele) — core_utilisateur N'UTILISE PAS
     * AppartientAFiliale ni son Global Scope : la regle de visibilite n'est
     * pas « la filiale » mais « selon le role : son equipe, sa filiale, ou
     * tout ». Seul point d'entree autorise pour lister des utilisateurs
     * (Modules\Core\Services\ServiceUtilisateur) — un controleur qui
     * appellerait Utilisateur::query() directement est un defaut de revue.
     *
     * - responsable_commercial : les membres de SON equipe (equipe_id) ;
     * - dg_filiale : les utilisateurs de SA filiale ;
     * - admin_groupe : tous ;
     * - commercial, dirigeant_groupe : aucun (la Policy refuse avant meme
     *   que cette methode ne soit appelee — le repli ici est defensif,
     *   whereRaw('1 = 0') plutot qu'un tableau vide, pour rester un Builder
     *   composable).
     *
     * @return Builder<Utilisateur>
     */
    public static function visiblesPar(self $utilisateur): Builder
    {
        if (RolesCumules::unRoleParmi($utilisateur, ['admin_groupe'])) {
            return self::query();
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale']) && $utilisateur->filiale_id !== null) {
            return self::query()->where('filiale_id', $utilisateur->filiale_id);
        }

        if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial']) && $utilisateur->equipe_id !== null) {
            return self::query()->where('equipe_id', $utilisateur->equipe_id);
        }

        return self::query()->whereRaw('1 = 0');
    }
}
