<?php

namespace Modules\Core\Models;

use Database\Factories\Core\DevisFactory;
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
 * ARCHI-L2 § modele_donnees « core_devis » — docs/schema-donnees.md
 * lignes 319-329. EN-TETE SEUL en L2 : les lignes (suivi_ligne_devis) sont
 * L4 — ce modele existe et fonctionne sans elles (EF-P1.6, mode autonome
 * Pilocom).
 *
 * LES TOTAUX SONT STOCKES SUR L'EN-TETE ET FONT AUTORITE (ADR-L2-05). Qui
 * les ecrit depend du module installe : en L2 ils sont SAISIS (FormRequest,
 * mission separee) ; en L4 ils sont RECALCULES par Suivi\Services\CalculDevis.
 * Ce modele ne lit JAMAIS suivi_ligne_devis.
 *
 * AUCUNE numerotation en L2 (RG-32 et core_compteur_devis sont L4,
 * AMB-L2-05) : numero reste NULL sauf devis externe.
 *
 * SUPPRESSION PHYSIQUE INTERDITE (RG-22) : un devis sort par statut, aucun
 * SoftDeletes.
 *
 * @property int $id
 * @property int $filiale_id
 * @property int $piste_id
 * @property string|null $numero
 * @property int $version
 * @property int|null $parent_id
 * @property int|null $contact_destinataire_id
 * @property Carbon|null $date_emission
 * @property Carbon|null $date_validite
 * @property Carbon|null $date_acceptation
 * @property int $total_ht
 * @property int $total_tva
 * @property int $total_ttc
 * @property int $total_recurrent_mensuel_ht
 * @property int|null $duree_engagement_mois
 * @property string $devise
 * @property string $remise_globale
 * @property string $statut
 * @property string|null $pdf_path
 * @property string|null $bon_accord_path Amendement MOA du 17/09/2026 (EF-11.15).
 *                                        NE DOIT JAMAIS SORTIR DE L'API : aucune Resource ne l'expose (voir
 *                                        DevisResource, qui rend bon_accord_url a la place).
 * @property string|null $mode_remise
 * @property bool $externe
 * @property int|null $created_by
 * @property int|null $updated_by
 */
class Devis extends Model
{
    use AppartientAFiliale;

    /** @use HasFactory<DevisFactory> */
    use HasFactory;

    protected $table = 'core_devis';

