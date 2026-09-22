<?php

namespace Modules\Pilotage\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Modules\Core\Models\Piste;
use Modules\Pilotage\Models\BaremeEntree;
use Modules\Pilotage\Models\EtapeBareme;
use Modules\Pilotage\Models\LigneOffre;

/**
 * API-L5 POST /pilotage/pistes/{id}/entree, schema EcritureEntreePipeline
 * (RG-P02, RG-P03, RG-P04, EF-P3.4, ARB-L5-04). probabilite_base, plafond,
 * bareme_id, date_entree, filiale_id NE SONT PAS ACCEPTES.
 *
 * DEUX FAMILLES DE 422 (regle du code d'erreur, ARCHI-L5) : cette
 * FormRequest ne porte QUE la famille SANS code — existence et
 * appartenance a la filiale de ligne_offre_id et d'etape_bareme_id, forme de
 * montant_estime, coherence de 'concurrence' (ARB-L5-04). Pilotage\Services\
 * EntreeAuPipeline (deja livre, jamais reecrit) reste l'UNIQUE producteur
 * des codes AVEC 'code' — 'ligne_offre_inactive' (422), 'piste_non_qualifiee'
 * / 'aucun_bareme_actif' / 'entree_deja_ouverte' (409) : cette FormRequest
 * s'arrete volontairement AVANT ces cas (une ligne d'offre existante et de
 * la bonne filiale peut encore etre inactive ; une etape existante et de la
 * bonne filiale peut appartenir a un bareme non actif SI ET SEULEMENT SI
 * aucun bareme n'est actif du tout, cas alors laisse au service).
 */
class EcritureEntreePipelineRequest extends FormRequest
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
            'ligne_offre_id' => ['required', 'integer', 'min:1', $this->regleLigneOffreDeLaFiliale()],
            'etape_bareme_id' => ['required', 'integer', 'min:1', $this->regleEtapeDuBaremeActifSiActif()],
            'montant_estime' => ['required', 'integer', 'min:0'],
            'concurrence' => ['nullable', 'string', 'in:oui,non,inconnu', $this->regleConcurrenceConfirmee()],

            'probabilite_base' => ['prohibited'],
            'plafond' => ['prohibited'],
            'bareme_id' => ['prohibited'],
            'date_entree' => ['prohibited'],
            'filiale_id' => ['prohibited'],
        ];
    }

    /**
     * « ligne d'offre inexistante ou hors filiale » : 422 DE FORME
     * (API-L5). L'etat 'actif' n'est PAS verifie ici — c'est le
     * producteur nomme du code 'ligne_offre_inactive'.
     */
    private function regleLigneOffreDeLaFiliale(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $piste = $this->pisteCiblee();

            // is_numeric (pas is_int) : un client peut legitimement envoyer
            // "5" (chaine) plutot que 5 (nombre JSON) pour un identifiant ;
            // la regle 'integer' de rules() a deja verifie la forme, cette
            // fermeture ne doit pas la revalider ni sauter silencieusement
            // l'existence pour cette seule raison de typage.
            if ($piste === null || ! is_numeric($value)) {
                return;
            }

            $existe = LigneOffre::query()->where('id', (int) $value)->where('filiale_id', $piste->filiale_id)->exists();

            if (! $existe) {
                $fail("La ligne d'offre selectionnee n'existe pas dans cette filiale.");
            }
        };
    }

    /**
     * « etape inexistante, hors filiale, ou n'appartenant pas a la version
     * ACTIVE du bareme » : 422 DE FORME (API-L5) — MAIS SEULEMENT quand une
     * version active existe. En son absence totale, le producteur nomme du
     * 409 'aucun_bareme_actif' (Pilotage\Services\EntreeAuPipeline) doit
     * pouvoir s'exprimer : cette regle de forme n'anticipe pas un conflit
     * d'etat qui n'est pas le sien.
     */
    private function regleEtapeDuBaremeActifSiActif(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $piste = $this->pisteCiblee();

            if ($piste === null || ! is_numeric($value)) {
                return;
            }

            $baremeActif = BaremeEntree::query()->where('filiale_id', $piste->filiale_id)->where('statut', 'actif')->first();

            if ($baremeActif === null) {
                return;
            }

            $etape = EtapeBareme::query()->find((int) $value);

            if ($etape === null || $etape->filiale_id !== $piste->filiale_id || $etape->bareme_id !== $baremeActif->getKey()) {
                $fail("L'etape selectionnee n'appartient pas a la version active du bareme d'entree de cette filiale (RG-P04).");
            }
        };
    }

    /**
     * ARB-L5-04 — 'concurrence' est une CONFIRMATION, jamais une saisie :
     * fournie et DIFFERENTE de la valeur courante de la piste, la requete
     * est refusee en 422 DE FORME (la vue du client est perimee).
     */
    private function regleConcurrenceConfirmee(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            $piste = $this->pisteCiblee();

            if ($piste === null || $value === null) {
                return;
            }

            if ($value !== $piste->concurrence) {
                $fail('La concurrence transmise ne correspond plus a celle de la piste (ARB-L5-04) : rechargez la piste avant de reessayer.');
            }
        };
    }

    private function pisteCiblee(): ?Piste
    {
        $id = $this->route('id');

        if ($id === null) {
            return null;
        }

        return Piste::query()->find($id);
    }
}
