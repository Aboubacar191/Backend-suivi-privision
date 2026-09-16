<?php

namespace Modules\Core\Enums;

/**
 * ARCHI-L1-ADDENDUM § standards.nature_de_cloisonnement_d_un_modele,
 * ADR-L1-11 point (1).
 *
 * Tout modele portant le trait Modules\Core\Models\Concerns\AppartientAFiliale
 * DECLARE sa nature dans SA PROPRE classe : le Global Scope
 * Modules\Core\Models\Scopes\FiltragePerimetreFiliale lit cette declaration
 * pour choisir l'ensemble de filiales a appliquer.
 *
 * - Structure  : filialesAutorisees() — perimetre de structure et de
 *   contexte (equipe, referentiels de parametrage...).
 * - Commerciale : perimetreCommercial() — contenu commercial (tiers, piste,
 *   activite, devis... a partir de L2). C'est la valeur PAR DEFAUT du trait
 *   (l'ensemble le plus etroit) : un modele qui oublie de se declarer
 *   echoue en se fermant, jamais en s'ouvrant.
 */
enum NatureCloisonnement
{
    case Structure;
    case Commerciale;
}
