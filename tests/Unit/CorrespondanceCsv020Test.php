<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Services\CorrespondanceCsv020;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class CorrespondanceCsv020Test extends TestCase
{
    private array $fichiers = [];

    protected function tearDown(): void
    {
        foreach ($this->fichiers as $fichier) {
            @unlink($fichier);
        }
        parent::tearDown();
    }

    private function fichier(string $contenu): string
    {
        $chemin = tempnam(sys_get_temp_dir(), 'f020_');
        file_put_contents($chemin, $contenu);
        $this->fichiers[] = $chemin;
        return $chemin;
    }

    public function test_quatre_types_reconnus(): void
    {
        self::assertSame(['clients','factures','encaissements','avoirs'], array_keys(CorrespondanceCsv020::schemas()));
    }

    public function test_entetes_avec_bom_et_point_virgule(): void
    {
        $csv = new CorrespondanceCsv020();
        self::assertSame(['Code externe', 'Nom client'], $csv->lireEntetes($this->fichier("\xEF\xBB\xBFCode externe;Nom client\n001;Exemple\n")));
    }

    public function test_csv_virgule_reconnu(): void
    {
        $csv = new CorrespondanceCsv020();
        self::assertSame(['Code externe', 'Nom client'], $csv->lireEntetes($this->fichier("Code externe,Nom client\n001,Exemple\n")));
    }

    public function test_colonnes_dupliquees_refusees(): void
    {
        $csv = new CorrespondanceCsv020();
        $this->expectException(ValidationException::class);
        $csv->lireEntetes($this->fichier("Nom;nom\nA;B\n"));
    }

    public function test_fichier_vide_refuse(): void
    {
        $csv = new CorrespondanceCsv020();
        $this->expectException(ValidationException::class);
        $csv->lireEntetes($this->fichier(''));
    }

    public function test_mapping_clients_reordonne_sans_modifier_valeurs(): void
    {
        $csv = new CorrespondanceCsv020();
        $source = $this->fichier("Nom;Code;Agence;Actif\nSociété test;CL01;TANA;1\n");
        $dest = $this->fichier('');
        $nombre = $csv->preparer($source, $dest, 'clients', [
            'code' => 'Code','nom' => 'Nom','agence_code' => 'Agence','actif' => 'Actif',
        ]);
        self::assertSame(1, $nombre);
        $contenu = (string) file_get_contents($dest);
        self::assertStringStartsWith('code;nom;agence_code;telephone;email;observations;actif', $contenu);
        self::assertStringContainsString('CL01;"Société test";TANA;;;;1', $contenu);
    }

    public function test_champ_obligatoire_non_mappe_est_refuse(): void
    {
        $csv = new CorrespondanceCsv020();
        $this->expectException(ValidationException::class);
        $csv->preparer($this->fichier("Code;Nom\nC;N\n"), $this->fichier(''), 'clients', ['code'=>'Code','nom'=>'Nom']);
    }

    public function test_une_colonne_source_ne_peut_servir_deux_fois(): void
    {
        $csv = new CorrespondanceCsv020();
        $this->expectException(ValidationException::class);
        $csv->preparer($this->fichier("Code;Nom;Actif\nC;N;1\n"), $this->fichier(''), 'clients', ['code'=>'Code','nom'=>'Code','actif'=>'Actif']);
    }

    public function test_fichier_sans_donnees_est_refuse(): void
    {
        $csv = new CorrespondanceCsv020();
        $this->expectException(ValidationException::class);
        $csv->preparer($this->fichier("Code;Nom;Actif\n"), $this->fichier(''), 'clients', ['code'=>'Code','nom'=>'Nom','actif'=>'Actif']);
    }

    public function test_entetes_factures_proviennent_de_importeur_v2(): void
    {
        self::assertContains('montant_ht', CorrespondanceCsv020::colonnes('factures'));
        self::assertContains('origine', CorrespondanceCsv020::colonnes('factures'));
    }
}
