<?php

namespace Modules\Suivi\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * API-L4 POST /suivi/devis/{id}/pdf — « AUCUN CORPS DE REQUETE ». En
 * particulier, AUCUN NOM DE FICHIER, AUCUN CHEMIN ET AUCUN GABARIT NE SONT
 * ACCEPTES EN ENTREE : le nom est un uuid genere par le serveur
 * (Modules\Suivi\Services\StockagePdfDevis) et le gabarit est celui de la
 * filiale (suivi.modele_devis) — c'est ce qui rend une traversee de
 * repertoire sans objet (ET-09). Tout champ envoye est refuse en 422 de
 * FORME, SANS code metier.
 *
 * Meme patron que Modules\Suivi\Http\Requests\VersionDevisRequest : aucun
 * nom de champ n'est connu a l'avance, donc chaque cle presente dans le
 * corps recu est rejetee plutot que de lister des regles 'prohibited' au
 * hasard.
 */
class PdfDevisRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_keys($this->all()) as $champ) {
                $validator->errors()->add((string) $champ, "Cette operation n'accepte aucun corps de requete.");
            }
        });
    }
}
