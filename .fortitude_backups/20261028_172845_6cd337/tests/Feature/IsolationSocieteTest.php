<?php
declare(strict_types=1);
use App\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
it('isole les clients des societes par scope', function(): void {
    $a=DB::table('societes')->insertGetId(['code'=>'TSTA','nom'=>'Société A']);
    $b=DB::table('societes')->insertGetId(['code'=>'TSTB','nom'=>'Société B']);
    $uid=DB::table('users')->insertGetId([
        'nom'=>'Test','email'=>'isolation@example.test','password_hash'=>bcrypt('not-used'),
        'acces_groupe'=>'aucun'
    ]);
    DB::table('user_societes')->insert(['user_id'=>$uid,'societe_id'=>$a,'role'=>'lecteur']);
    DB::table('clients')->insert([
        ['societe_id'=>$a,'code'=>'A1','nom'=>'Client A'],
        ['societe_id'=>$b,'code'=>'B1','nom'=>'Client B']
    ]);
    $this->actingAs(User::findOrFail($uid))->withSession(['societe_active_id'=>$a]);
    expect(Client::count())->toBe(1);
    expect(Client::firstOrFail()->nom)->toBe('Client A');
});
