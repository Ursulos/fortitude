<?php
declare(strict_types=1);

namespace App\Actions;

use App\Support\SocieteActive;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

final class JournaliserPiece
{
    /** @param array<string, mixed> $attributs */
    public function creation(string $table, int $id, array $attributs): void
    {
        $user = Auth::user();
        abort_if($user === null, 403);
        DB::table('audit_log')->insert([
            'societe_id' => SocieteActive::id($user),
            'user_id' => $user->id,
            'table_name' => $table,
            'row_id' => $id,
            'action' => 'create',
            'avant' => null,
            'apres' => json_encode($attributs, JSON_THROW_ON_ERROR),
        ]);
    }
}
