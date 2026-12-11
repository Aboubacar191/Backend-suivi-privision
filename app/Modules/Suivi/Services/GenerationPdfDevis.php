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
use Modules\Suivi\Models\TexteType;
use Throwable;

/**
 * ARCHI-L4 § ADR-L4-06, ADR-L4-07 — POST /suivi/devis/{id}/pdf. Genere (ou
 * retrouve) le document PDF d'un devis NUMEROTE et ecrit
 * core_devis.pdf_path. SEUL ecrivain de cette colonne cote suivi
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
 * core_devis.pdf_path est deja renseigne, cette methode rend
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

    /**
     * Offre financiere (exemplaire filiale) — les cles suivi_texte_type lues
     * par DEFAUT pour le bloc « Conditions commerciales » du gabarit :
     * condition de reglement, disponibilite des equipements (cle choisie
     * « mise_en_service », aucune cle existante de sens plus proche trouvee
     * en base/seedee), garantie et support, CGV, penalites de retard,
     * conditions de resiliation. La validite de l'offre N'EST PAS ici : c'est
     * la vraie colonne core_devis.date_validite, deja existante
     * (RG-32/ADR-L4-06).
     *
     * ELARGIE DE TROIS A SIX CLES — SPEC-DEVIS-2026-0001 (2026-10-09,
     * decision produit). RENOMMEE (ex. CLES_TEXTE_TYPE_OFFRE) : ce tableau
     * N'EST PLUS LA SEULE LISTE POSSIBLE, c'est desormais le REPLI quand
     * suivi_modele_devis.cles_conditions_commerciales vaut null — voir
     * textesTypes() ci-dessous, qui prend desormais le modele en parametre.
     *
     * AUCUNE LISTE BLANCHE DE CLES sur suivi_texte_type (TexteType, docblock :
     * « un texte type est LU PAR UN UTILISATEUR, qui la choisit ») : ce
     * tableau est un choix de CE gabarit, pas une contrainte du modele — rien
     * a ajouter a EcritureTexteTypeRequest.
     */
    private const CLES_TEXTE_TYPE_OFFRE_PAR_DEFAUT = [
        'conditions_paiement',
        'mise_en_service',
        'garantie',
        'conditions_generales_vente',
        'penalites_retard',
        'conditions_resiliation',
    ];

    /**
     * SPEC-DEVIS-2026-0001 — libelles ACTUELS des six colonnes du tableau de
     * lignes, RECOPIES VERBATIM de resources/views/pdf/devis.blade.php
     * (orthographe et accents INCHANGES, y compris les manques d'accent
     * deja presents — ce n'est pas l'objet de cette mission). REPLI quand
     * suivi_modele_devis.libelles_colonnes vaut null, ou qu'une cle y est
     * absente/null.
     *
     * @var array<string, string>
     */
    private const LIBELLES_COLONNES_PAR_DEFAUT = [
        'designation' => 'Designation',
        'quantite' => 'Quantite',
        'prix_unitaire' => 'Prix unitaire HT',
        'remise' => 'Remise',
        'tva' => 'TVA',
        'total_ht' => 'Total HT',
    ];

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

        // CTRL-L4-B : seule colonne ecrite ici sur core_devis, pdf_path,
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
     * que le gabarit lit EXCLUSIVEMENT les colonnes de suivi_ligne_devis,
     * jamais suivi_article : le HTML est un texte lisible, contrairement au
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
        // colonnes propres de suivi_ligne_devis (designation,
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
        $devis->loadMissing(['filiale', 'piste.tiers', 'piste.porteur', 'contactDestinataire']);

        $modele = ModeleDevis::query()->where('filiale_id', $devis->filiale_id)->first();

        $regroupement = $this->regroupementSections($lignes);

        // PHPStan (2.2.14) signale "nullsafe.neverNull" sur le patron inline
        // '$modele?->prop ?? defaut' en une seule expression — reproductible
        // meme avec une propriete nullable (verifie par reproduction isolee
        // hors de ce fichier), donc SANS RAPPORT avec la nullabilite reelle
        // de $modele (prouvee par GenerationPdfDevisTest, qui exerce
        // extensivement $modele === null). Affectation en DEUX ETAPES,
        // STRICTEMENT EQUIVALENTE A L'EXECUTION, qui evite ce motif precis
        // sans changer le comportement.
        $brutIntitule = $modele?->intitule_document;
        $intituleDocument = $brutIntitule ?? 'Devis';
        $brutSousTotaux = $modele?->afficher_sous_totaux_sections;
        $afficherSousTotauxSections = $brutSousTotaux ?? true;
        $brutSignatureCommercial = $modele?->afficher_signature_commercial;
        $afficherSignatureCommercial = $brutSignatureCommercial ?? true;

        return [
            'devis' => $devis,
            'lignes' => $lignes,
            'modele' => $modele,
            'logoDataUri' => $this->logoDataUri($modele, $devis),
            'cachetDataUri' => $this->cachetDataUri($modele, $devis),
            'textesTypes' => $this->textesTypes($devis, $modele),
            'montantEnLettres' => $this->afficherMontantLettres($modele)
                ? NombreEnLettres::nombreEnLettres($devis->total_ttc)
                : null,
            'enTeteSections' => $regroupement['enTeteSections'],
            'sousTotauxSections' => $regroupement['sousTotauxSections'],
            'couleurPrincipale' => $modele?->couleur_principale,
            'intituleDocument' => $intituleDocument,
            'libellesColonnes' => $this->libellesColonnes($modele),
            'afficherSousTotauxSections' => $afficherSousTotauxSections,
            'afficherMontantLettres' => $this->afficherMontantLettres($modele),
            'afficherSignatureCommercial' => $afficherSignatureCommercial,
        ];
    }

    /**
     * SPEC-DEVIS-2026-0001 — l'ORDRE DU TABLEAU EST L'ORDRE D'AFFICHAGE
     * (ne trie JAMAIS ce tableau, ne le reconstruit JAMAIS par ordre
     * alphabetique) : $modele?->cles_conditions_commerciales sert A LA FOIS
     * de liste de cles a chercher ET d'ordre d'iteration du tableau rendu
     * (PHP conserve l'ordre d'insertion d'un tableau associatif). Repli sur
     * self::CLES_TEXTE_TYPE_OFFRE_PAR_DEFAUT si le modele est null ou si le
     * champ vaut null — comportement IDENTIQUE a avant cette mission dans ce
     * cas (memes trois premieres cles, dans le meme ordre).
     *
     * @return array<string, string|null>
     */
    private function textesTypes(Devis $devis, ?ModeleDevis $modele): array
    {
        // PHPStan (2.2.14) signale "nullsafe.neverNull" sur '?->prop ?? defaut'
        // en une seule expression, meme pour une propriete nullable — motif
        // deja documente dans donneesVue() ci-dessus. Affectation en deux
        // etapes, equivalente a l'execution.
        $brutCles = $modele?->cles_conditions_commerciales;
        $cles = $brutCles ?? self::CLES_TEXTE_TYPE_OFFRE_PAR_DEFAUT;

        $trouves = TexteType::query()
            ->where('filiale_id', $devis->filiale_id)
            ->whereIn('cle', $cles)
            ->get()
            ->pluck('contenu', 'cle');

        $resultat = [];
        foreach ($cles as $cle) {
            $resultat[$cle] = $trouves->get($cle);
        }

        return $resultat;
    }

    /**
     * SPEC-DEVIS-2026-0001 — fusion defauts/overrides : une cle absente ou
     * valant null dans suivi_modele_devis.libelles_colonnes retombe sur le
     * libelle ACTUEL du gabarit (self::LIBELLES_COLONNES_PAR_DEFAUT),
     * VERBATIM. Modele null ou champ null : les SIX libelles par defaut,
     * inchanges — comportement IDENTIQUE a avant cette mission.
     *
     * @return array<string, string>
     */
    private function libellesColonnes(?ModeleDevis $modele): array
    {
        $brutLibelles = $modele?->libelles_colonnes;
        $overrides = $brutLibelles ?? [];

        $resultat = [];
        foreach (self::LIBELLES_COLONNES_PAR_DEFAUT as $cle => $defaut) {
            $resultat[$cle] = $overrides[$cle] ?? $defaut;
        }

        return $resultat;
    }

    /**
     * SPEC-DEVIS-2026-0001 — ne calcule PAS NombreEnLettres::nombreEnLettres()
     * quand le resultat n'est jamais affiche (le flag gouverne un calcul,
     * pas seulement un affichage) : modele null ou champ null retombe sur
     * true, comportement IDENTIQUE a avant cette mission (le calcul tournait
     * systematiquement).
     */
    private function afficherMontantLettres(?ModeleDevis $modele): bool
    {
        $brut = $modele?->afficher_montant_lettres;

        return $brut ?? true;
    }

    /**
     * Sous-totaux par section (exemplaire filiale « offre financiere ») :
     * ADDITION de suivi_ligne_devis.total_ht DEJA STOCKES des lignes d'un
     * meme groupe contigu de section, JAMAIS un recalcul depuis quantite x
     * prix x remise (RG-34, deja calcule et persiste par CalculDevis). Le
     * gabarit ne fait ensuite que des lectures de cles ($enTeteSections,
     * $sousTotauxSections indexes par id de ligne) : aucune logique de
     * regroupement dans la vue.
     *
     * @param  Collection<int, LigneDevisModele>  $lignes
     * @return array{enTeteSections: array<int, bool>, sousTotauxSections: array<int, int>}
     */
    private function regroupementSections(Collection $lignes): array
    {
        $lignesIndexees = $lignes->values();
        $dernierIndex = $lignesIndexees->count() - 1;

        $enTeteSections = [];
        $sousTotauxSections = [];
        $sectionCourante = null;
        $sommeCourante = 0;

        foreach ($lignesIndexees as $index => $ligne) {
            if ($ligne->section !== null && $ligne->section !== $sectionCourante) {
                $enTeteSections[$ligne->getKey()] = true;
                $sectionCourante = $ligne->section;
                $sommeCourante = 0;
            }

            if ($ligne->section !== null) {
                $sommeCourante += $ligne->total_ht;
            }

            $prochaine = $index < $dernierIndex ? $lignesIndexees[$index + 1] : null;

            if ($ligne->section !== null && ($prochaine === null || $prochaine->section !== $ligne->section)) {
                $sousTotauxSections[$ligne->getKey()] = $sommeCourante;
            }
        }

        return ['enTeteSections' => $enTeteSections, 'sousTotauxSections' => $sousTotauxSections];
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

    /**
     * SPEC-DEVIS-2026-0001 — MIROIR EXACT DE logoDataUri() ci-dessus, pour
     * le cachet numerise. Meme garantie : extension gd chargee, fichier
     * lisible, sinon omission JOURNALISEE, JAMAIS de blocage de la
     * generation (ADR-L4-06). La zone de signature reste reservee dans le
     * gabarit meme quand cette methode rend null.
     */
    private function cachetDataUri(?ModeleDevis $modele, Devis $devis): ?string
    {
        if ($modele === null || $modele->cachet_path === null) {
            return null;
        }

        if (! extension_loaded('gd')) {
            Log::warning("GenerationPdfDevis : cachet omis pour le devis #{$devis->getKey()}, extension gd absente (ADR-L4-06).");

            return null;
        }

        $disque = Storage::disk($this->stockage->nomDisque());

        if (! $disque->exists($modele->cachet_path)) {
            Log::warning("GenerationPdfDevis : cachet omis pour le devis #{$devis->getKey()}, fichier illisible.");

            return null;
        }

        $contenu = $disque->get($modele->cachet_path);
        $mime = $disque->mimeType($modele->cachet_path);

        return 'data:'.($mime !== false ? $mime : 'image/png').';base64,'.base64_encode((string) $contenu);
    }
}
