<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Pilotage\Http\Requests\Concerns\ValideChaineNonVide;
use Modules\Pilotage\Models\EntreePipeline;
use Modules\Pilotage\Services\CalculProbabilite;

/**
 * API-L5 PATCH /pilotage/pistes/{id}/entree/base, schema
 * CorrectionProbabiliteBase (EF-P3.6) — UNIQUE derogation au gel de RG-P04.
 * « motif absent » et « probabilite_base hors bornes ou superieure au
 * plafond fige » sont EXPLICITEMENT des 422 DE FORME dans ARCHI-L5
 * conventions.gestion_erreurs, JAMAIS un code metier. Champs prohibited :
 * plafond, etape_bareme_id, bareme_id, concurrence, date_entree,
 * montant_estime, ligne_offre_id, corrige_par, motif_correction.
 */
class CorrectionProbabiliteBaseRequest extends FormRequest
{
    use ValideChaineNonVide;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'probabilite_base' => [
                'required', 'string', 'regex:/^[01]\.[0-9]{4}$/',
                $this->regleDansLesBornesEtSousLePlafond(),
            ],
            'motif' => [
                'required', 'string', 'max:255',
                $this->regleNonVideApresTrim('Le motif est obligatoire pour corriger la probabilite de base (EF-P3.6).'),
            ],

            'plafond' => ['prohibited'],
            'etape_bareme_id' => ['prohibited'],
            'bareme_id' => ['prohibited'],
            'concurrence' => ['prohibited'],
            'date_entree' => ['prohibited'],
            'montant_estime' => ['prohibited'],
            'ligne_offre_id' => ['prohibited'],
            'corrige_par' => ['prohibited'],
            'motif_correction' => ['prohibited'],
        ];
    }

    /**
     * Bornes [0.0001 ; 1.0000], plus larges que celles d'une etape : une
     * base corrigee a la main n'est plus tenue par le bareme. DOIT rester
     * <= au plafond FIGE de l'entree, sans quoi RG-P08 ferait DECROITRE la
     * probabilite quand le score monte.
     */
    private function regleDansLesBornesEtSousLePlafond(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! is_string($value) || preg_match('/^[01]\.[0-9]{4}$/', $value) !== 1) {
                return;
            }

            $e4 = CalculProbabilite::enDixMilliemes($value);

            if ($e4 < 1 || $e4 > 10000) {
                $fail('La probabilite de base doit etre comprise entre 0.0001 et 1.0000.');

                return;
            }

            $entree = $this->entreeCiblee();

            if ($entree === null) {
                return;
            }

            if ($e4 > CalculProbabilite::enDixMilliemes($entree->plafond)) {
                $fail("La probabilite de base ne peut pas depasser le plafond fige de l'entree ({$entree->plafond}).");
            }
        };
    }

    private function entreeCiblee(): ?EntreePipeline
    {
        $id = $this->route('id');

        if ($id === null) {
            return null;
        }

        return EntreePipeline::query()->where('piste_id', $id)->first();
    }
}
