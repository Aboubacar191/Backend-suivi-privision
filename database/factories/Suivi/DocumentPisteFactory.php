<?php

namespace Database\Factories\Suivi;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;
use Modules\Core\Models\Filiale;
use Modules\Core\Models\Piste;
use Modules\Suivi\Models\DocumentPiste;

/**
 * @extends Factory<DocumentPiste>
 */
class DocumentPisteFactory extends Factory
{
    protected $model = DocumentPiste::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'filiale_id' => Filiale::factory(),
            'piste_id' => Piste::factory(),
            'nom_original' => 'cahier-des-charges.pdf',
            'chemin' => 'documents-piste/1/1/'.Str::uuid()->toString().'.pdf',
            'mime_type' => 'application/pdf',
            'taille_octets' => 12_345,
            'archive' => false,
            'created_by' => null,
            'updated_by' => null,
        ];
    }
}
