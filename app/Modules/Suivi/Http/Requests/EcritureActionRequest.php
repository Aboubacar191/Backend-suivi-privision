<?php

namespace Modules\Suivi\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\DB;
use Modules\Core\Http\Requests\Concerns\ValideExistenceDeTable;
use Modules\Core\Models\Activite;
use Modules\Core\Models\Piste;
use Modules\Suivi\Http\Requests\Concerns\ValideChaineNonVide;
use Modules\Suivi\Models\AffectationCompte;

/**
 * API-L3 POST /suivi/actions, schema EcritureAction — EF-5.7. filiale_id,
 * statut, nb_reports, motif et activite_realisation_id NE SONT PAS
 * ACCEPTES (prohibited).
 *
 * action_sans_rattachement (ni piste_id ni affectation_id) N'EST PAS
 * VERIFIE ICI : API-L3 est EXPLICITE, ce refus est jete PAR LE SERVICE
 * (Modules\Suivi\Services\ActionSuivi::creer, lignes 31-36 ;
 * DonneeInvalideMetier, donc 422 AVEC code) — une regle de FORME qui
 * l'anticiperait rendrait ce code une BRANCHE MORTE (ARB-L2-03,
 * regle_du_code_d_erreur).
 *
 * responsable_id : « Utilisateur ACTIF de la filiale du PARENT » — le
 * parent (piste ou affectation) est resolu ICI, dans la MEME requete, pour
 * verifier cette regle de FORME AVANT le service.
 */
class EcritureActionRequest extends FormRequest
{
    use ValideChaineNonVide;
    use ValideExistenceDeTable;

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
            'piste_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(Piste::class)],
            'affectation_id' => ['nullable', 'integer', 'min:1', $this->regleExisteDansLePerimetre(AffectationCompte::class)],
            'libelle' => ['required', 'string', 'max:255', $this->regleNonVideApresTrim('Le libelle est obligatoire.')],
            'echeance' => ['required', 'date_format:Y-m-d'],
            'responsable_id' => ['required', 'integer', 'min:1', $this->regleResponsableActifDuParent()],
            'assigne_par' => ['nullable', 'integer', 'min:1'],
            'activite_origine_id' => ['nullable', 'integer', 'min:1', $this->regleActiviteDuMemeParent()],
            'priorite' => ['sometimes', 'string', 'in:basse,normale,haute'],

            'filiale_id' => ['prohibited'],
            'statut' => ['prohibited'],
            'nb_reports' => ['prohibited'],
            'motif' => ['prohibited'],
            'activite_realisation_id' => ['prohibited'],
        ];
    }

    /**
     * API-L3 : « responsable_id absent / inexistant / hors filiale du
     * parent / desactive » — 422 de FORME, jamais 403 (un 403 revelerait
     * l'existence de l'utilisateur). Sans parent resolu (ni piste_id ni
     * affectation_id fournis), cette regle NE VERIFIE RIEN : le service
     * tranchera par action_sans_rattachement (fail-open volontaire, meme
     * patron que ReaffectationAffectationRequest).
     */
    private function regleResponsableActifDuParent(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $filialeId = $this->filialeDuParent();

            if ($filialeId === null) {
                return;
            }

            $existe = DB::table('core.utilisateur')
                ->where('id', $value)
                ->where('actif', true)
                ->where('filiale_id', $filialeId)
                ->exists();

            if (! $existe) {
                $fail('Le responsable designe est introuvable, inactif ou hors filiale du parent.');
            }
        };
    }

    /**
     * API-L3 EcritureAction.activite_origine_id : « Doit relever de la
     * meme piste quand piste_id est fourni. »
     */
    private function regleActiviteDuMemeParent(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $activite = Activite::query()->find($value);

            if ($activite === null) {
                $fail("L'activite d'origine designee est introuvable.");

                return;
            }

            $pisteId = $this->input('piste_id');

            if ($pisteId !== null && (int) $activite->piste_id !== (int) $pisteId) {
                $fail("L'activite d'origine doit relever de la piste indiquee.");
            }
        };
    }

    private function filialeDuParent(): ?int
    {
        $pisteId = $this->input('piste_id');

        if ($pisteId !== null) {
            return Piste::query()->whereKey($pisteId)->value('filiale_id');
        }

        $affectationId = $this->input('affectation_id');

        if ($affectationId !== null) {
            return AffectationCompte::query()->whereKey($affectationId)->value('filiale_id');
        }

        return null;
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'libelle.required' => 'Le libelle est obligatoire.',
            'echeance.required' => "L'echeance est obligatoire.",
            'responsable_id.required' => 'Le responsable est obligatoire.',
        ];
    }
}
