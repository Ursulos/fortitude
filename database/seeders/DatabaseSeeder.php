<?php
declare(strict_types=1);
namespace Database\Seeders;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
final class DatabaseSeeder extends Seeder {
    public function run(): void {
        $societe=DB::table('societes')->updateOrInsert(['code'=>'AEGIS24'],[
            'nom'=>'Aegis Alarm 24','couleur'=>'#286A65','devise'=>'MGA','tva_taux'=>'0.2000',
            'delai_client_jours'=>30,'delai_fournisseur_jours'=>30,'alerte_fournisseur_jours'=>7,'actif'=>1
        ]);
        $sid=(int)DB::table('societes')->where('code','AEGIS24')->value('id');
        $email=(string)env('DEMO_ADMIN_EMAIL','admin@example.test');
        $password=(string)env('DEMO_ADMIN_PASSWORD','');
        if ($password==='') {
            $this->command?->warn('DEMO_ADMIN_PASSWORD absent : aucun compte administrateur créé.');
            return;
        }
        DB::table('users')->updateOrInsert(['email'=>$email],[
            'nom'=>'Administrateur de démonstration','password_hash'=>Hash::make($password),
            'acces_groupe'=>'aucun','actif'=>1
        ]);
        $uid=(int)DB::table('users')->where('email',$email)->value('id');
        DB::table('user_societes')->updateOrInsert(['user_id'=>$uid,'societe_id'=>$sid,'role'=>'direction'],[]);
        foreach ([['C-001','Entreprise Exemple Alpha'],['C-002','Entreprise Exemple Beta']] as [$code,$nom]) {
            DB::table('clients')->updateOrInsert(['societe_id'=>$sid,'code'=>$code],['nom'=>$nom,'actif'=>1]);
        }
    }
}
