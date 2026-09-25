<?php

namespace Modules\Suivi\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\DonneeInvalideMetier;
use Modules\Core\Models\Devis;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Models\Article;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Models\ValidationDevis;

/**
 * ARCHI-L4 § conventions.services_imposes — Suivi\Services\LigneDevis
 * (RG-30, ADR-L4-03). API-L4 PUT /suivi/devis/{id}/lignes : REMPLACEMENT
 * D'ENSEMBLE des lignes d'un devis, puis recalcul des cinq totaux de
 * l'en-tete via Modules\Suivi\Services\CalculDevis (RG-34), DANS UNE SEULE
 * TRANSACTION. SEUL endroit du projet qui lit article.prix_ht,
 * article.taux_tva et article.designation pour les COPIER sur une ligne
 * (RG-30) — apres cet instant, aucun chemin de lecture ne repasse par
 * l'article.
 *
 * SUPPRESSION PHYSIQUE DES LIGNES RETIREES : exception NOMMEE et BORNEE a
 * RG-22 (ARCHI-L4 standards.suppression_physique), interne a cette
 * transaction — ce sont des lignes de composition d'un BROUILLON, pas des
 * faits commerciaux. Aucune route DELETE : le seul chemin d'ecriture est ce
 * remplacement.
 *
 * RG-33 — TROIS FILETS : (1) le statut du devis est verifie ICI avant toute
 * ecriture (garantirModifiable) ; (2) le TRIGGER PostgreSQL
 * trg_ligne_devis_immuable refuse la meme operation au niveau de la base
 * (SQLSTATE 23000), traduit ci-dessous en 409 'devis_non_modifiable' —
 * JAMAIS un 500 ; (3) la Policy couvre la route (LigneDevisPolicy, deja
 * livree).
 */
class LigneDevis
{
    private const MAX_LIGNES = 200;

    private const SQLSTATE_VIOLATION_INTEGRITE = '23000';

