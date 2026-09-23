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
 * suivi.ligne_devis (designation, quantite, prix_unitaire_ht, remise_pct,
 * taux_tva, total_ht), copiee du catalogue A LA CREATION de la ligne et
 * jamais relue depuis suivi.article. N'AJOUTE AUCUNE REFERENCE A
 * `$ligne->article` DANS CE FICHIER : ce serait exactement la faute que
 * RG-30 est concue pour rendre impossible.
 *
 * MONTANTS ENTIERS FCFA, QUANTITES ET TAUX EN CHAINES DECIMALES (CLAUDE.md
 * regle 6, ADR-L4-01) : AUCUN round(), number_format(), floatval() ni cast
 * (float) sur un montant, une quantite ou un taux dans ce fichier — les
 * valeurs sont deja des entiers ou des chaines et sont imprimees TELLES
 * QUELLES.
 *
 * @var \Modules\Core\Models\Devis $devis
 * @var \Illuminate\Support\Collection<int, \Modules\Suivi\Models\LigneDevis> $lignes
 * @var \Modules\Suivi\Models\ModeleDevis|null $modele
 * @var string|null $logoDataUri
 */
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Devis {{ $devis->numero }}</title>
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1a1a1a; }
    table { width: 100%; border-collapse: collapse; }
    .entete-table td { vertical-align: top; padding-bottom: 12px; }
    .logo { max-height: 60px; }
    h1 { font-size: 16px; margin: 0 0 4px 0; }
    .raison-sociale { font-size: 12px; font-weight: bold; margin: 0; }
    .mentions { font-size: 8px; color: #444444; }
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
    table.totaux { width: 45%; margin-left: 55%; margin-top: 10px; }
    table.totaux td { padding: 3px 6px; font-size: 10px; }
    table.totaux td.libelle { text-align: left; }
    table.totaux td.valeur { text-align: right; }
    .total-ttc td { font-weight: bold; border-top: 1px solid #1a1a1a; }
    .pied { margin-top: 24px; font-size: 8px; color: #444444; border-top: 1px solid #cccccc; padding-top: 6px; }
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
            <h1>DEVIS {{ $devis->numero }}</h1>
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

<div class="destinataire">
    @if ($devis->piste->tiers !== null)
        <p><strong>Client :</strong> {{ $devis->piste->tiers->raison_sociale }}</p>
        @if ($devis->piste->tiers->adresse_postale !== null)
            <p>{{ $devis->piste->tiers->adresse_postale }}</p>
        @endif
    @endif
    @if ($devis->contactDestinataire !== null)
        <p>A l'attention de : {{ $devis->contactDestinataire->prenom }} {{ $devis->contactDestinataire->nom }}
            @if ($devis->contactDestinataire->fonction !== null) ({{ $devis->contactDestinataire->fonction }}) @endif
        </p>
    @endif
</div>

<table class="lignes">
    <thead>
        <tr>
            <th>Designation</th>
            <th>Quantite</th>
            <th class="montant">Prix unitaire HT</th>
            <th class="montant">Remise</th>
            <th class="montant">TVA</th>
            <th class="montant">Total HT</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($lignes as $ligne)
            @if ($ligne->section !== null)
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
        @endforeach
    </tbody>
</table>

{{-- ADR-L2-05 — les totaux imprimes sont ceux STOCKES sur l'en-tete du
     devis (core.devis.total_ht/total_tva/total_ttc/total_recurrent_mensuel_ht),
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
        <td class="libelle">Total TTC</td>
        <td class="valeur">{{ $devis->total_ttc }} {{ $devis->devise }}</td>
    </tr>
    @if ($devis->total_recurrent_mensuel_ht > 0)
        <tr>
            <td class="libelle">Dont recurrent mensuel HT</td>
            <td class="valeur">{{ $devis->total_recurrent_mensuel_ht }} {{ $devis->devise }}</td>
        </tr>
    @endif
</table>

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
