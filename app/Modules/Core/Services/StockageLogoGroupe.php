<?php

namespace Modules\Core\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Audit du 2026-12-07 (audit admin_groupe) — core_groupe.logo_path existait
 * deja en base (migration d'origine) mais n'avait jamais ete relie a une
 * route : colonne dormante, meme situation que core_filiale.logo_path avant
 * Modules\Core\Services\StockageLogoFiliale (REPRODUIT A L'IDENTIQUE ici,
 * lu avant d'ecrire cette classe). DUPLICATION ASSUMEE, PAS UN PARTAGE DE
 * CODE : « trois lignes similaires valent mieux qu'une abstraction
 * prematuree ».
 *
 * Memes trois garanties mecaniques que StockageLogoFiliale : type devine sur
 * le contenu reel (jamais le Content-Type declare ni l'extension du nom
 * client), nom de fichier UUID genere cote serveur, arborescence dediee
 * logo-groupe/{groupe_id}/{uuid}.{extension}, disque prive 'local'.
 */
class StockageLogoGroupe
{
    private const DISQUE = 'local';

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS_ADMISES = [
        'image/png' => 'png',
        'image/jpeg' => 'jpg',
    ];

    public function stocker(UploadedFile $fichier, int $groupeId): string
    {
        $extension = self::EXTENSIONS_ADMISES[$fichier->getMimeType()] ?? null;

        if ($extension === null) {
            // Defense en profondeur : n'est jamais atteint en usage HTTP
            // normal, la regle 'mimetypes' de la FormRequest ayant deja
            // arrete tout type hors liste avant service.
            throw new RuntimeException('Type de fichier non admis pour le logo du groupe.');
        }

        $repertoire = sprintf('logo-groupe/%d', $groupeId);
        $nom = Str::uuid()->toString().'.'.$extension;

        $chemin = $fichier->storeAs($repertoire, $nom, self::DISQUE);

        if ($chemin === false) {
            throw new RuntimeException('Ecriture du logo du groupe impossible.');
        }

        return $chemin;
    }

    /**
     * Appelee par le controleur APRES confirmation de l'ecriture du nouveau
     * logo, jamais avant.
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
