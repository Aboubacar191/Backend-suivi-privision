<?php

namespace Modules\Core\Services;

use Illuminate\Support\Carbon;
use Modules\Core\Models\JournalAudit as JournalAuditModele;
use Modules\Core\Models\ModuleFiliale;
use Modules\Core\Models\Utilisateur;

/**
 * Mission dev-backend (ecrans admin_groupe /filiales-groupe et
 * /utilisateurs, 15/10/2026, decision utilisateur explicite documentee
 * docs/decisions.md) — agregats d'administration GROUPE qu'aucun service
 * existant ne portait : repartition des roles et etat des modules PAR
 * FILIALE (statistiques_administration de Filiale, reutilisee par
 * FilialeController::index()), et trois indicateurs TRANSVERSES AU GROUPE
 * (connexions/echecs de connexion des 30 derniers jours, comptes
 * actuellement verrouilles, pourcentage de double authentification parmi
 * les roles sensibles) qu'aucune donnee deja chargee cote client ne peut
 * reconstituer — core_journal_audit n'est pas borne a une page exploitable
 * depuis le client pour un COMPTAGE sur 30 jours, le verrouillage Redis
 * n'est lisible que cote serveur (Authentification::estVerrouille()), et
 * UtilisateurResource force deux_facteurs a false pour CHAQUE compte (EF-1.6
 * reporte, reserve R-02) — un pourcentage honnete ne peut donc venir que
 * d'une lecture directe de core_utilisateur.deux_facteurs ici, jamais d'une
 * agregation cote client des lignes deja servies.
 *
 * POINT SIGNALE, NON RESOLU ICI (a arbitrer par le tech-lead/MOA) :
 * UtilisateurResource expose TOUJOURS deux_facteurs=false par compte (EF-1.6
 * reporte), alors que ce service lit la VRAIE colonne pour calculer un
 * pourcentage agrege qui peut donc sortir non nul si des comptes de
 * demonstration la portent a true — une incoherence visible entre « aucun
 * compte individuel ne l'affiche jamais active » et « le bandeau annonce un
 * pourcentage non nul ». AUCUNE des deux sorties n'est modifiee par cette
 * mission (perimetre strictement additif) : la contradiction est assumee et
 * remontee, pas resolue silencieusement dans un sens ou dans l'autre.
 *
 * PERIMETRE DELIBEREMENT ETROIT : tout le reste demande par la mission
 * (filiales actives/total, equipes total, utilisateurs actifs total,
 * comptes groupe, filiales inactives, comptes actifs/total de
 * /utilisateurs) est DEJA DERIVABLE cote client depuis GET /filiales + GET
 * /equipes + GET /utilisateurs (verifie dans FilialesAdministrationComponent
 * et UtilisateursListeComponent, deja cables ainsi) — AUCUN champ redondant
 * n'est ajoute ici pour ces grandeurs.
 *
 * NOMBRE DE REQUETES BORNE, JAMAIS PROPORTIONNEL AU NOMBRE DE FILIALES NI AU
 * NOMBRE D'UTILISATEURS (ET-P03) : statistiquesParFiliale() execute CINQ
 * requetes groupees au total (trois comptages de roles, un comptage de
 * modules, un MAX(derniere_connexion_at)), QUEL QUE SOIT LE NOMBRE DE
 * FILIALES DE LA PAGE COURANTE, jamais une requete par filiale. Les deux
 * bandeaux groupe executent chacun un nombre fixe de requetes SQL ; SEUL le
 * controle de verrouillage fait un appel Redis par compte actif
 * (estVerrouille()), ce qui reste acceptable au sens d'ET-P03 (qui plafonne
 * les requetes SQL, pas les appels Redis bornes au nombre d'utilisateurs).
 */
final class IndicateursAdministration
{
    /** @var list<string> */
    private const ROLES_SENSIBLES = ['admin_groupe', 'dirigeant_groupe', 'dg_filiale', 'responsable_commercial'];

    private const FENETRE_CONNEXIONS_JOURS = 30;

    public function __construct(private readonly Authentification $authentification) {}

    /**
     * Decore FilialeController::index() — @see Modules\Core\Models\Filiale::
     * $statistiquesAdministration.
     *
     * @param  list<int>  $filialeIds
     * @return array<int, array{commerciaux: int, repartition_roles: array{dg: int, responsable: int, commercial: int}, modules: array{crm: bool, pilocom: bool}, derniere_connexion_at: ?string}>
     */
    public function statistiquesParFiliale(array $filialeIds): array
    {
        if ($filialeIds === []) {
            return [];
        }

        $repartitionRoles = $this->repartitionRolesParFiliale($filialeIds);
        $modules = $this->modulesParFiliale($filialeIds);
        $dernieresConnexions = $this->derniereConnexionParFiliale($filialeIds);

        $resultat = [];

        foreach ($filialeIds as $filialeId) {
            $repartition = $repartitionRoles[$filialeId] ?? ['dg' => 0, 'responsable' => 0, 'commercial' => 0];

            $resultat[$filialeId] = [
                'commerciaux' => $repartition['commercial'],
                'repartition_roles' => $repartition,
                'modules' => $modules[$filialeId] ?? ['crm' => false, 'pilocom' => false],
                'derniere_connexion_at' => $dernieresConnexions[$filialeId] ?? null,
            ];
        }

        return $resultat;
    }

