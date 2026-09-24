<?php

namespace Modules\Pilotage\Http\Controllers;

use Illuminate\Http\Request;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Utilisateur;
use Modules\Pilotage\Http\Controllers\Concerns\ResoutJeuHypotheses;
use Modules\Pilotage\Models\JeuHypotheses;
use Modules\Pilotage\Services\CycleVieJeuHypotheses;
use Modules\Pilotage\Services\ExportPilotage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * x-exports « pilotage » (EF-P8.6) — TROIS ROUTES EXPLICITES, SOUS
 * module:pilotage, donc 404 en installation « CRM seul », jamais 403.
 *
 * CONTROLEUR MINCE : valide, resout la filiale de contexte et, pour
 * cascade()/suiviMensuel(), le jeu d'hypotheses (Modules\Pilotage\Http\
 * Controllers\Concerns\ResoutJeuHypotheses, MEME TRAIT que CascadeController
 * et SuiviPeriodeController — ARB-L7-06, jamais reecrit), AUTORISE, DELEGUE
 * a Modules\Pilotage\Services\ExportPilotage.
 */
class ExportController extends ControllerAbstrait
{
    use ResoutJeuHypotheses;

    public function __construct(
        private readonly ExportPilotage $service,
        private readonly CycleVieJeuHypotheses $cycleVie,
    ) {}

    public function pipeline(Request $request): StreamedResponse
    {
        $this->authorize('pipeline', ExportPilotage::class);

        $donnees = $request->validate([
            'statut' => ['sometimes', 'string', 'in:en_cours,offre_emise,negociation,gagnee,perdue,abandonnee,veille'],
            'commercial_id' => ['sometimes', 'integer', 'min:1'],
            'ligne_offre_id' => ['sometimes', 'integer', 'min:1'],
        ]);

        $utilisateur = $this->utilisateurCourant($request);
        $filiale = Filiale::query()->findOrFail($this->filialeDuContexte($request, $utilisateur));

        return $this->service->pipeline($utilisateur, $filiale, [
            'statut' => $donnees['statut'] ?? null,
            'commercial_id' => isset($donnees['commercial_id']) ? (int) $donnees['commercial_id'] : null,
            'ligne_offre_id' => isset($donnees['ligne_offre_id']) ? (int) $donnees['ligne_offre_id'] : null,
        ], $request->ip());
    }

    /**
     * ARB-L7-06 — ?jeu_id FACULTATIF : fourni, resolution PAR IDENTIFIANT
     * sous Global Scope (404 hors perimetre) ; absent, jeu 'actif' couvrant
     * aujourd'hui (409 'aucun_jeu_actif' si aucun). AUTORISATION PAR
     * DELEGATION AU JEU (ADR-L6-09), comme CascadeController::show().
     */
    public function cascade(Request $request): StreamedResponse
    {
        $donnees = $request->validate(['jeu_id' => ['sometimes', 'integer', 'min:1']]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $this->authorize('view', $jeu);

        [$utilisateur, $filiale] = $this->contextePourJeu($request, $jeu);

        return $this->service->cascade($utilisateur, $filiale, $jeu, $request->ip());
    }

    /**
     * MEME REGLE QUE cascade() — voir docblock ci-dessus.
     */
    public function suiviMensuel(Request $request): StreamedResponse
    {
        $donnees = $request->validate(['jeu_id' => ['sometimes', 'integer', 'min:1']]);

        $jeu = $this->resoudreJeuPourLecture($this->cycleVie, $donnees['jeu_id'] ?? null);

        $this->authorize('view', $jeu);

        [$utilisateur, $filiale] = $this->contextePourJeu($request, $jeu);

        return $this->service->suiviMensuel($utilisateur, $filiale, $jeu, $request->ip());
    }

    /**
     * @return array{0: Utilisateur, 1: Filiale}
     */
    private function contextePourJeu(Request $request, JeuHypotheses $jeu): array
    {
        $utilisateur = $this->utilisateurCourant($request);
        $filiale = Filiale::query()->findOrFail($jeu->filiale_id);

        return [$utilisateur, $filiale];
    }
}
