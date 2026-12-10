<?php
declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

final class JournalSecurite
{
    /** Ne jamais transmettre de mots de passe, codes TOTP ou secrets en métadonnées. */
    public static function consigner(User $user, string $type, string $issue): void
    {
        try {
            DB::table('security_events')->insert([
                'user_id' => $user->id,
                'societe_id' => null,
                'event_type' => $type,
                'outcome' => $issue,
                'ip_fingerprint' => null,
                'metadata' => null,
                'happened_at' => now(),
            ]);
        } catch (Throwable $erreur) {
            Log::error('Journal de sécurité indisponible', ['type' => $type]);
            // Les opérations critiques d'authentification échouent de manière fermée.
            throw $erreur;
        }
    }
}
