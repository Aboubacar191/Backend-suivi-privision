<?php
/**
 * ARCHI-L4 § ADR-L4-06 regle 7 — gabarit du PDF d'un devis. CSS 2.1
 * uniquement (dompdf), mise en page en tableaux HTML.
 *
 * RG-30, ADR-L4-03, IMPOSE ET VERIFIE PAR TEST (GenerationPdfDevisTest) :
 * CE GABARIT NE LIT QUE LES VARIABLES QUI LUI SONT TRANSMISES PAR
 * Modules\Suivi\Services\GenerationPdfDevis::donneesVue(), ET CELLE-CI NE
 * CHARGE JAMAIS LA RELATION `article` SUR UNE LIGNE. Chaque colonne
 * affichee dans le tableau des lignes ($lignes) est une colonne PROPRE de
 * suivi_ligne_devis (designation, quantite, prix_unitaire_ht, remise_pct,
 * taux_tva, total_ht), copiee du catalogue A LA CREATION de la ligne et
 * jamais relue depuis suivi_article. N'AJOUTE AUCUNE REFERENCE A
 * `$ligne->article` DANS CE FICHIER : ce serait exactement la faute que
 * RG-30 est concue pour rendre impossible. DIVERGENCE VOLONTAIRE avec le
 * modele papier « offre financiere » fourni comme reference : celui-ci a
 * une colonne PRODUIT distincte de DESCRIPTION, ce gabarit les fusionne
 * dans la seule colonne `designation` deja existante plutot que de lire le
 * catalogue pour la reconstituer.
 *
 * MONTANTS ENTIERS FCFA, QUANTITES ET TAUX EN CHAINES DECIMALES (CLAUDE.md
 * regle 6, ADR-L4-01) : AUCUN round(), number_format(), floatval() ni cast
 * (float) sur un montant, une quantite ou un taux dans ce fichier — les
 * valeurs sont deja des entiers ou des chaines et sont imprimees TELLES
 * QUELLES. $montantEnLettres est deja une CHAINE produite par
 * Modules\Suivi\Services\NombreEnLettres a partir de total_ttc (entier) :
 * aucune conversion supplementaire ici.
 *
 * SOUS-TOTAUX DE SECTION ($enTeteSections, $sousTotauxSections) : ADDITIONS
 * DEJA CALCULEES par GenerationPdfDevis::regroupementSections() a partir de
 * total_ht DEJA STOCKES — ce gabarit se contente de LIRE ces deux tableaux
 * indexes par id de ligne, aucune logique de regroupement n'est ecrite ici.
 *
 * @var \Modules\Core\Models\Devis $devis
 * @var \Illuminate\Support\Collection<int, \Modules\Suivi\Models\LigneDevis> $lignes
 * @var \Modules\Suivi\Models\ModeleDevis|null $modele
 * @var string|null $logoDataUri
 * @var array<string, string|null> $textesTypes cles ordonnees : voir Modules\Suivi\Services\GenerationPdfDevis::CLES_TEXTE_TYPE_OFFRE_PAR_DEFAUT, ou suivi_modele_devis.cles_conditions_commerciales si regle (SPEC-DEVIS-2026-0001)
 * @var string|null $montantEnLettres null si $afficherMontantLettres est faux (jamais calcule dans ce cas)
 * @var array<int, bool> $enTeteSections en-tete de section a imprimer AVANT la ligne d'id donne
 * @var array<int, int> $sousTotauxSections sous-total a imprimer APRES la ligne d'id donne
 *
 * SPEC-DEVIS-2026-0001 (2026-10-09) — SEPT VARIABLES AJOUTEES, TOUTES AVEC UN
 * REPLI QUI REPRODUIT LE RENDU D'AVANT CETTE EXTENSION QUAND LA FILIALE NE
 * REGLE RIEN (calcule par Modules\Suivi\Services\GenerationPdfDevis, jamais
 * ici) :
 * @var string|null $couleurPrincipale hex RGB ('#1a1a1a' etc.) ou null = couleurs actuelles du gabarit, inchangees. Applique en ACCENT uniquement (titre, filet du total TTC), jamais une repeinte complete
 * @var string $intituleDocument remplace le texte fixe « DEVIS » du titre ; defaut 'Devis', mis en CAPITALES par la regle CSS `text-transform: uppercase` du h1 — la casse affichee reste IDENTIQUE a avant pour une filiale qui ne regle rien
 * @var array<string, string> $libellesColonnes six cles fermees (designation, quantite, prix_unitaire, remise, tva, total_ht), deja fusionnees avec les libelles actuels du gabarit
 * @var string|null $cachetDataUri image du cachet numerise (data URI), ou null — la ZONE reservee au cachet s'affiche dans tous les cas quand $afficherSignatureCommercial est vrai
 * @var bool $afficherSousTotauxSections si faux, SEULES les lignes de sous-total de section disparaissent (le regroupement et l'en-tete de section restent affiches)
 * @var bool $afficherMontantLettres si faux, la ligne « Arrete le present devis... » disparait
 * @var bool $afficherSignatureCommercial si faux, TOUT le bloc de cloture disparait (zone de signature/cachet ET nom/fonction du commercial)
 */
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Devis {{ $devis->numero }}</title>
<style>
    /* Marge de page dompdf par defaut (vendor/dompdf/dompdf/lib/res/html.css) :
       1.2cm sur les quatre cotes. On ne touche qu'au bas, elargi pour
       reserver la bande ou s'ancre le pied de page (position: fixed) sur
       CHAQUE page du document — sans cette reserve, un footer fixed se
       superposerait au contenu plutot que de rester sous lui. */
    @page { margin: 1.2cm 1.2cm 2.6cm 1.2cm; }
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1a1a1a; }
    table { width: 100%; border-collapse: collapse; }
    .entete-table td { vertical-align: top; padding-bottom: 12px; }
    .logo { max-height: 60px; }
    h1 { font-size: 16px; margin: 0 0 4px 0; text-transform: uppercase; }
    .raison-sociale { font-size: 12px; font-weight: bold; margin: 0; }
    .mentions { font-size: 8px; color: #444444; }
    table.encadre { margin-top: 8px; margin-bottom: 12px; }
    table.encadre td.case {
        border: 1px solid #1a1a1a;
        vertical-align: top;
        padding: 6px 8px;
        width: 50%;
    }
    table.encadre p { margin: 0 0 4px 0; }
    table.encadre ul.conditions { margin: 2px 0 0 0; padding-left: 14px; }
    table.encadre ul.conditions li { margin-bottom: 2px; }
    .destinataire { margin-top: 8px; margin-bottom: 12px; }
    table.lignes { margin-top: 8px; }
    table.lignes th, table.lignes td {
        border: 1px solid #cccccc;
        padding: 4px 6px;
        text-align: left;
        font-size: 9px;
    }
    table.lignes th { background-color: #eeeeee; }
    .montant { text-align: right; }
    tr.sous-total td { background-color: #f9f9f9; }
    table.totaux { width: 45%; margin-left: 55%; margin-top: 10px; }
    table.totaux td { padding: 3px 6px; font-size: 10px; }
    table.totaux td.libelle { text-align: left; }
    table.totaux td.valeur { text-align: right; }
    .total-ttc td { font-weight: bold; border-top: 1px solid #1a1a1a; }
    .montant-lettres { margin-top: 6px; font-size: 9px; font-style: italic; }
    .signature { margin-top: 28px; }
    .signature p { margin: 0; }
    .signature .nom-commercial { font-weight: bold; }
    /* AUDIT 2026-12-02 (modeles papier fournis, bons de commande filiales) —
       deux parties cote a cote : le devis engage le CLIENT (bon pour accord)
       autant que la filiale, la case client etait absente du gabarit. */
    table.signatures { width: 100%; margin-top: 28px; }
    table.signatures td { width: 50%; vertical-align: top; padding-right: 16px; }
    table.signatures .titre-signature { font-weight: bold; text-transform: uppercase; }
    table.signatures .lieu-date { margin: 4px 0 24px 0; }
    table.signatures .nom-signataire { font-weight: bold; margin-top: 4px; }
    /* SPEC-DEVIS-2026-0001 — zone TOUJOURS RESERVEE pour un cachet humide et
       une signature au stylo sur l'exemplaire imprime, que cachet_path soit
       renseigne ou non (hauteur sobre, contexte dompdf 10px de base). */
    .zone-cachet { height: 70px; margin-bottom: 4px; }
    .zone-cachet .cachet { max-height: 70px; }
    /* Fixe le pied de page AU BAS PHYSIQUE DE CHAQUE PAGE (pas apres le
       dernier bloc de contenu) : patron standard dompdf — "bottom" se
       resout par rapport au bas de la zone de contenu (voir @page
       ci-dessus), une valeur NEGATIVE le repousse dans la marge reservee. */
    .pied { position: fixed; bottom: -2.2cm; left: 0; right: 0; font-size: 8px; color: #444444; border-top: 1px solid #cccccc; padding-top: 6px; }
    .section { font-weight: bold; background-color: #f5f5f5; }
</style>
</head>
<body>

<table class="entete-table">
    <tr>
        <td style="width: 60%;">
            @if ($logoDataUri !== null)
                <img class="logo" src="{{ $logoDataUri }}" alt="">
            @endif
            <p class="raison-sociale">{{ $devis->filiale->raison_sociale }}</p>
            @if ($devis->filiale->adresse !== null)
                <p>{{ $devis->filiale->adresse }}</p>
            @endif
            <p>
                @if ($devis->filiale->rccm !== null) RCCM : {{ $devis->filiale->rccm }} @endif
                @if ($devis->filiale->compte_contribuable !== null) — Compte contribuable : {{ $devis->filiale->compte_contribuable }} @endif
            </p>
            @if ($devis->filiale->telephone !== null || $devis->filiale->email !== null)
                <p>
                    @if ($devis->filiale->telephone !== null) {{ $devis->filiale->telephone }} @endif
                    @if ($devis->filiale->email !== null) — {{ $devis->filiale->email }} @endif
                </p>
            @endif
            @if ($modele !== null && $modele->entete !== null)
                <p class="mentions">{!! nl2br(e($modele->entete)) !!}</p>
            @endif
        </td>
        <td style="width: 40%; text-align: right;">
            <h1 @if ($couleurPrincipale !== null) style="color: {{ $couleurPrincipale }};" @endif>{{ $intituleDocument }} {{ $devis->numero }}</h1>
            @if ($devis->version > 1)
                <p>Version {{ $devis->version }}</p>
            @endif
            @if ($devis->date_emission !== null)
                <p>Date d'emission : {{ $devis->date_emission->toDateString() }}</p>
            @endif
            @if ($devis->date_validite !== null)
                <p>Valide jusqu'au : {{ $devis->date_validite->toDateString() }}</p>
            @endif
            <p>Devise : {{ $devis->devise }}</p>
        </td>
    </tr>
</table>

{{-- Encadre deux colonnes (exemplaire filiale « offre financiere ») :
     gauche = reference du document + client, droite = commercial porteur +
     conditions commerciales de la filiale. --}}
<table class="encadre">
    <tr>
        <td class="case">
            <p><strong>Document :</strong> {{ $devis->numero }}
                @if ($devis->date_emission !== null) — Du {{ $devis->date_emission->toDateString() }} @endif
            </p>
            @if ($devis->piste->tiers !== null)
                <p><strong>Client :</strong> {{ $devis->piste->tiers->raison_sociale }}</p>
            @endif
        </td>
        <td class="case">
            @if ($devis->piste->porteur !== null)
                <p><strong>Affaire suivie par :</strong> {{ $devis->piste->porteur->prenom }} {{ $devis->piste->porteur->nom }}
                    @if ($devis->piste->porteur->telephone !== null) — {{ $devis->piste->porteur->telephone }} @endif
                </p>
            @endif
            <p><strong>Conditions commerciales :</strong></p>
            {{--
                SPEC-DEVIS-2026-0001 — boucle sur $textesTypes, qui ITERE
                DANS L'ORDRE DE suivi_modele_devis.cles_conditions_commerciales
                (ou du repli a six cles si rien n'est regle) : CE TABLEAU
                N'EST JAMAIS RETRIE ICI, l'ordre d'affichage est entierement
                decide par Modules\Suivi\Services\GenerationPdfDevis.

                La ligne fixe « Validite de l'offre » (core_devis.date_validite,
                PAS un texte_type) est inseree APRES LE DEUXIEME ELEMENT de la
                liste (index 1), EXACTEMENT LA POSITION QU'ELLE OCCUPAIT AVANT
                CETTE MISSION dans le repli par defaut (entre mise_en_service
                et garantie) — ce qui reproduit le rendu d'avant AU CARACTERE
                PRES pour une filiale qui ne regle rien. Pour une liste
                personnalisee de moins de deux cles, la ligne est ajoutee a la
                fin (repli raisonnable, non specifie par ailleurs).
            --}}
            <ul class="conditions">
                @php $clesOrdre = array_keys($textesTypes); @endphp
                @foreach ($clesOrdre as $index => $cle)
                    @if ($textesTypes[$cle] !== null)
                        <li>{{ $textesTypes[$cle] }}</li>
                    @endif
                    @if ($index === 1 && $devis->date_validite !== null)
                        <li>Validite de l'offre : {{ $devis->date_validite->toDateString() }}</li>
                    @endif
                @endforeach
                @if (count($clesOrdre) < 2 && $devis->date_validite !== null)
                    <li>Validite de l'offre : {{ $devis->date_validite->toDateString() }}</li>
                @endif
            </ul>
        </td>
    </tr>
</table>

@if ($devis->contactDestinataire !== null)
    <div class="destinataire">
        <p>A l'attention de : {{ $devis->contactDestinataire->prenom }} {{ $devis->contactDestinataire->nom }}
            @if ($devis->contactDestinataire->fonction !== null) ({{ $devis->contactDestinataire->fonction }}) @endif
        </p>
    </div>
@endif

<table class="lignes">
    <thead>
        <tr>
            <th>{{ $libellesColonnes['designation'] }}</th>
            <th>{{ $libellesColonnes['quantite'] }}</th>
            <th class="montant">{{ $libellesColonnes['prix_unitaire'] }}</th>
            <th class="montant">{{ $libellesColonnes['remise'] }}</th>
            <th class="montant">{{ $libellesColonnes['tva'] }}</th>
            <th class="montant">{{ $libellesColonnes['total_ht'] }}</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lignes as $ligne)
            @if ($enTeteSections[$ligne->id] ?? false)
                <tr class="section">
                    <td colspan="6">{{ $ligne->section }}</td>
                </tr>
            @endif
            <tr>
                <td>{{ $ligne->designation }}</td>
                <td>{{ $ligne->quantite }}</td>
                <td class="montant">{{ $ligne->prix_unitaire_ht }} {{ $devis->devise }}</td>
                <td class="montant">{{ $ligne->remise_pct }} %</td>
                <td class="montant">{{ $ligne->taux_tva }} %</td>
                <td class="montant">{{ $ligne->total_ht }} {{ $devis->devise }}</td>
            </tr>
            @if ($afficherSousTotauxSections && isset($sousTotauxSections[$ligne->id]))
                <tr class="sous-total">
                    <td colspan="5" class="montant"><strong>Total {{ $ligne->section }}</strong></td>
                    <td class="montant"><strong>{{ $sousTotauxSections[$ligne->id] }} {{ $devis->devise }}</strong></td>
                </tr>
            @endif
        @endforeach
    </tbody>
</table>

{{-- ADR-L2-05 — les totaux imprimes sont ceux STOCKES sur l'en-tete du
     devis (core_devis.total_ht/total_tva/total_ttc/total_recurrent_mensuel_ht),
     JAMAIS recalcules ici : ce sont eux qui font autorite, et un devis
     numerote ne les recalcule plus (RG-33). --}}
<table class="totaux">
    <tr>
        <td class="libelle">Remise globale</td>
        <td class="valeur">{{ $devis->remise_globale }} %</td>
    </tr>
    <tr>
        <td class="libelle">Total HT</td>
        <td class="valeur">{{ $devis->total_ht }} {{ $devis->devise }}</td>
    </tr>
    <tr>
        <td class="libelle">Total TVA</td>
        <td class="valeur">{{ $devis->total_tva }} {{ $devis->devise }}</td>
    </tr>
    <tr class="total-ttc">
        <td class="libelle" @if ($couleurPrincipale !== null) style="border-top: 1px solid {{ $couleurPrincipale }};" @endif>Total TTC</td>
        <td class="valeur" @if ($couleurPrincipale !== null) style="border-top: 1px solid {{ $couleurPrincipale }};" @endif>{{ $devis->total_ttc }} {{ $devis->devise }}</td>
    </tr>
    @if ($devis->total_recurrent_mensuel_ht > 0)
        <tr>
            <td class="libelle">Dont recurrent mensuel HT</td>
            <td class="valeur">{{ $devis->total_recurrent_mensuel_ht }} {{ $devis->devise }}</td>
        </tr>
    @endif
</table>

@if ($afficherMontantLettres)
    <p class="montant-lettres">Arrêté le présent devis à la somme de {{ $montantEnLettres }} francs CFA TTC.</p>
@endif

@if ($afficherSignatureCommercial && $devis->piste->porteur !== null)
    <table class="signatures">
        <tr>
            <td>
                <p class="titre-signature">Signature client</p>
                <p class="lieu-date">
                    @if ($devis->filiale->ville !== null){{ $devis->filiale->ville }}, @endif
                    @if ($devis->date_emission !== null) le {{ $devis->date_emission->toDateString() }} @endif
                </p>
                @if ($devis->piste->tiers !== null)
                    <p class="nom-signataire">{{ $devis->piste->tiers->raison_sociale }}</p>
                @endif
                @if ($devis->contactDestinataire !== null)
                    <p>{{ $devis->contactDestinataire->prenom }} {{ $devis->contactDestinataire->nom }}
                        @if ($devis->contactDestinataire->fonction !== null) ({{ $devis->contactDestinataire->fonction }}) @endif
                    </p>
                @endif
            </td>
            <td>
                <p class="titre-signature">Signature {{ $devis->filiale->raison_sociale }}</p>
                {{-- SPEC-DEVIS-2026-0001 — zone TOUJOURS RESERVEE (cachet ET
                     signature manuscrite physique), que $cachetDataUri soit null ou
                     non : seule l'IMAGE a l'interieur est conditionnelle. --}}
                <div class="zone-cachet">
                    @if ($cachetDataUri !== null)
                        <img class="cachet" src="{{ $cachetDataUri }}" alt="">
                    @endif
                </div>
                <p class="nom-commercial">{{ $devis->piste->porteur->prenom }} {{ $devis->piste->porteur->nom }}</p>
                @if ($devis->piste->porteur->fonction !== null)
                    <p>{{ $devis->piste->porteur->fonction }}</p>
                @endif
            </td>
        </tr>
    </table>
@endif

@if ($modele !== null && ($modele->pied !== null || $modele->mentions_legales !== null))
    <div class="pied">
        @if ($modele->mentions_legales !== null)
            <p>{!! nl2br(e($modele->mentions_legales)) !!}</p>
        @endif
        @if ($modele->pied !== null)
            <p>{!! nl2br(e($modele->pied)) !!}</p>
        @endif
    </div>
@endif

</body>
</html>
