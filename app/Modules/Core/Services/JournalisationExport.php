<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Exceptions\DonneeInvalideMetier;

/**
 * ADR-L7-04, ARCHI-L7 standards.exports (plafond_de_lignes,
 * journalisation_obligatoire, nom_du_fichier) — PARTAGE ENTRE LES DEUX
 * FAMILLES D'EXPORTS (Modules\Suivi\Services\ExportListe, Modules\Pilotage\
 * Services\ExportPilotage) : le plafond, le message de refus, l'ecriture
 * d'audit et la reconstruction du nom de fichier ne dependent d'AUCUNE table
 * de suivi ni de pilotage — meme critere qu'ARB-L7-10 pour
 * Modules\Core\Services\DeviseDeConsolidation : UN exemplaire, jamais une
 * copie par module vouee a diverger (ADR-L1-12, BUG-L4-07, BUG-L4-11,
 * BUG-L6-02 : la regle en deux exemplaires, deja payee quatre fois).
 */
final class JournalisationExport
{
    public const int PLAFOND_LIGNES = 10_000;

    public function __construct(private readonly JournalAudit $journalAudit) {}

    /**
     * ARCHI-L7 standards.exports.plafond_de_lignes — 422
     * 'export_trop_volumineux', jete AVANT tout octet streame : le
     * denombrement (COUNT, apres perimetre ET filtres) precede TOUJOURS la
     * construction du classeur. LE MESSAGE PORTE LE NOMBRE DEMANDE ET LE
     * PLAFOND, pour que l'appelant sache de combien restreindre — AUCUNE
     * TRONCATURE SILENCIEUSE.
     */
    public function verifierPlafond(string $ressource, int $nombreDemande): void
    {
        if ($nombreDemande <= self::PLAFOND_LIGNES) {
            return;
        }

        throw new DonneeInvalideMetier(
            'export_trop_volumineux',
            sprintf(
                "L'export « %s » porte sur %d lignes, au-dela du plafond de %d. Restreignez vos filtres pour reduire le nombre de lignes.",
                $ressource,
                $nombreDemande,
                self::PLAFOND_LIGNES,
            ),
        );
    }

    /**
     * ARCHI-L7 standards.exports.journalisation_obligatoire — ET-06, ET-08.
     * ECRIT AVANT LE PREMIER OCTET STREAME : l'appelant journalise PUIS
     * construit le flux (Modules\Core\Services\EcritureExportXlsx::flux()),
     * jamais l'inverse — un export interrompu apres cet appel a quand meme
     * laisse une trace, ce qui est le point precis d'ET-08 (une sortie de
     * donnees personnelles doit etre tracable, abouti ou non).
     *
     * PASSE PAR Modules\Core\Services\JournalAudit::enregistrer(), JAMAIS
     * par un insert direct depuis suivi ou pilotage : c'est ce qui maintient
     * a zero les seuils ecritures_de_suivi_dans_une_table_core et
     * ecritures_de_pilotage_dans_une_table_core (les deux modules injectent
     * ce service, ils ne nomment aucune table de core).
     *
     * $filialeId EST TOUJOURS FOURNI, JAMAIS NULL : core_journal_audit porte
     * chk_journal_audit_objet CHECK ((objet_type IS NULL) = (objet_id IS
     * NULL)) — objet_type ('la ressource') et objet_id doivent etre
     * simultanement presents ou absents, EXACTEMENT le patron deja suivi par
     * Modules\Core\Policies\Concerns\VerifiePerimetre::dansLePerimetre() sur
     * un refus 'contexte_filiale' (objet_id = l'identifiant de la filiale
     * visee). Chaque export porte ici la filiale DE SON PERIMETRE (ExportListe
     * ET ExportPilotage sont tous deux restreints a la filiale de contexte,
     * jamais une consolidation) : c'est l'ancre la plus naturelle, absente
     * de tout risque de violer la contrainte.
     *
     * $format : AJOUTE le 2026-10-05 pour Modules\Pilotage\Services\SynthesePdf
     * (seul appelant a passer 'pdf' — les huit exports XLSX existants
     * n'appellent jamais ce parametre, leur defaut 'xlsx' reste inchange).
     *
     * @param  array<string, mixed>  $filtres
     */
    public function journaliser(?int $utilisateurId, string $ressource, int $filialeId, array $filtres, int $nombreLignes, ?string $ip, string $format = 'xlsx'): void
    {
        $this->journalAudit->enregistrer(
            utilisateurId: $utilisateurId,
            action: 'export',
            objetType: $ressource,
            objetId: $filialeId,
            avant: null,
            apres: ['filtres' => $filtres, 'nombre_lignes' => $nombreLignes, 'format' => $format],
            ip: $ip,
        );
    }

    /**
     * ADR-L4-07 (regle recopiee mot pour mot par ADR-L7-04) — LE NOM DE
     * FICHIER EST RECONSTRUIT COTE SERVEUR, jamais a partir d'une entree
     * client : <ressource>-<code_filiale_ou_groupe>-<AAAAMMJJ>.<extension>.
     * $extension AJOUTE le 2026-10-05 (defaut 'xlsx' inchange) pour
     * Modules\Pilotage\Services\SynthesePdf, seul appelant a passer 'pdf'.
     */
    public function nomFichier(string $ressource, string $codeFilialeOuGroupe, Carbon $jourDeReference, string $extension = 'xlsx'): string
    {
        return sprintf('%s-%s-%s.%s', $ressource, $codeFilialeOuGroupe, $jourDeReference->format('Ymd'), $extension);
    }
}
