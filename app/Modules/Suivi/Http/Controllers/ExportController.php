<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Suivi\Services\ExportListe;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * x-exports « suivi » (EF-14.2) — CINQ ROUTES EXPLICITES, SOUS module:suivi
 * (routes/api.php), donc 404 en installation « Pilocom seul », jamais 403.
 *
 * CONTROLEUR MINCE (CLAUDE.md § 2) : valide la FORME (FormRequest inline,
 * memes contraintes que l'ecran de liste correspondant), resout la filiale
 * de contexte, AUTORISE, puis DELEGUE integralement a Modules\Suivi\
 * Services\ExportListe — aucune requete base, aucun calcul ici. Chaque
 * action rend directement le StreamedResponse XLSX du service : PAS DE
 * Resource, PAS DE JSON (ARB-L7-07 — un export rend un flux binaire, jamais
 * une enveloppe JSON qui se contredirait avec elle).
 */
class ExportController extends ControllerAbstrait
{
    public function __construct(private readonly ExportListe $service) {}

    public function prospects(Request $request): StreamedResponse
    {
        $this->authorize('prospects', ExportListe::class);

        $donnees = $request->validate([
            'titulaire_id' => ['sometimes', 'integer', 'min:1'],
            'q' => ['sometimes', 'string', 'max:120'],
        ]);

        [$utilisateur, $filiale] = $this->contexte($request);

        return $this->service->prospects($utilisateur, $filiale, [
            'titulaire_id' => isset($donnees['titulaire_id']) ? (int) $donnees['titulaire_id'] : null,
            'q' => $donnees['q'] ?? null,
        ], $request->ip());
    }

    public function pistes(Request $request): StreamedResponse
    {
        $this->authorize('pistes', ExportListe::class);

        $donnees = $request->validate([
            'statut' => ['sometimes', 'string', 'in:qualification,en_cours,offre_emise,negociation,gagnee,perdue,abandonnee,veille'],
            'porteur_id' => ['sometimes', 'integer', 'min:1'],
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        [$utilisateur, $filiale] = $this->contexte($request);

        return $this->service->pistes($utilisateur, $filiale, [
            'statut' => $donnees['statut'] ?? null,
            'porteur_id' => isset($donnees['porteur_id']) ? (int) $donnees['porteur_id'] : null,
            'tiers_id' => isset($donnees['tiers_id']) ? (int) $donnees['tiers_id'] : null,
            'archive' => $request->boolean('archive'),
        ], $request->ip());
    }

    public function activites(Request $request): StreamedResponse
    {
        $this->authorize('activites', ExportListe::class);

        $donnees = $request->validate([
            'piste_id' => ['sometimes', 'integer', 'min:1'],
            'tiers_id' => ['sometimes', 'integer', 'min:1'],
            'type_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        [$utilisateur, $filiale] = $this->contexte($request);

        return $this->service->activites($utilisateur, $filiale, [
            'piste_id' => isset($donnees['piste_id']) ? (int) $donnees['piste_id'] : null,
            'tiers_id' => isset($donnees['tiers_id']) ? (int) $donnees['tiers_id'] : null,
            'type_id' => isset($donnees['type_id']) ? (int) $donnees['type_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ], $request->ip());
    }

    public function actions(Request $request): StreamedResponse
    {
        $this->authorize('actions', ExportListe::class);

        $donnees = $request->validate([
            'responsable_id' => ['sometimes', 'integer', 'min:1'],
            'statut' => ['sometimes', 'string', 'in:a_faire,en_cours,realisee,annulee'],
            'piste_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        [$utilisateur, $filiale] = $this->contexte($request);

        return $this->service->actions($utilisateur, $filiale, [
            'responsable_id' => isset($donnees['responsable_id']) ? (int) $donnees['responsable_id'] : null,
            'statut' => $donnees['statut'] ?? null,
            'piste_id' => isset($donnees['piste_id']) ? (int) $donnees['piste_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ], $request->ip());
    }

    public function devis(Request $request): StreamedResponse
    {
        $this->authorize('devis', ExportListe::class);

        $donnees = $request->validate([
            'statut' => ['sometimes', 'string', 'in:brouillon,en_validation,valide,emis,accepte,refuse,expire,remplace'],
            'piste_id' => ['sometimes', 'integer', 'min:1'],
            'du' => ['sometimes', 'date_format:Y-m-d'],
            'au' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:du'],
        ]);

        [$utilisateur, $filiale] = $this->contexte($request);

        return $this->service->devis($utilisateur, $filiale, [
            'statut' => $donnees['statut'] ?? null,
            'piste_id' => isset($donnees['piste_id']) ? (int) $donnees['piste_id'] : null,
            'du' => $donnees['du'] ?? null,
            'au' => $donnees['au'] ?? null,
        ], $request->ip());
    }

    /**
     * @return array{0: Utilisateur, 1: Filiale}
     */
    private function contexte(Request $request): array
    {
        $utilisateur = $this->utilisateurCourant($request);
        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        return [$utilisateur, $filiale];
    }
}
