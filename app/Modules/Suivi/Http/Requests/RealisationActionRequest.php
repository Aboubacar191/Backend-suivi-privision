<?php

namespace Modules\Suivi\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Models\Activite;
use Modules\Suivi\Models\ActionSuivi;

/**
 * API-L3 POST /suivi/actions/{id}/realiser, schema RealisationAction — corps
 * FACULTATIF (requestBody.required = false) : un POST sans corps realise
 * l'action sans trace d'activite. activite_id est ecrit dans
 * action_suivi.activite_realisation_id par le service (nom de docs/api.md
 * ligne 97, regle d'arbitrage de nommage d'API-L3 § info).
 *
 * L'activite designee doit exister, appartenir a la MEME FILIALE (Global
 * Scope de core_activite, nature Commerciale) et, si l'action porte une
 * piste, a CETTE piste — sinon 422 de forme (API-L3 le dit explicitement),
 * jamais 409.
 */
class RealisationActionRequest extends FormRequest
{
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
            'activite_id' => ['nullable', 'integer', 'min:1', $this->regleActiviteDeLaMemePiste()],
        ];
    }

    private function regleActiviteDeLaMemePiste(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $activite = Activite::query()->find($value);

            if ($activite === null) {
                $fail("L'activite designee est introuvable.");

                return;
            }

            $action = ActionSuivi::query()->find($this->route('id'));

            if ($action !== null && $action->piste_id !== null && (int) $activite->piste_id !== (int) $action->piste_id) {
                $fail("L'activite doit relever de la piste de cette action.");
            }
        };
    }
}