    public function __construct(
        private readonly CalculDevis $calculDevis,
        private readonly ParametreFiliale $parametreFiliale,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $lignesDonnees
     * @return Collection<int, LigneDevisModele>
     */
    public function remplacer(Devis $devis, array $lignesDonnees, ?string $remiseGlobale, Utilisateur $auteur): Collection
    {
        $this->garantirModifiable($devis);

        // Filet DEFENSIF pour un appel interne qui ne serait pas passe par
        // la FormRequest (deja bornee a 200 elements) — API-L4, code
        // 'trop_de_lignes'.
        if (count($lignesDonnees) > self::MAX_LIGNES) {
            throw new DonneeInvalideMetier(
                'trop_de_lignes',
                'Un devis ne peut pas porter plus de 200 lignes (ARCHI-L4 standards.pagination).'
            );
        }

        $lignesLibresAutorisees = $this->parametreFiliale->lignesLibresAutorisees((int) $devis->filiale_id);

        $resolues = [];
        foreach ($lignesDonnees as $position => $donnee) {
            $resolues[] = $this->resoudreLigne($donnee, $position, $lignesLibresAutorisees);
        }

        try {
            return DB::transaction(fn (): Collection => $this->executerRemplacement($devis, $resolues, $remiseGlobale, $auteur));
        } catch (QueryException $exception) {
            throw $this->traduireOuRelancer($exception, $devis);
        }
    }

    /**
     * CORPS de la fermeture DB::transaction() de remplacer() — EXTRAIT SANS
     * EN SORTIR : appelee DEPUIS l'intérieur de la fermeture (au-dessus),
     * ses trois ecritures (delete, creerLignes(), sauvegarderTotaux())
     * s'executent donc TOUJOURS dans la MEME transaction, jamais en dehors
     * (ADR-L4-03, RG-30 — UNE SEULE TRANSACTION pour le remplacement
     * d'ensemble ET le recalcul des totaux de l'en-tete).
     *
     * @param  list<array{article_id: ?int, section: ?string, designation: string, quantite: string, prix_unitaire_ht: int, remise_pct: string, taux_tva: string, total_ht: int, ordre: int, recurrent: bool, periodicite: ?string}>  $resolues
     * @return Collection<int, LigneDevisModele>
     */
    private function executerRemplacement(Devis $devis, array $resolues, ?string $remiseGlobale, Utilisateur $auteur): Collection
    {
        LigneDevisModele::query()->where('devis_id', $devis->getKey())->delete();

        $lignesCreees = $this->creerLignes($devis, $resolues, $auteur);

        $this->sauvegarderTotaux($devis, $resolues, $remiseGlobale, $auteur);

        return $lignesCreees->sortBy([['ordre', 'asc'], ['id', 'asc']])->values();
    }

    /**
     * ECRITURE (create par lot) — appelee UNIQUEMENT depuis
     * executerRemplacement(), donc TOUJOURS a l'interieur de la transaction
     * de remplacer().
     *
     * @param  list<array{article_id: ?int, section: ?string, designation: string, quantite: string, prix_unitaire_ht: int, remise_pct: string, taux_tva: string, total_ht: int, ordre: int, recurrent: bool, periodicite: ?string}>  $resolues
     * @return Collection<int, LigneDevisModele>
     */
    private function creerLignes(Devis $devis, array $resolues, Utilisateur $auteur): Collection
    {
        $lignesCreees = collect();

        foreach ($resolues as $donnee) {
            $lignesCreees->push(LigneDevisModele::query()->create([
                'filiale_id' => $devis->filiale_id,
                'devis_id' => $devis->getKey(),
                'article_id' => $donnee['article_id'],
                'section' => $donnee['section'],
                'designation' => $donnee['designation'],
                'quantite' => $donnee['quantite'],
                'prix_unitaire_ht' => $donnee['prix_unitaire_ht'],
                'remise_pct' => $donnee['remise_pct'],
                'taux_tva' => $donnee['taux_tva'],
                'total_ht' => $donnee['total_ht'],
                'ordre' => $donnee['ordre'],
                'created_by' => $auteur->getKey(),
                'updated_by' => $auteur->getKey(),
            ]));
        }

        return $lignesCreees;
    }

    /**
     * RG-34 — recalcule les cinq totaux de l'en-tete (Modules\Suivi\
     * Services\CalculDevis) et les ECRIT (save()) — appelee UNIQUEMENT
     * depuis executerRemplacement(), donc TOUJOURS a l'interieur de la
     * transaction de remplacer() : le devis ne peut jamais rester avec des
     * lignes remplacees et des totaux perimes (ni l'inverse).
     *
     * @param  list<array{article_id: ?int, section: ?string, designation: string, quantite: string, prix_unitaire_ht: int, remise_pct: string, taux_tva: string, total_ht: int, ordre: int, recurrent: bool, periodicite: ?string}>  $resolues
     */
    private function sauvegarderTotaux(Devis $devis, array $resolues, ?string $remiseGlobale, Utilisateur $auteur): void
    {
        $remiseGlobaleEffective = $remiseGlobale ?? (string) $devis->remise_globale;

        $pourCalcul = array_map(static fn (array $donnee): array => [
            'total_ht' => $donnee['total_ht'],
            'taux_tva' => $donnee['taux_tva'],
            'recurrent' => $donnee['recurrent'],
            'periodicite' => $donnee['periodicite'],
        ], $resolues);

        $totaux = $this->calculDevis->calculerTotaux($pourCalcul, $remiseGlobaleEffective);

        $devis->total_ht = $totaux['total_ht'];
        $devis->total_tva = $totaux['total_tva'];
        $devis->total_ttc = $totaux['total_ttc'];
        $devis->total_recurrent_mensuel_ht = $totaux['total_recurrent_mensuel_ht'];
        $devis->remise_globale = $remiseGlobaleEffective;
        $devis->updated_by = $auteur->getKey();
        $devis->save();
    }

    /**
     * RG-33 — SEUL un devis 'brouillon' ou 'en_validation' est modifiable.
     * DEUX CAUSES DISTINCTES, MEME CODE (API-L4) : (1) statut fige
     * (valide/emis/accepte/refuse/expire/remplace) ; (2) devis
     * 'en_validation' AVEC AU MOINS UNE LIGNE 'en_attente' — on ne modifie
     * pas un devis pendant qu'un valideur l'examine.
     */
    private function garantirModifiable(Devis $devis): void
    {
        if (! in_array($devis->statut, ['brouillon', 'en_validation'], true)) {
            throw new ConflitDonnees(
                'devis_non_modifiable',
                "Le devis #{$devis->getKey()} n'est plus modifiable (statut '{$devis->statut}', RG-33) : la sortie est POST /suivi/devis/{$devis->getKey()}/version."
            );
        }

        if ($devis->statut === 'en_validation') {
            $enAttente = ValidationDevis::query()
                ->where('devis_id', $devis->getKey())
                ->where('decision', 'en_attente')
                ->exists();

            if ($enAttente) {
                throw new ConflitDonnees(
                    'devis_non_modifiable',
                    "Le devis #{$devis->getKey()} a une validation en attente : on ne modifie pas un devis pendant que son valideur l'examine (RG-33)."
                );
            }
        }
    }

    /**
     * RG-30 — resout UNE ligne du corps recu : copie designation,
     * prix_unitaire_ht et taux_tva du catalogue quand ils sont ABSENTS et
     * qu'un article_id est fourni ; les valeurs FOURNIES font foi sinon
     * (negociation, declencheur de RG-31). EF-11.2 — une ligne LIBRE
     * (article_id absent) est refusee si le parametre de filiale
     * lignes_libres_autorisees vaut 0.
     *
     * @param  array<string, mixed>  $donnee
     * @return array{article_id: ?int, section: ?string, designation: string, quantite: string, prix_unitaire_ht: int, remise_pct: string, taux_tva: string, total_ht: int, ordre: int, recurrent: bool, periodicite: ?string}
     */
    private function resoudreLigne(array $donnee, int $position, bool $lignesLibresAutorisees): array
    {
        $articleId = $donnee['article_id'] ?? null;
        $article = null;

        if ($articleId !== null) {
            // La FormRequest a deja verifie l'existence DANS LE PERIMETRE
            // (Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable::
            // regleExisteDansLePerimetre) : ce find() est defensif pour un
            // appel interne hors HTTP.
            $article = Article::query()->whereKey($articleId)->first();
        } elseif (! $lignesLibresAutorisees) {
            throw new DonneeInvalideMetier(
                'lignes_libres_non_autorisees',
                'Les lignes hors catalogue ne sont pas autorisees pour cette filiale (EF-11.2).'
            );
        }

        $designation = $donnee['designation'] ?? $article?->designation;
        $prixUnitaireHt = array_key_exists('prix_unitaire_ht', $donnee) && $donnee['prix_unitaire_ht'] !== null
            ? (int) $donnee['prix_unitaire_ht']
            : $article?->prix_ht;
        $tauxTva = $donnee['taux_tva'] ?? $article?->taux_tva;
        $remisePct = $donnee['remise_pct'] ?? '0.00';
        $quantite = (string) $donnee['quantite'];

        $totalHt = $this->calculDevis->calculerLigne($quantite, (int) $prixUnitaireHt, (string) $remisePct);

        return [
            'article_id' => $articleId,
            'section' => $donnee['section'] ?? null,
            'designation' => (string) $designation,
            'quantite' => $quantite,
            'prix_unitaire_ht' => (int) $prixUnitaireHt,
            'remise_pct' => (string) $remisePct,
            'taux_tva' => (string) $tauxTva,
            'total_ht' => $totalHt,
            'ordre' => $donnee['ordre'] ?? $position,
            'recurrent' => $articleId !== null && (bool) $article?->recurrent,
            'periodicite' => $article?->periodicite,
        ];
    }

    /**
     * ADR-L4-05 — TRADUCTION IMPOSEE : le service capture SQLSTATE 23000
     * (violation du trigger trg_ligne_devis_immuable, chemin que la garde
     * applicative ci-dessus ne couvre pas — p. ex. une transition de statut
     * concurrente entre garantirModifiable() et l'ecriture) et rend 409
     * 'devis_non_modifiable', JAMAIS un 500. Toute AUTRE QueryException
     * continue de remonter telle quelle.
     */
    private function traduireOuRelancer(QueryException $exception, Devis $devis): \Throwable
    {
        if (($exception->errorInfo[0] ?? $exception->getCode()) === self::SQLSTATE_VIOLATION_INTEGRITE) {
            return new ConflitDonnees(
                'devis_non_modifiable',
                "Le devis #{$devis->getKey()} n'est plus modifiable (RG-33, trigger trg_ligne_devis_immuable)."
            );
        }

        return $exception;
    }
}
