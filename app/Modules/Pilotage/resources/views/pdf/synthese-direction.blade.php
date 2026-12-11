<?php
/**
 * Gabarit du PDF de synthese de direction — AJOUTE le 2026-10-05, voir
 * Modules\Pilotage\Services\SynthesePdf. CSS 2.1 uniquement (dompdf), mise
 * en page en tableaux HTML, meme convention que app/Modules/Suivi/resources/
 * views/pdf/devis.blade.php (seul autre gabarit PDF du projet).
 *
 * CE GABARIT NE LIT QUE LE TABLEAU RENDU PAR Modules\Pilotage\Services\
 * TableauDeBord::direction() (memes cles, meme forme que
 * TableauBordDirectionPilotageResource/API-L7 TableauBordDirectionPilotage)
 * — AUCUN RECALCUL ICI (CLAUDE.md § 2).
 *
 * MONTANTS ENTIERS FCFA (CLAUDE.md regle 6) : number_format() n'est utilise
 * ICI QUE POUR L'AFFICHAGE (separateur de milliers), jamais pour arrondir ou
 * transformer une valeur deja entiere — meme discipline que les pipes
 * d'affichage du frontend (shared/utils/nombres.util.ts).
 *
 * @var array{id: int, code: string, raison_sociale: string, devise: string} $filiale
 * @var array{id: int, libelle: string, date_debut: string, date_fin: string, objectif_ca: int, scenario: string, statut: string} $jeu
 * @var string $jour_de_reference
 * @var int $objectif_ca
 * @var int $ca_signe
 * @var int $ecart_absolu
 * @var string|null $ecart_relatif
 * @var array{pipeline_pondere: int, ca_restant: int, ratio: string|null} $couverture_pipeline
 * @var string|null $statut_courant
 * @var list<array<string, mixed>> $par_ligne_offre
 */

$libellesScenario = ['prudent' => 'Prudent', 'median' => 'Médian', 'offensif' => 'Offensif'];
$libellesStatut = ['securise' => 'Sécurisé', 'vigilance' => 'Vigilance', 'risque' => 'À risque'];

$montant = static fn (?int $v): string => $v === null ? '—' : number_format($v, 0, ',', ' ').' FCFA';
$pourcentage = static function (?string $v): string {
    if ($v === null) {
        return '—';
    }

    return number_format(((float) $v) * 100, 0, ',', ' ').' %';
};
// Noms de mois francais en dur (ET-02) : ni l'extension intl ni une
// locale serveur francaise ne sont garanties disponibles (meme prudence
// que l'extension gd, absente mesuree sur ce poste — GenerationPdfDevis).
$moisFrancais = [1 => 'janvier', 'février', 'mars', 'avril', 'mai', 'juin', 'juillet', 'août', 'septembre', 'octobre', 'novembre', 'décembre'];
$moisAnnee = static function (string $iso) use ($moisFrancais): string {
    $date = new DateTime($iso);

    return $moisFrancais[(int) $date->format('n')].' '.$date->format('Y');
};
?>
<!DOCTYPE html>
<html lang="fr">
<head>
<meta charset="utf-8">
<title>Synthèse de période — {{ $filiale['raison_sociale'] }}</title>
<style>
    body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #1a1a1a; }
    table { width: 100%; border-collapse: collapse; }
    .entete-table td { vertical-align: top; padding-bottom: 10px; border-bottom: 1px solid #cccccc; }
    .raison-sociale { font-size: 13px; font-weight: bold; margin: 0; }
    .mut { color: #555555; }
    h1 { font-size: 17px; margin: 14px 0 2px 0; }
    .sous-titre { color: #444444; margin: 0 0 14px 0; }
    .statut-securise { color: #0e7c6b; font-weight: bold; }
    .statut-vigilance { color: #c8841a; font-weight: bold; }
    .statut-risque { color: #b23a2b; font-weight: bold; }
    table.kpi { margin-bottom: 16px; }
    table.kpi td { width: 25%; border: 1px solid #dde4e2; padding: 8px 10px; vertical-align: top; }
    table.kpi .libelle { display: block; font-size: 9px; color: #555555; margin-bottom: 3px; }
    table.kpi .valeur { display: block; font-size: 13px; font-weight: bold; }
    .valeur-danger { color: #b23a2b; }
    .sous-bloc-titre { display: block; font-size: 12px; font-weight: bold; margin: 10px 0 6px 0; }
    table.lignes th, table.lignes td { border: 1px solid #cccccc; padding: 4px 6px; text-align: left; font-size: 9px; }
    table.lignes th { background-color: #eeeeee; }
    .num { text-align: right; }
    .pied { margin-top: 20px; font-size: 8px; color: #666666; border-top: 1px solid #cccccc; padding-top: 6px; }
</style>
</head>
<body>

<table class="entete-table">
    <tr>
        <td style="width: 60%;">
            <p class="raison-sociale">{{ $filiale['raison_sociale'] }}</p>
            <p class="mut">Synthèse de période · {{ (new DateTime($jour_de_reference))->format('d/m/Y') }}</p>
        </td>
        <td style="width: 40%; text-align: right;" class="mut">
            Devise : {{ $filiale['devise'] }}
        </td>
    </tr>
</table>

<h1>Synthèse pour le comité de direction</h1>
<p class="sous-titre">
    Période {{ $moisAnnee($jeu['date_debut']) }} – {{ $moisAnnee($jeu['date_fin']) }}
    · scénario {{ $libellesScenario[$jeu['scenario']] ?? $jeu['scenario'] }}
    · statut
    <span class="{{ $statut_courant !== null ? 'statut-'.$statut_courant : '' }}">
        {{ $statut_courant !== null ? ($libellesStatut[$statut_courant] ?? $statut_courant) : '—' }}
    </span>
</p>

<table class="kpi">
    <tr>
        <td><span class="libelle">Objectif</span><span class="valeur">{{ $montant($objectif_ca) }}</span></td>
        <td><span class="libelle">CA signé</span><span class="valeur">{{ $montant($ca_signe) }}</span></td>
        <td><span class="libelle">Écart au cumul</span><span class="valeur {{ $ecart_absolu < 0 ? 'valeur-danger' : '' }}">{{ $montant($ecart_absolu) }}</span></td>
        <td><span class="libelle">Couverture</span><span class="valeur">{{ $pourcentage($couverture_pipeline['ratio']) }}</span></td>
    </tr>
</table>

<span class="sous-bloc-titre">Écarts par ligne d'offre</span>
<table class="lignes">
    <thead>
        <tr>
            <th>Ligne</th>
            <th class="num">Objectif</th>
            <th class="num">CA signé</th>
            <th class="num">Couverture</th>
        </tr>
    </thead>
    <tbody>
        @foreach ($par_ligne_offre as $ligne)
            <tr>
                <td>{{ $ligne['ligne_offre']['libelle'] }}</td>
                <td class="num">{{ $montant($ligne['objectif_ligne']) }}</td>
                <td class="num">{{ $montant($ligne['ca_signe']) }}</td>
                <td class="num">{{ $pourcentage($ligne['couverture']) }}</td>
            </tr>
        @endforeach
    </tbody>
</table>

<div class="pied">
    Document généré automatiquement depuis Pilocom — les grandeurs figées proviennent de pilotage_suivi_periode et
    pilotage_cascade_calculee, lues et jamais recalculées à l'édition.
</div>

</body>
</html>