    protected $fillable = [
        'filiale_id',
        'piste_id',
        'numero',
        'version',
        'parent_id',
        'contact_destinataire_id',
        'date_emission',
        'date_validite',
        'date_acceptation',
        'total_ht',
        'total_tva',
        'total_ttc',
        'total_recurrent_mensuel_ht',
        'duree_engagement_mois',
        'devise',
        'remise_globale',
        'statut',
        'pdf_path',
        'bon_accord_path',
        'mode_remise',
        'externe',
        'created_by',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'date_emission' => 'date',
            'date_validite' => 'date',
            'date_acceptation' => 'date',
            'total_ht' => 'integer', // FCFA entier (CLAUDE.md regle 6)
            'total_tva' => 'integer',
            'total_ttc' => 'integer',
            'total_recurrent_mensuel_ht' => 'integer',
            'duree_engagement_mois' => 'integer',
            'remise_globale' => 'decimal:2', // pourcentage, pas un montant
            'externe' => 'boolean',
        ];
    }

    /**
     * ARCHI-L2 § conventions.nature_de_cloisonnement_des_dix_tables_de_L2.
     */
    public function natureCloisonnement(): NatureCloisonnement
    {
        return NatureCloisonnement::Commerciale;
    }

    protected static function newFactory(): DevisFactory
    {
        return DevisFactory::new();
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
     * @return BelongsTo<self, $this>
     */
    public function parent(): BelongsTo
    {
        return $this->belongsTo(self::class, 'parent_id');
    }

    /**
     * @return HasMany<self, $this>
     */
    public function versions(): HasMany
    {
        return $this->hasMany(self::class, 'parent_id');
    }

    /**
     * @return BelongsTo<Contact, $this>
     */
    public function contactDestinataire(): BelongsTo
    {
        return $this->belongsTo(Contact::class, 'contact_destinataire_id');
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
     * ARCHI-L2 § ADR-L2-02 — un devis n'a pas de porteur propre : son acces
     * se DERIVE ENTIEREMENT de sa piste (piste_id NOT NULL). Predicats du
     * MODELE, appeles depuis DevisPolicy.
     */
    public function appartientA(Utilisateur $utilisateur): bool
    {
        return $this->piste->porteur_id === $utilisateur->getKey() || $this->piste->estCoCommercial($utilisateur);
    }

    public function releveDeLequipe(?int $equipeId): bool
    {
        return $this->piste->releveDeLequipe($equipeId);
    }

    /**
     * Correctif audit-UX F-06, meme raison que Piste::releveDUneDesEquipes() :
     * l'equipe pertinente d'un responsable_commercial est celle qu'il
     * DIRIGE (Utilisateur::equipeIdsDirigees()), jamais $utilisateur->equipe_id.
     *
     * @param  list<int>  $equipeIds
     */
    public function releveDUneDesEquipes(array $equipeIds): bool
    {
        return $this->piste->releveDUneDesEquipes($equipeIds);
    }

    /**
     * BUG DE SECURITE CORRIGE (meme classe que celui deja corrige sur
     * Modules\Core\Models\Activite::visiblesPar()) —
     * Modules\Core\Http\Controllers\DevisController::index() ne filtrait
     * jusqu'ici QUE par filiale_id (Global Scope Modules\Core\Models\Scopes\
     * FiltragePerimetreFiliale, cf. Utilisateur::perimetreCommercial()) : un
     * commercial recevait TOUS les devis de sa filiale, y compris ceux de
     * pistes ou il n'est ni porteur ni co-commercial. Ce predicat FERME cette
     * fuite en transposant en requete, pour la LISTE paginee, EXACTEMENT la
     * meme semantique que appartientA() et releveDeLequipe() ci-dessus
     * (instances uniques, deja correctes et INCHANGEES) — MEME geste que
     * Activite::visiblesPar() et Piste::visiblesPar() (deja livres),
     * reutilisant la MEME definition de co-commercial
     * (core_affectation_piste, role='co_commercial', date_fin IS NULL) que
     * Piste::estCoCommercial(), sans en ecrire une variante parallele.
     *
     * Un devis n'a pas d'auteur propre (piste_id NOT NULL, contrairement a
     * Activite::piste_id qui est NULLABLE) : la branche 'commercial' ne
     * porte donc QUE sur le porteur/co-commercial de la piste rattachee,
     * jamais sur un auteur de devis qui n'existe pas (voir appartientA()
     * ci-dessus et le docbloc de DevisPolicy).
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
     *   ce module) et avec DevisPolicy::view() ('admin_groupe' => false).
     *
     * Les filtres optionnels de la requete (statut, piste_id, tiers_id, du,
     * au) restent appliques par le controleur EN SUS (ET logique) de cet
     * ensemble deja restreint : ce ne sont que des raffinements, jamais un
     * remplacement de la borne de visibilite.
     *
     * @return Builder<self>
     */
    public static function visiblesPar(Utilisateur $utilisateur): Builder
    {
        return self::query()->where(function (Builder $requete) use ($utilisateur): void {
            $requete->whereRaw('1 = 0');

            if (RolesCumules::unRoleParmi($utilisateur, ['commercial'])) {
                $requete->orWhereExists(function ($sous) use ($utilisateur): void {
                    $sous->selectRaw('1')
                        ->from('core_piste as p')
                        ->whereColumn('p.id', 'core_devis.piste_id')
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

            if (RolesCumules::unRoleParmi($utilisateur, ['responsable_commercial'])) {
                $equipeIdsDirigees = $utilisateur->equipeIdsDirigees();

                if ($equipeIdsDirigees !== []) {
                    $requete->orWhereExists(function ($sous) use ($equipeIdsDirigees): void {
                        $sous->selectRaw('1')
                            ->from('core_piste as p2')
                            ->join('core_affectation_piste as ap2', 'ap2.piste_id', '=', 'p2.id')
                            ->join('core_utilisateur as u2', 'u2.id', '=', 'ap2.utilisateur_id')
                            ->whereColumn('p2.id', 'core_devis.piste_id')
                            ->whereNull('ap2.date_fin')
                            ->whereIn('u2.equipe_id', $equipeIdsDirigees);
                    });
                }
            }

            if (RolesCumules::unRoleParmi($utilisateur, ['dg_filiale', 'dirigeant_groupe'])) {
                $requete->orWhereNotNull('filiale_id');
            }
        });
    }
}
