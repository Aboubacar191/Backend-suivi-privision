<?php

namespace Modules\Suivi\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Modules\Core\Http\Controllers\ControllerAbstrait;
use Modules\Core\Models\Devis;
use Modules\Suivi\Http\Controllers\Concerns\ConstruitTotauxDevis;
use Modules\Suivi\Http\Requests\PdfDevisRequest;
use Modules\Suivi\Http\Resources\DevisResumeResource;
use Modules\Suivi\Http\Resources\ResultatPdfDevisResource;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Services\CalculDevis;
use Modules\Suivi\Services\GenerationPdfDevis;

/**
 * API-L4 tag « Document » — POST /suivi/devis/{id}/pdf. ET-09, ET-12,
 * RG-32, ADR-L4-02, ADR-L4-06, ADR-L4-07. Controleur MINCE : delegue
 * INTEGRALEMENT a Modules\Suivi\Services\GenerationPdfDevis (qui delegue a
 * son tour l'ecriture disque a Modules\Suivi\Services\StockagePdfDevis) et
 * a Modules\Suivi\Policies\LigneDevisPolicy::update — MEME PROFIL DE DROIT
 * que le PUT des lignes et POST .../version (commercial auteur ou porteur
 * de la piste, responsable_commercial sur son equipe, dg_filiale sur sa
 * filiale, AUCUNE branche dirigeant_groupe : RG-06, generer est une
 * ECRITURE — elle produit un fichier et renseigne une colonne). Aucune
 * requete d'ecriture ici, aucun calcul metier (CLAUDE.md § 2).
 *
 * AUCUN CORPS DE REQUETE (PdfDevisRequest).
 *
 * LA GENERATION ELLE-MEME EST HORS DE TOUTE TRANSACTION (ADR-L4-02,
 * ADR-L4-06) : ce controleur n'ouvre AUCUNE transaction, et
 * GenerationPdfDevis::genererOuRecuperer() n'en ouvre aucune non plus.
 */
class PdfDevisController extends ControllerAbstrait
{
    use ConstruitTotauxDevis;

    public function __construct(
        private readonly GenerationPdfDevis $service,
        private readonly CalculDevis $calculDevis,
    ) {}

    public function generer(PdfDevisRequest $request, int $id): JsonResponse
    {
        $devis = $this->chargerDevis($id);

        $this->authorize('update', [LigneDevisModele::class, $devis]);

        $resultat = $this->service->genererOuRecuperer($devis);

        $devis->loadMissing('createur');
        $lignes = $this->lignesTrieesAvecArticle($devis);
        $totaux = $this->totauxAvecVentilation($devis, $lignes, $this->calculDevis);

        return (new ResultatPdfDevisResource($resultat['genere'], new DevisResumeResource($devis, $totaux)))
            ->response();
    }

    /**
     * ARCHI-L4 — « CHARGEMENT ANTICIPE OBLIGATOIRE » : LigneDevisPolicy
     * derive son droit du devis, qui derive le sien de sa piste
     * (affectations actives -> equipe_id), meme chargement que
     * LigneDevisController et VersionDevisController.
     */
    private function chargerDevis(int $id): Devis
    {
        return Devis::query()
            ->with(['piste.affectationsActives.utilisateur:id,equipe_id', 'createur'])
            ->findOrFail($id);
    }
}
