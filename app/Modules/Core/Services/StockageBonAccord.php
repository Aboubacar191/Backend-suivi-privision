<?php

namespace Modules\Core\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Core\Models\Devis;
use RuntimeException;

/**
 * Amendement MOA du 17/09/2026 (docs/decisions.md, derniere ligne) —
 * API-L2.json /devis/{id}/reponse, schema ReponseDevisAvecBonAccord. ET-09.
 *
 * Stocke le « bon pour accord » signe HORS WEBROOT, sur le disque prive
 * 'local' (config/filesystems.php : root = storage_path('app/private'),
 * jamais servi statiquement par le serveur web). Trois garanties, toutes
 * mecaniques, aucune n'est une simple convention :
 *
 * 1. LE TYPE SE DETERMINE SUR LE CONTENU REELLEMENT DEVINE, jamais sur le
 *    Content-Type declare par la partie ni sur l'extension du nom envoye :
 *    les deux sont des donnees d'entree et se falsifient. Modules\Core\Http
 *    \Requests\ReponseDevisRequest applique deja la regle Laravel
 *    'mimetypes' (finfo, lit le fichier) EN AMONT ; cette classe ne fait pas
 *    a nouveau confiance a $fichier->getClientMimeType() ni a l'extension
 *    du nom client pour choisir l'extension d'ECRITURE : elle interroge
 *    $fichier->getMimeType() (contenu reel, meme mecanisme) une seconde
 *    fois, en defense en profondeur si cette classe est un jour appelee
 *    hors du chemin HTTP valide.
 *
 * 2. LE NOM DE FICHIER DU CLIENT N'EST JAMAIS UTILISE SUR LE DISQUE :
 *    getClientOriginalName() n'est lu NULLE PART dans cette classe. Le nom
 *    ecrit est un UUID genere cote serveur, sans rapport avec l'entree —
 *    une traversee de repertoire ('../') n'a donc aucune prise, puisque la
 *    valeur qui la porterait n'est jamais consultee.
 *
 * 3. Arborescence par filiale puis par devis : bon-accord/{filiale_id}/
 *    {devis_id}/{uuid}.{extension}. Le chemin RELATIF retourne est ecrit
 *    dans core.devis.bon_accord_path et ne sort JAMAIS de l'API (voir
 *    Modules\Core\Http\Resources\DevisResource).
 */
class StockageBonAccord
{
    private const DISQUE = 'local';

    /**
     * @var array<string, string>
     */
    private const EXTENSIONS_ADMISES = [
        'application/pdf' => 'pdf',
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /**
     * Ecrit le fichier sur le disque prive et rend le chemin RELATIF a
     * persister dans core.devis.bon_accord_path. N'ecrit rien tant que
     * l'appelant (Modules\Core\Services\ReponseDevis) n'a pas deja valide
     * la transition emis -> accepte : cette classe ne verifie ni ne connait
     * cette regle, elle ne fait qu'ecrire quand on le lui demande.
     */
    public function stocker(UploadedFile $fichier, Devis $devis): string
    {
        $extension = self::EXTENSIONS_ADMISES[$fichier->getMimeType()] ?? null;

        if ($extension === null) {
            // Defense en profondeur : n'est jamais atteint en usage HTTP
            // normal, la regle 'mimetypes' de ReponseDevisRequest ayant deja
            // arrete tout type hors liste avant service.
            throw new RuntimeException('Type de fichier non admis pour le bon pour accord.');
        }

        $repertoire = sprintf('bon-accord/%d/%d', $devis->filiale_id, $devis->getKey());
        $nom = Str::uuid()->toString().'.'.$extension;

        $chemin = $fichier->storeAs($repertoire, $nom, self::DISQUE);

        if ($chemin === false) {
            throw new RuntimeException('Ecriture du bon pour accord impossible.');
        }

        return $chemin;
    }

    /**
     * Supprime un fichier ecrit par stocker(). Utilise par
     * Modules\Core\Services\ReponseDevis pour ne rien laisser derriere lui
     * si la transaction echoue apres l'ecriture (aucune ecriture disque
     * n'est couverte par le ROLLBACK de la base).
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
