<?php

namespace Modules\Core\Services;

use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L7-ADDENDUM, ADR-L7-11 decision (4), standards.perimetre_de_
 * consolidation — SEUL endroit du projet ou l'intersection « supervision x
 * module actif » est ecrite. Consomme par Modules\Suivi\Services\
 * TableauDeBord ET par Modules\Pilotage\Services\TableauDeBord : calculable
 * a partir de core seul, donc UN exemplaire dans core, jamais deux copies
 * destinees a diverger (ARB-L7-10, ADR-L1-12, BUG-L4-07, BUG-L4-11,
 * BUG-L6-02).
 *
 * perimetre_effectif(utilisateur, module) = perimetreDeSupervision()
 * INTERSECTE filialesActives(perimetreDeSupervision(), module).
 * L'intersection avec ?filiale_id, elle, N'EST PAS FAITE ICI : elle
 * appartient a l'appelant (le service de consolidation), qui la connait
 * seul (parametre de requete, pas de ce service).
 *
 * TROIS INTERDITS, RAPPELES CAR ILS SONT LE COEUR DE LA DECISION :
 *   (1) filialesAutorisees() N'EST JAMAIS LUE ICI — elle vaudrait TOUTES
 *       les filiales du groupe pour un compte cumulant admin_groupe, et la
 *       relire rejouerait ADR-L1-11 (total=7 au lieu de 2) sur l'ecran d'un
 *       directeur general ;
 *   (2) perimetreCommercial() N'EST PAS LUE NON PLUS : elle verse EN PLUS
 *       la filiale propre d'un compte cumulant dg_filiale et
 *       dirigeant_groupe, qui peut se trouver HORS du perimetre de
 *       supervision ;
 *   (3) CE SERVICE EST APPELE APRES la chaine de middlewares (jamais depuis
 *       Modules\Core\Http\Middleware\ModuleActifSurLePerimetre, qui ne
 *       transmet rien) : il relit perimetreDeSupervision() et herite ainsi
 *       automatiquement de tout retrecissement fait par ContexteFiliale
 *       regle 5 (X-Filiale-Id dans le perimetre).
 *
 * CTRL-L7-C = 0 : cette classe ne cite filialesAutorisees() que dans ce
 * commentaire, jamais dans du code executable.
 */
final class PerimetreDeConsolidation
{
    public function __construct(private readonly ActivationModule $activationModule) {}

    /**
     * @return list<int>
     */
    public function resoudre(Utilisateur $utilisateur, string $module): array
    {
        $perimetreDeSupervision = $utilisateur->perimetreDeSupervision();

        if ($perimetreDeSupervision === []) {
            return [];
        }

        return $this->activationModule->filialesActives($perimetreDeSupervision, $module);
    }
}
