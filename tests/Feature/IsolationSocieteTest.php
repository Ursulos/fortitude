<?php
declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Client;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class IsolationSocieteTest extends TestCase
{
    use RefreshDatabase;

    public function test_le_scope_client_isole_deux_societes(): void
    {
        $a = DB::table('societes')->insertGetId(['code' => 'SCOPEA', 'nom' => 'Société A']);
        $b = DB::table('societes')->insertGetId(['code' => 'SCOPEB', 'nom' => 'Société B']);
        $uid = DB::table('users')->insertGetId([
            'nom' => 'Test', 'email' => 'scope@example.test',
            'password_hash' => password_hash('TestLongPassword999!', PASSWORD_ARGON2ID),
        ]);
        DB::table('user_societes')->insert(['user_id' => $uid, 'societe_id' => $a, 'role' => 'lecteur']);
        DB::table('clients')->insert([
            ['societe_id' => $a, 'code' => 'A1', 'nom' => 'Client A'],
            ['societe_id' => $b, 'code' => 'B1', 'nom' => 'Client B'],
        ]);
        $this->actingAs(User::findOrFail($uid))->withSession(['societe_active_id' => $a]);
        $this->assertSame(1, Client::query()->count());
        $this->assertSame('Client A', Client::query()->firstOrFail()->nom);
    }
}