    /**
     * GET /filiales/indicateurs-groupe — connexions/echecs des 30 derniers
     * jours sur TOUT LE GROUPE (core_journal_audit, transverse, sans
     * filiale_id — la restriction admin_groupe seul est portee par
     * FilialePolicy::voirIndicateursGroupe(), pas par un filtre ici) et
     * comptes actuellement verrouilles.
     *
     * @return array{connexions_30_jours: int, echecs_connexion_30_jours: int, comptes_verrouilles: int}
     */
    public function bandeauGroupe(): array
    {
        $depuis = Carbon::now()->subDays(self::FENETRE_CONNEXIONS_JOURS);

        return [
            'connexions_30_jours' => (int) JournalAuditModele::query()
                ->where('action', 'connexion')
                ->where('date', '>=', $depuis)
                ->count(),
            'echecs_connexion_30_jours' => (int) JournalAuditModele::query()
                ->where('action', 'echec_connexion')
                ->where('date', '>=', $depuis)
                ->count(),
            'comptes_verrouilles' => $this->comptesVerrouilles(),
        ];
    }

    /**
     * GET /utilisateurs/indicateurs-groupe.
     *
     * @return array{deux_facteurs: array{valeur: string|null, numerateur: int, denominateur: int}, commerciaux_sans_deux_facteurs: int, comptes_verrouilles: int}
     */
    public function bandeauUtilisateurs(): array
    {
        return [
            'deux_facteurs' => $this->deuxFacteursRolesSensibles(),
            'commerciaux_sans_deux_facteurs' => $this->commerciauxSansDeuxFacteurs(),
            'comptes_verrouilles' => $this->comptesVerrouilles(),
        ];
    }

    /**
     * MEME DEFINITION QUE LigneConsolidationSuivi.commerciaux
     * (Modules\Suivi\Services\TableauDeBord::comptesCommerciauxParFiliale()) :
     * TOUS les comptes porteurs du role, actifs ou non, AUCUN filtre actif
     * ici — reproduite a l'identique pour 'commercial', ETENDUE a
     * 'dg_filiale' et 'responsable_commercial' sans changer la definition.
     * TROIS requetes groupees (une par role), jamais une requete par
     * filiale — meme discipline que dgParFiliale()/commerciauxParFiliale()
     * dans Modules\Suivi\Services\TableauDeBord (plusieurs requetes dediees
     * plutot qu'une jointure fragile sur le nom des tables spatie).
     *
     * @param  list<int>  $filialeIds
     * @return array<int, array{dg: int, responsable: int, commercial: int}>
     */
    private function repartitionRolesParFiliale(array $filialeIds): array
    {
        $parFiliale = [];

        foreach ($filialeIds as $filialeId) {
            $parFiliale[$filialeId] = ['dg' => 0, 'responsable' => 0, 'commercial' => 0];
        }

        /** @var array<string, string> $cleParRole */
        $cleParRole = ['dg_filiale' => 'dg', 'responsable_commercial' => 'responsable', 'commercial' => 'commercial'];

        foreach ($cleParRole as $role => $cle) {
            $lignes = Utilisateur::query()
                ->whereIn('core_utilisateur.filiale_id', $filialeIds)
                ->whereHas('roles', fn ($requete) => $requete->where('name', $role))
                ->selectRaw('core_utilisateur.filiale_id, count(*) as nombre')
                ->groupBy('core_utilisateur.filiale_id')
                ->toBase()
                ->get();

            foreach ($lignes as $ligne) {
                $parFiliale[(int) $ligne->filiale_id][$cle] = (int) $ligne->nombre;
            }
        }

        return $parFiliale;
    }

    /**
     * 'crm' <=> core_module_filiale.module = 'suivi' (CRM Groupe, CLAUDE.md
     * table des modules) ; 'pilocom' <=> module = 'pilotage'. Ligne absente =
     * inactif (RGL1-02, meme convention que ServiceModuleFiliale::etat()).
     * UNE SEULE requete, jamais une requete par filiale.
     *
     * @param  list<int>  $filialeIds
     * @return array<int, array{crm: bool, pilocom: bool}>
     */
    private function modulesParFiliale(array $filialeIds): array
    {
        $parFiliale = [];

        foreach ($filialeIds as $filialeId) {
            $parFiliale[$filialeId] = ['crm' => false, 'pilocom' => false];
        }

        $lignes = ModuleFiliale::query()
            ->whereIn('filiale_id', $filialeIds)
            ->get(['filiale_id', 'module', 'actif']);

        foreach ($lignes as $ligne) {
            $filialeId = (int) $ligne->filiale_id;

            if ($ligne->module === 'suivi') {
                $parFiliale[$filialeId]['crm'] = (bool) $ligne->actif;
            } elseif ($ligne->module === 'pilotage') {
                $parFiliale[$filialeId]['pilocom'] = (bool) $ligne->actif;
            }
        }

        return $parFiliale;
    }

