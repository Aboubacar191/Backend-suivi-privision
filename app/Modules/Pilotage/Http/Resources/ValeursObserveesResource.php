<?php

namespace Modules\Pilotage\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Services\CalculCascade;

/**
 * API-L6 components.schemas.ValeursObservees — GET /pilotage/hypotheses/{id}/observe
 * (EF-P6.8, RG-P19). LES DEUX VALEURS COEXISTENT : l'hypothese saisie n'est
 * JAMAIS modifiee par l'observation.
 *
 * NULL DIT « JE NE SAIS PAS », JAMAIS « ZERO » : un taux de closing observe
 * sur ZERO offre emise vaut null, jamais '0.0000'. 'source' le rend
 * explicite ('calculee' | 'indisponible'), et 'motif_indisponible' NOMME le
 * denominateur nul.
 *
 * ALERTANT DANS LES DEUX SENS (AMB-L6-04), contrairement au suivi de
 * periode : une hypothese trop optimiste ou trop pessimiste sont toutes
 * deux a revoir.
 *
 * Pilotage\Services\ValeursObservees (deja livre) rend l'ECART MAGNITUDE
 * SEULE (ecart_pct, non signe) et 'seuil_franchi' ; ce Resource ajoute le
 * SIGNE en comparant hypothese et observe, aucune arithmetique de division
 * ou d'arrondi n'y est reimplementee.
 *
 * $resource EST UN TABLEAU ASSOCIATIF :
 *   jeu: JeuHypotheses, moisObserves: int, seuilEcart: string (chaine a
 *   quatre decimales, deja convertie), valeurs: le tableau rendu par
 *   Pilotage\Services\ValeursObservees::pourJeu().
 */
class ValeursObserveesResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var JeuHypotheses $jeu */
        $jeu = $this->resource['jeu'];
        /** @var array{ticket_moyen: array{hypothese: int|null, observe: int|null, ecart_pct: string|null, seuil_franchi: bool}, taux_closing: array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}, rdv_moyens_par_offre: array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}, taux_piste_offre: array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}} $valeurs */
        $valeurs = $this->resource['valeurs'];

        return [
            'jeu' => new JeuHypothesesResource($jeu),
            'mois_observes' => $this->resource['moisObserves'],
            'seuil_ecart' => $this->resource['seuilEcart'],
            'ticket_moyen' => $this->formaterMontant($valeurs['ticket_moyen'], 'Aucune affaire signee sur la periode observee.'),
            'taux_closing' => $this->formaterTaux($valeurs['taux_closing'], 'Aucune offre emise sur la periode observee.'),
            'rdv_moyens_par_offre' => $this->formaterNombreMoyen($valeurs['rdv_moyens_par_offre'], 'Aucune offre emise sur la periode observee.'),
            'taux_piste_offre' => $this->formaterTaux($valeurs['taux_piste_offre'], 'Aucune piste qualifiee sur la periode observee.'),
        ];
    }

    /**
     * @param  array{hypothese: int|null, observe: int|null, ecart_pct: string|null, seuil_franchi: bool}  $valeur
     * @return array<string, mixed>
     */
    private function formaterMontant(array $valeur, string $motif): array
    {
        $indisponible = $valeur['observe'] === null;
        $signe = (! $indisponible && $valeur['hypothese'] !== null && $valeur['observe'] < $valeur['hypothese']) ? '-' : '';

        return $this->assembler($valeur, $indisponible, $signe, $motif);
    }

    /**
     * @param  array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}  $valeur
     * @return array<string, mixed>
     */
    private function formaterTaux(array $valeur, string $motif): array
    {
        $indisponible = $valeur['observe'] === null;
        $signe = '';

        if (! $indisponible) {
            $signe = CalculCascade::enDixMilliemes($valeur['observe']) < CalculCascade::enDixMilliemes($valeur['hypothese']) ? '-' : '';
        }

        return $this->assembler($valeur, $indisponible, $signe, $motif);
    }

    /**
     * @param  array{hypothese: string, observe: string|null, ecart_pct: string|null, seuil_franchi: bool}  $valeur
     * @return array<string, mixed>
     */
    private function formaterNombreMoyen(array $valeur, string $motif): array
    {
        $indisponible = $valeur['observe'] === null;
        $signe = '';

        if (! $indisponible) {
            $signe = CalculCascade::enDixiemes($valeur['observe']) < CalculCascade::enDixiemes($valeur['hypothese']) ? '-' : '';
        }

        return $this->assembler($valeur, $indisponible, $signe, $motif);
    }

    /**
     * @param  array{hypothese: mixed, observe: mixed, ecart_pct: string|null, seuil_franchi: bool}  $valeur
     * @return array<string, mixed>
     */
    private function assembler(array $valeur, bool $indisponible, string $signe, string $motif): array
    {
        return [
            'hypothese' => $valeur['hypothese'],
            'observe' => $valeur['observe'],
            'source' => $indisponible ? 'indisponible' : 'calculee',
            ...($indisponible ? ['motif_indisponible' => $motif] : []),
            'ecart_relatif' => $indisponible ? null : $signe.$valeur['ecart_pct'],
            'alerte' => $valeur['seuil_franchi'],
        ];
    }
}
