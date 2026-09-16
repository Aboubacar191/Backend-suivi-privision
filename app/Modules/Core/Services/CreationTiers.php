<?php

namespace Modules\Core\Services;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Modules\Core\Exceptions\ConflitDonnees;
use Modules\Core\Models\Tiers;
use Modules\Core\Models\Utilisateur;

/**
 * ARCHI-L2 § ADR-L2-03 — operation metier « creer un tiers » : orchestre
 * Core\Services\DetectionDoublonTiers (RG-21) puis l'ecriture. Non listee
 * nommement dans les services_imposes d'ARCHI-L2 (qui liste DetectionDoublonTiers
 * comme rendant des candidats « sans decider ») : ce service est le point
 * unique qui DECIDE, pour que cette decision ne finisse pas dans un
 * controleur (regle 2 de CLAUDE.md — la logique metier vit dans les
 * Services).
 *
 * NORMALISATION A L'ECRITURE (ADR-L2-03 point 1) : trim + reduction des
 * espaces multiples, AVANT persistance, pour que l'index
 * lower(raison_sociale) reste utilisable.
 *
 * L'INDEX RESTE LE FILET DE DERNIER RECOURS (ADR-L2-03 point 4) : la
 * verification prealable peut passer pour deux creations concurrentes du
 * meme nom (aucun verrou n'est pose) ; l'INSERT du second echoue alors sur
 * l'index unique partiel, et CE SERVICE traduit la violation en 409
 * 'doublon_nom_identique' — jamais un 500.
 */
class CreationTiers
{
    private const CONTRAINTE_NOM_UNIQUE = 'uq_tiers_raison_sociale_active';

    public function __construct(private readonly DetectionDoublonTiers $detection) {}

    /**
     * @param  array<string, mixed>  $donnees  attributs fillable de Tiers, SANS filiale_id/created_by/updated_by
     */
    public function creer(array $donnees, int $filialeId, bool $confirmerDoublon, Utilisateur $auteur): Tiers
    {
        $raisonSociale = DetectionDoublonTiers::normaliser((string) $donnees['raison_sociale']);
        $rccm = $donnees['rccm'] ?? null;

        return DB::transaction(function () use ($donnees, $raisonSociale, $rccm, $filialeId, $confirmerDoublon, $auteur): Tiers {
            $this->detection->verifierAvantCreation($filialeId, $raisonSociale, $rccm, $confirmerDoublon);

            try {
                return Tiers::query()->create([
                    ...$donnees,
                    'raison_sociale' => $raisonSociale,
                    'filiale_id' => $filialeId,
                    'created_by' => $auteur->getKey(),
                    'updated_by' => $auteur->getKey(),
                ]);
            } catch (QueryException $exception) {
                if ($this->estViolationIndexNomIdentique($exception)) {
                    throw new ConflitDonnees(
                        'doublon_nom_identique',
                        "Un tiers actif porte deja le nom « {$raisonSociale} » dans cette filiale."
                    );
                }

                throw $exception;
            }
        });
    }

    /**
     * ADR-L2-03 point (4), test_de_concurrence_doublon — traduction de la
     * violation SQL 23505 sur l'index unique partiel du nom. Public et pur
     * (aucun etat) pour rester testable independamment d'une vraie course
     * entre deux connexions.
     */
    public function estViolationIndexNomIdentique(QueryException $exception): bool
    {
        // getCode() rend le SQLSTATE PostgreSQL, mais son TYPE varie selon
        // que l'exception vient reellement du pilote PDO (string) ou d'une
        // construction manuelle (int, comme dans le test unitaire de cette
        // methode) : comparaison en chaine dans les deux cas.
        return (string) $exception->getCode() === '23505'
            && str_contains($exception->getMessage(), self::CONTRAINTE_NOM_UNIQUE);
    }
}
