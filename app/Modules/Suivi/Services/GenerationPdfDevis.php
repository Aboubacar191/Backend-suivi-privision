<?php

namespace Modules\Suivi\Services;

use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Exceptions\EchecGenerationDocument;
use Modules\Core\Models\Devis;
use Modules\Suivi\Models\LigneDevis as LigneDevisModele;
use Modules\Suivi\Models\ModeleDevis;
use Throwable;

/**
 * ARCHI-L4 § ADR-L4-06, ADR-L4-07 — POST /suivi/devis/{id}/pdf. Genere (ou
 * retrouve) le document PDF d'un devis NUMEROTE et ecrit
 * core.devis.pdf_path. SEUL ecrivain de cette colonne cote suivi
 * (CTRL-L4-B, tests/TestCase.php).
 *
 * HORS DE TOUTE TRANSACTION, SANS EXCEPTION (ADR-L4-02, ADR-L4-06, seuil
 * generations_de_pdf_dans_une_transaction = 0) : ce fichier n'ouvre AUCUNE
 * transaction de base de donnees (ni globale, ni manuelle) — la generation
 * dure des secondes, le verrou de numerotation
 * (Modules\Suivi\Services\NumerotationDevis) dure des millisecondes. Ce
 * fichier n'est JAMAIS appele depuis NumerotationDevis ni depuis
 * CircuitValidationDevis.
 *
 * UN PDF NE SE REGENERE JAMAIS (ADR-L4-06 regle 2) : si
 * core.devis.pdf_path est deja renseigne, cette methode rend
 * immediatement genere=false SANS APPELER LE MOTEUR DE RENDU. Regenerer
 * produirait un second document different du premier et portant le MEME
 * NUMERO — deux verites contractuelles pour un seul engagement.
 *
 * SEUL UN DEVIS 'valide', 'emis' OU 'accepte' PEUT ETRE EDITE (RG-32) : un
 * brouillon ou un devis en validation n'a pas de numero, et un document
 * contractuel sans numero n'a pas a exister — 409 devis_non_numerote.
 */
class GenerationPdfDevis
{
    private const STATUTS_EDITABLES = ['valide', 'emis', 'accepte'];

    public function __construct(
        private readonly StockagePdfDevis $stockage,
    ) {}

    /**
     * @return array{genere: bool}
     */
    public function genererOuRecuperer(Devis $devis): array
    {
        if ($devis->pdf_path !== null) {
            // ADR-L4-06 regle 2 — cas NOMINAL, pas un echec : AUCUN appel
            // au moteur de rendu, AUCUNE ecriture.
            return ['genere' => false];
        }

        if (! in_array($devis->statut, self::STATUTS_EDITABLES, true)) {
            throw new ConflitDonnees(
                'devis_non_numerote',
                "Le devis #{$devis->getKey()} n'est pas numerote : seul un devis 'valide', 'emis' ou 'accepte' peut etre edite en PDF (RG-32)."
            );
        }

        $lignes = $this->lignes($devis);

        if ($lignes->isEmpty()) {
            throw new ConflitDonnees(
                'devis_sans_lignes',
                "Le devis #{$devis->getKey()} n'a aucune ligne : le document serait vide."
            );
        }

        try {
            $contenuPdf = Pdf::loadView('suivi::pdf.devis', $this->donneesVue($devis, $lignes))->output();
        } catch (Throwable $e) {
            Log::error("GenerationPdfDevis : echec du moteur de rendu pour le devis #{$devis->getKey()}.", [
                'devis_id' => $devis->getKey(),
                'exception' => $e->getMessage(),
            ]);

            throw new EchecGenerationDocument;
        }

        $chemin = $this->stockage->stocker($contenuPdf, $devis);

        // CTRL-L4-B : seule colonne ecrite ici sur core.devis, pdf_path,
        // figure dans la liste fermee d'ARCHI-L4-ADDENDUM.
        $devis->pdf_path = $chemin;
        $devis->save();

        return ['genere' => true];
    }

    /**
     * RG-30, ADR-L4-03 — expose le HTML produit par le gabarit AVANT
     * conversion en PDF binaire. Utilisee par genererOuRecuperer() (via
     * Pdf::loadView(), qui refait exactement le meme rendu Blade) ET par
     * tests/Feature/Suivi/Services/GenerationPdfDevisTest.php comme PREUVE
     * que le gabarit lit EXCLUSIVEMENT les colonnes de suivi.ligne_devis,
     * jamais suivi.article : le HTML est un texte lisible, contrairement au
     * flux binaire compresse d'un PDF, ce qui rend la preuve directe plutot
     * que fragile.
     */
    public function html(Devis $devis): string
    {
        return view('suivi::pdf.devis', $this->donneesVue($devis, $this->lignes($devis)))->render();
    }

    /**
     * @return Collection<int, LigneDevisModele>
     */
    private function lignes(Devis $devis): Collection
    {
        // RG-30, ADR-L4-03 — AUCUN eager loading de la relation `article` :
        // ce service, et le gabarit qu'il alimente, ne lisent QUE les
        // colonnes propres de suivi.ligne_devis (designation,
        // prix_unitaire_ht, taux_tva, remise_pct, total_ht, deja copiees a
        // la creation de la ligne), jamais le catalogue.
        return LigneDevisModele::query()
            ->where('devis_id', $devis->getKey())
            ->orderBy('ordre')
            ->orderBy('id')
            ->get();
    }

    /**
     * @param  Collection<int, LigneDevisModele>  $lignes
     * @return array<string, mixed>
     */
    private function donneesVue(Devis $devis, Collection $lignes): array
    {
        $devis->loadMissing(['filiale', 'piste.tiers', 'contactDestinataire']);

        $modele = ModeleDevis::query()->where('filiale_id', $devis->filiale_id)->first();

        return [
            'devis' => $devis,
            'lignes' => $lignes,
            'modele' => $modele,
            'logoDataUri' => $this->logoDataUri($modele, $devis),
        ];
    }

    /**
     * ADR-L4-06 — le logo est incorpore SI l'extension gd est disponible ET
     * le fichier lisible, OMIS SINON, et l'omission est JOURNALISEE. Un
     * devis sans logo est un devis ; un devis qui ne se genere pas est un
     * blocage commercial (ext-gd MESUREE ABSENTE le 17/09/2026).
     */
    private function logoDataUri(?ModeleDevis $modele, Devis $devis): ?string
    {
        if ($modele === null || $modele->logo_path === null) {
            return null;
        }

        if (! extension_loaded('gd')) {
            Log::warning("GenerationPdfDevis : logo omis pour le devis #{$devis->getKey()}, extension gd absente (ADR-L4-06).");

            return null;
        }

        if (! Storage::disk($this->stockage->nomDisque())->exists($modele->logo_path)) {
            Log::warning("GenerationPdfDevis : logo omis pour le devis #{$devis->getKey()}, fichier illisible.");

            return null;
        }

        $contenu = Storage::disk($this->stockage->nomDisque())->get($modele->logo_path);
        $mime = Storage::disk($this->stockage->nomDisque())->mimeType($modele->logo_path);

        return 'data:'.($mime !== false ? $mime : 'image/png').';base64,'.base64_encode((string) $contenu);
    }
}
