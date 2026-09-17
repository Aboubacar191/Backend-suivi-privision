<?php

namespace Modules\Suivi\Services;

use Illuminate\Support\Collection;
use Modules\Suivi\Models\SpectrePiste;
use stdClass;

/**
 * ARCHI-L3 § ADR-L3-03 — RG-09, docs/calculs.md § 8. Nom IMPOSE. Calcule le
 * ratio de couverture decisionnelle d'une piste, JAMAIS stocke (ligne 724 du
 * schema : aucune colonne ne duplique une donnee derivable).
 *
 * couverture(piste) = Somme des poids des decideurs ayant participe a >= 1
 * activite de la piste / Somme des poids de TOUS les decideurs du spectre de
 * la piste.
 *
 * DENOMINATEUR NUL (spectre vide, ou entierement de poids 0) -> NULL, jamais
 * 0 et jamais une exception : le ratio n'existe pas, ce n'est pas une mesure
 * a zero.
 */
class CouvertureDecisionnelle
{
    /**
     * RG-09 — ratio en chaine decimale a 4 decimales ('0.7100'), ou null si
     * indefini pour cette piste.
     */
    public function pourPiste(int $pisteId): ?string
    {
        $resultats = $this->calculer([$pisteId]);

        return $resultats[$pisteId] ?? null;
    }

    /**
     * ADR-L3-03 — methode PLURIELLE anti N+1
     * (seuils_qualite.requetes_max_calcul_couverture_pour_N_pistes = 1) :
     * UNE seule requete d'agregation pour N pistes.
     *
     * @param  list<int>  $pisteIds
     * @return array<int, string> cle = piste_id, UNIQUEMENT les pistes dont
     *                            la couverture est DEFINIE (les autres sont
     *                            simplement absentes du tableau : c'est
     *                            l'appelant qui traduit une cle absente en
     *                            null, jamais ce service).
     */
    public function pourPistes(array $pisteIds): array
    {
        return $this->calculer($pisteIds);
    }

    /**
     * ARB-L3-04 — docs/api.md ligne 93 publie trois champs (couverture,
     * decideurs_vus, poids_total) : pourPiste() n'en rend qu'un. Cette
     * methode ALIMENTE LES TROIS a partir de LA MEME agregation privee
     * (agregerParPiste) que pourPiste()/pourPistes() — RG-09 reste ECRITE
     * UNE SEULE FOIS dans la classe, UNE seule requete.
     *
     * INVARIANT OPPOSABLE (publie au contrat) : couverture est null SI ET
     * SEULEMENT SI poids_total vaut 0. decideurs_vus, lui, peut valoir 0
     * MEME quand poids_total > 0 (spectre renseigne, personne rencontre
     * encore) : seul poids_total porte l'indisponibilite.
     *
     * @return array{couverture: ?string, decideurs_vus: int, poids_total: int}
     */
    public function detailPourPiste(int $pisteId): array
    {
        $ligne = $this->agregerParPiste([$pisteId])->first();

        $poidsTotal = $ligne !== null ? (int) $ligne->denominateur : 0;
        $decideursVus = $ligne !== null ? (int) $ligne->decideurs_vus : 0;

        return [
            'couverture' => $poidsTotal === 0 ? null : $this->ratio((int) $ligne->numerateur, $poidsTotal),
            'decideurs_vus' => $decideursVus,
            'poids_total' => $poidsTotal,
        ];
    }

    /**
     * @param  list<int>  $pisteIds
     * @return array<int, string>
     */
    private function calculer(array $pisteIds): array
    {
        if ($pisteIds === []) {
            return [];
        }

        return $this->versRatios($this->agregerParPiste($pisteIds));
    }

    /**
     * DENOMINATEUR : SUM(poids) sur TOUTES les lignes du spectre de la
     * piste, y compris celles sans contact_id.
     * NUMERATEUR : SUM(poids) restreint aux lignes dont contact_id est NON
     * NUL et qui apparaissent dans core.participant_activite pour au moins
     * une core.activite de CETTE piste. EXISTS (correle), jamais un JOIN :
     * un decideur vu dans cinq activites compte UNE FOIS — c'est l'erreur
     * qui produirait une couverture superieure a 1.
     *
     * Requete Eloquent sur SpectrePiste::query() : le Global Scope de
     * filiale (FiltragePerimetreFiliale) s'applique automatiquement,
     * conformement a ADR-L3-03 (sous le Global Scope de filiale).
     *
     * ARB-L3-04 — decideurs_vus est ajoute ICI, dans LA MEME requete, avec la
     * MEME condition EXISTS que le numerateur : SUM(poids) FILTER (...) donne
     * le numerateur du ratio, COUNT(*) FILTER (...) donne le nombre de
     * PERSONNES DISTINCTES rencontrees (docs/api.md ligne 93). Ajouter une
     * colonne ne change ni le GROUP BY, ni le nombre de requetes.
     *
     * @param  list<int>  $pisteIds
     * @return Collection<int, stdClass>
     */
    private function agregerParPiste(array $pisteIds): Collection
    {
        return SpectrePiste::query()
            ->select('piste_id')
            ->selectRaw('SUM(poids) AS denominateur')
            ->selectRaw(
                'SUM(poids) FILTER (WHERE contact_id IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM core.participant_activite pa
                    INNER JOIN core.activite a ON a.id = pa.activite_id
                    WHERE pa.contact_id = suivi.spectre_piste.contact_id
                      AND a.piste_id = suivi.spectre_piste.piste_id
                )) AS numerateur'
            )
            ->selectRaw(
                'COUNT(*) FILTER (WHERE contact_id IS NOT NULL AND EXISTS (
                    SELECT 1
                    FROM core.participant_activite pa
                    INNER JOIN core.activite a ON a.id = pa.activite_id
                    WHERE pa.contact_id = suivi.spectre_piste.contact_id
                      AND a.piste_id = suivi.spectre_piste.piste_id
                )) AS decideurs_vus'
            )
            ->whereIn('piste_id', $pisteIds)
            ->groupBy('piste_id')
            // toBase() : les colonnes agregees (denominateur, numerateur,
            // decideurs_vus) ne sont pas des attributs du modele SpectrePiste
            // — la requete Eloquent applique ses scopes (dont le Global
            // Scope de filiale) puis se convertit en Query\Builder brut, qui
            // rend des stdClass plutot que de forcer des attributs de modele
            // inexistants.
            ->toBase()
            ->get();
    }

    /**
     * @param  Collection<int, stdClass>  $lignes
     * @return array<int, string>
     */
    private function versRatios(Collection $lignes): array
    {
        $resultats = [];

        foreach ($lignes as $ligne) {
            $denominateur = (int) $ligne->denominateur;

            if ($denominateur === 0) {
                // ADR-L3-03 — jamais 0, jamais une exception : la piste est
                // simplement absente du tableau rendu.
                continue;
            }

            $resultats[(int) $ligne->piste_id] = $this->ratio((int) $ligne->numerateur, $denominateur);
        }

        return $resultats;
    }

    /**
     * RG-09 — ratio en chaine decimale a 4 decimales, ECRIT UNE SEULE FOIS
     * (versRatios() et detailPourPiste() partagent ce calcul). $denominateur
     * non nul est une PRECONDITION de l'appelant : les deux appelants
     * ecartent deja le cas nul avant d'appeler cette methode.
     */
    private function ratio(int $numerateur, int $denominateur): string
    {
        return number_format($numerateur / $denominateur, 4, '.', '');
    }
}