    /**
     * MAX(derniere_connexion_at) PAR FILIALE, UNE SEULE requete groupee —
     * jamais une requete par filiale ni par utilisateur.
     *
     * @param  list<int>  $filialeIds
     * @return array<int, ?string>
     */
    private function derniereConnexionParFiliale(array $filialeIds): array
    {
        $lignes = Utilisateur::query()
            ->whereIn('filiale_id', $filialeIds)
            ->selectRaw('filiale_id, MAX(derniere_connexion_at) as derniere')
            ->groupBy('filiale_id')
            ->toBase()
            ->get();

        $parFiliale = [];

        foreach ($lignes as $ligne) {
            $parFiliale[(int) $ligne->filiale_id] = $ligne->derniere !== null
                ? Carbon::parse($ligne->derniere)->toJSON()
                : null;
        }

        return $parFiliale;
    }

    /**
     * « Comptes actuellement verrouilles » — parcourt les comptes ACTIFS
     * (un compte desactive ne peut de toute facon plus se connecter, le
     * verrouillage n'a pas de sens pour lui) et interroge
     * Authentification::estVerrouille() pour chacun : UNE SEULE requete SQL
     * (la liste des e-mails), puis des appels Redis BORNES AU NOMBRE DE
     * COMPTES ACTIFS — jamais une requete SQL par compte (ET-P03 porte sur
     * le SQL, pas sur Redis).
     */
    private function comptesVerrouilles(): int
    {
        return Utilisateur::query()
            ->where('actif', true)
            ->pluck('email')
            ->filter(fn (string $email): bool => $this->authentification->estVerrouille($email))
            ->count();
    }

    /**
     * « Roles sensibles » = tout role AUTRE QUE commercial (DECISION,
     * AUCUNE RG NE LA NOMME, docs/decisions.md 15/10/2026, coherente avec le
     * texte de la capture de reference : « 100 % des roles sensibles »,
     * « facultative pour ce role [commercial], obligatoire pour dirigeants
     * et administrateurs ») : admin_groupe, dirigeant_groupe, dg_filiale,
     * responsable_commercial. Un compte qui cumule un role sensible ET
     * commercial compte comme SENSIBLE (whereHas suffit, aucune exclusion
     * necessaire sur cette branche). UNE SEULE requete groupee (agregation
     * conditionnelle FILTER, PostgreSQL), jamais une boucle PHP sur chaque
     * compte.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function deuxFacteursRolesSensibles(): array
    {
        $ligne = Utilisateur::query()
            ->where('actif', true)
            ->whereHas('roles', fn ($requete) => $requete->whereIn('name', self::ROLES_SENSIBLES))
            ->selectRaw('COALESCE(SUM(CASE WHEN deux_facteurs THEN 1 ELSE 0 END), 0) as avec_deux_facteurs, count(*) as total')
            ->toBase()
            ->first();

        return $this->indicateurTaux((int) ($ligne->avec_deux_facteurs ?? 0), (int) ($ligne->total ?? 0));
    }

    /**
     * Commerciaux SANS double authentification : role commercial, actif,
     * deux_facteurs = false, ET NE PORTANT AUCUN role sensible (partition
     * stricte et complementaire de deuxFacteursRolesSensibles() ci-dessus —
     * un compte qui cumule commercial et un role sensible est deja compte
     * dans l'autre agregat, jamais dans les deux).
     */
    private function commerciauxSansDeuxFacteurs(): int
    {
        return Utilisateur::query()
            ->where('actif', true)
            ->where('deux_facteurs', false)
            ->whereHas('roles', fn ($requete) => $requete->where('name', 'commercial'))
            ->whereDoesntHave('roles', fn ($requete) => $requete->whereIn('name', self::ROLES_SENSIBLES))
            ->count();
    }

    /**
     * MEME FORMULE QUE Modules\Core\Services\IndicateursCommerciaux::
     * indicateurTaux() (dupliquee ici a l'identique, meme convention que
     * Modules\Suivi\Services\TableauDeBord et
     * Modules\Pilotage\Http\Resources\SuiviPeriodeResource, qui portent
     * elles aussi leur propre copie privee plutot qu'un trait partage
     * inexistant dans ce code) — ARITHMETIQUE ENTIERE, AUCUN FLOTTANT.
     *
     * @return array{valeur: string|null, numerateur: int, denominateur: int}
     */
    private function indicateurTaux(int $numerateur, int $denominateur): array
    {
        if ($denominateur === 0) {
            return ['valeur' => null, 'numerateur' => 0, 'denominateur' => 0];
        }

        $dixMillemes = intdiv(2 * $numerateur * 10000 + $denominateur, 2 * $denominateur);

        return [
            'valeur' => sprintf('%d.%04d', intdiv($dixMillemes, 10000), $dixMillemes % 10000),
            'numerateur' => $numerateur,
            'denominateur' => $denominateur,
        ];
    }
}
