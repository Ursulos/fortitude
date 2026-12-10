<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\JournalSecurite;
use App\Support\TotpFortitude;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use RuntimeException;

final class MfaFortitude
{
    public function creerSecretSiAbsent(User $user): string
    {
        $existant = DB::table('user_mfa_credentials')->where('user_id', $user->id)->first();
        if ($existant !== null) {
            return Crypt::decryptString((string) $existant->totp_secret_ciphertext);
        }
        $secret = TotpFortitude::genererSecret();
        DB::table('user_mfa_credentials')->insertOrIgnore([
            'user_id' => $user->id,
            'totp_secret_ciphertext' => Crypt::encryptString($secret),
            'confirmed_at' => null,
            'last_accepted_counter' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $ligne = DB::table('user_mfa_credentials')->where('user_id', $user->id)->first();
        if ($ligne === null) {
            throw new RuntimeException('Initialisation MFA impossible.');
        }
        return Crypt::decryptString((string) $ligne->totp_secret_ciphertext);
    }

    /** @return array<int,string>|null Liste de codes à afficher une seule fois. */
    public function confirmerInscription(User $user, string $code): ?array
    {
        $codes = DB::transaction(function () use ($user, $code): ?array {
            $ligne = DB::table('user_mfa_credentials')->where('user_id', $user->id)->lockForUpdate()->first();
            if ($ligne === null || $ligne->confirmed_at !== null) {
                return null;
            }
            $secret = Crypt::decryptString((string) $ligne->totp_secret_ciphertext);
            $compteur = TotpFortitude::compteurValide($secret, $code, time(), null);
            if ($compteur === null) {
                return null;
            }
            $codes = [];
            for ($i = 0; $i < 8; $i++) {
                $raw = strtoupper(bin2hex(random_bytes(10)));
                $codes[] = implode('-', str_split($raw, 5));
            }
            DB::table('user_mfa_recovery_codes')->where('user_id', $user->id)->delete();
            foreach ($codes as $recuperation) {
                DB::table('user_mfa_recovery_codes')->insert([
                    'user_id' => $user->id,
                    'code_hash' => Hash::make(str_replace('-', '', $recuperation)),
                    'created_at' => now(),
                ]);
            }
            DB::table('user_mfa_credentials')->where('user_id', $user->id)->update([
                'confirmed_at' => now(), 'last_accepted_counter' => $compteur, 'updated_at' => now(),
            ]);
            return $codes;
        });
        JournalSecurite::consigner($user, 'mfa_setup', $codes === null ? 'refuse' : 'succes');
        return $codes;
    }

    public function verifierCode(User $user, string $code): bool
    {
        $valide = DB::transaction(function () use ($user, $code): bool {
            $ligne = DB::table('user_mfa_credentials')->where('user_id', $user->id)->lockForUpdate()->first();
            if ($ligne === null || $ligne->confirmed_at === null) {
                return false;
            }
            $secret = Crypt::decryptString((string) $ligne->totp_secret_ciphertext);
            $dernier = $ligne->last_accepted_counter === null ? null : (int) $ligne->last_accepted_counter;
            $compteur = TotpFortitude::compteurValide($secret, $code, time(), $dernier);
            if ($compteur === null) {
                return false;
            }
            DB::table('user_mfa_credentials')->where('user_id', $user->id)->update([
                'last_accepted_counter' => $compteur, 'updated_at' => now(),
            ]);
            return true;
        });
        JournalSecurite::consigner($user, 'mfa_challenge', $valide ? 'succes' : 'refuse');
        return $valide;
    }

    public function utiliserCodeSecours(User $user, string $code): bool
    {
        $normalise = strtoupper(str_replace('-', '', $code));
        $valide = DB::transaction(function () use ($user, $normalise): bool {
            $lignes = DB::table('user_mfa_recovery_codes')->where('user_id', $user->id)
                ->whereNull('used_at')->lockForUpdate()->get();
            foreach ($lignes as $ligne) {
                if (Hash::check($normalise, (string) $ligne->code_hash)) {
                    DB::table('user_mfa_recovery_codes')->where('id', $ligne->id)
                        ->whereNull('used_at')->update(['used_at' => now()]);
                    return true;
                }
            }
            return false;
        });
        JournalSecurite::consigner($user, 'mfa_recovery', $valide ? 'succes' : 'refuse');
        return $valide;
    }
}
