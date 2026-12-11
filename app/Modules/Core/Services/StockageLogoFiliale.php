<?php

namespace Modules\Core\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Decision utilisateur directe du 22/10/2026 (docs/decisions.md) —
 * core_filiale.logo_path existait deja en base (ARCHI-L1, migration
 * 2026_09_15_000011_create_core_filiale_table) mais n'avait jamais ete relie
 * a une route : colonne dormante, meme situation que utilisateur.deux_facteurs
 * avant l'implementation 2FA. Ce service rend enfin ce mecanisme fonctionnel.
 *
 * REPRODUIT A L'IDENTIQUE LE PATRON DE Modules\Suivi\Services\
 * StockageLogoFiliale (lu avant d'ecrire cette classe), qui citait lui-meme
 * Modules\Core\Services\StockageBonAccord. DUPLICATION ASSUMEE, PAS UN
 * PARTAGE DE CODE ENTRE MODULES : cette classe vit dans Core (core_filiale
 * est un concept Core) parce que CLAUDE.md regle 1 interdit toute dependance
 * de core vers suivi — ce mecanisme doit fonctionner meme en installation
 * Pilocom seule, sans le module suivi. « Trois lignes similaires valent mieux
 * qu'une abstraction prematuree » : la classe soeur de Modules\Suivi n'est ni
 * etendue ni importee ici.
 *
 * DISTINCT de Modules\Suivi\Services\StockageLogoFiliale malgre le nom
 * identique et la MEME ARBORESCENCE DE DISQUE (logo-filiale/{filiale_id}/
 * {uuid}.{ext}, assumee a l'identique, consigne explicite de la mission) :
 * celle-ci stocke le logo DE LA FILIALE ELLE-MEME (core_filiale.logo_path,
 * affiche dans l'interface d'administration), l'autre stocke le logo utilise
 * pour l'en-tete d'un PDF de devis (suivi_modele_devis.logo_path). Deux
 * colonnes differentes, deux fichiers potentiellement differents, aucune
 * collision possible (nom de fichier UUID genere cote serveur).
 *
 * Trois memes garanties mecaniques que StockageBonAccord :
 *
 * 1. LE TYPE SE DETERMINE SUR LE CONTENU REELLEMENT DEVINE
 *    ($fichier->getMimeType(), finfo), jamais sur le Content-Type declare ni
 *    l'extension du nom client. SEULS 'image/png' ET 'image/jpeg' SONT
 *    ADMIS (c'est un logo, pas un bon pour accord : le PDF est refuse).
 *
 * 2. LE NOM DE FICHIER DU CLIENT N'EST JAMAIS UTILISE SUR LE DISQUE :
 *    getClientOriginalName() n'est lu nulle part ici. Le nom ecrit est un
 *    UUID genere cote serveur.
 *
 * 3. Arborescence logo-filiale/{filiale_id}/{uuid}.{extension}, disque
 *    prive 'local' — jamais servi statiquement, jamais expose en clair
 *    (voir Modules\Core\Http\Resources\FilialeResource, logo_url signee,
 *    meme regime que bon_accord_url/pdf_url).
 */
class StockageLogoFiliale
{
    private const DISQUE = 'local';

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS_ADMISES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
    ];

    public function stocker(UploadedFile $fichier, int $filialeId): string
    {
        $extension = self::EXTENSIONS_ADMISES[$fichier->getMimeType()] ?? null;

        if ($extension === null) {
            // Defense en profondeur : n'est jamais atteint en usage HTTP
            // normal, la regle 'mimetypes' de la FormRequest ayant deja
            // arrete tout type hors liste avant service.
            throw new RuntimeException('Type de fichier non admis pour le logo de la filiale.');
        }

        $repertoire = sprintf('logo-filiale/%d', $filialeId);
        $nom = Str::uuid()->toString().'.'.$extension;

        $chemin = $fichier->storeAs($repertoire, $nom, self::DISQUE);

        if ($chemin === false) {
            throw new RuntimeException('Ecriture du logo de la filiale impossible.');
        }

        return $chemin;
    }

    /**
     * Appelee par le controleur APRES confirmation de l'ecriture du
     * nouveau logo, jamais avant (le docblock du controleur en explique la
     * raison : ne pas perdre le logo existant si l'upload echoue).
     */
    public function supprimer(string $chemin): void
    {
        Storage::disk(self::DISQUE)->delete($chemin);
    }

    public function chemin(string $chemin): string
    {
        return Storage::disk(self::DISQUE)->path($chemin);
    }

    public function existe(string $chemin): bool
    {
        return Storage::disk(self::DISQUE)->exists($chemin);
    }

    public function nomDisque(): string
    {
        return self::DISQUE;
    }
}
