<?php

namespace Modules\Core\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Modules\Core\Contracts\ExposeFilialesAutorisees;
use Spatie\Permission\Traits\HasRoles;

/**
 * ARCHI-L1 § modele_donnees « core.utilisateur » et ADR-L1-01 : SEUL modele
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
    use HasRoles;
    use Notifiable;

    protected $table = 'core.utilisateur';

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
     * @return HasMany<PerimetreSupervision, $this>
     */
    public function perimetreSupervision(): HasMany
    {
        return $this->hasMany(PerimetreSupervision::class, 'utilisateur_id');
    }

    /**
     * ARCHI-L1 § filtres_cumules.filtre_2_perimetre.filialesAutorisees —
     * union des ensembles de chaque role porte (conventions.roles_cumules) :
     *   - admin_groupe : toutes les filiales (core.filiale) ;
     *   - dirigeant_groupe : core.perimetre_supervision (peut etre VIDE — il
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
            $filiales = array_merge($filiales, PerimetreSupervision::query()
                ->where('utilisateur_id', $this->getKey())
                ->pluck('filiale_id')
                ->all());
        }

        if ($this->filiale_id !== null && $this->hasAnyRole(['commercial', 'responsable_commercial', 'dg_filiale'])) {
            $filiales[] = $this->filiale_id;
        }

        return $this->filialesAutoriseesMemoisees = array_values(array_unique($filiales));
    }

    /**
     * NULL pour un compte groupe (dirigeant_groupe, admin_groupe) —
     * docs/schema-donnees.md § core.utilisateur.
     */
    public function filialeId(): ?int
    {
        return $this->filiale_id;
    }
}
