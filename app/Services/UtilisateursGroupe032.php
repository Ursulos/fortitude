<?php
declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use App\Support\CatalogueGroupe032;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Comptes utilisateurs du groupe. Règles : jamais de mot de passe ni de condensat dans les journaux ; un mot de passe
 * temporaire force un changement à la première connexion ; l'accès groupe (lecture/complet) n'est attribué que par la
 * commande console, jamais depuis l'interface ; on ne peut ni se désactiver soi-même ni retirer le dernier accès groupe complet.
 */
final class UtilisateursGroupe032
{
    private const ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnopqrstuvwxyz23456789';

    public function genererMotDePasse(int $longueur = 14): string
    {
        $mot = '';
        $max = strlen(self::ALPHABET) - 1;
        do {
            $mot = '';
            for ($i = 0; $i < $longueur; $i++) {
                $mot .= self::ALPHABET[random_int(0, $max)];
            }
        } while (! preg_match('/[a-z]/', $mot) || ! preg_match('/[A-Z]/', $mot) || ! preg_match('/\d/', $mot));

        return $mot;
    }

    public function validerMotDePasse(string $motDePasse, string $email = ''): void
    {
        $erreurs = [];
        if (mb_strlen($motDePasse) < 12) {
            $erreurs[] = 'Le mot de passe doit contenir au moins 12 caractères.';
        }
        if (! preg_match('/\p{L}/u', $motDePasse) || ! preg_match('/\d/', $motDePasse)) {
            $erreurs[] = 'Le mot de passe doit contenir au moins une lettre et un chiffre.';
        }
        $local = mb_strtolower((string) strstr($email, '@', true));
        if ($local !== '' && mb_strlen($local) >= 4 && str_contains(mb_strtolower($motDePasse), $local)) {
            $erreurs[] = 'Le mot de passe ne doit pas contenir l’identifiant de l’adresse e-mail.';
        }
        if ($erreurs !== []) {
            throw ValidationException::withMessages(['mot_de_passe' => $erreurs]);
        }
    }

    /**
     * @param array{nom:string,email:string,societe_appartenance_id?:int|null,acces_groupe?:string,mot_de_passe?:string|null,forcer_changement?:bool} $d
     * @return array{id:int, mot_de_passe:string}
     */
    public function creer(?User $acteur, array $d): array
    {
        $email = mb_strtolower(trim($d['email']));
        $acces = $d['acces_groupe'] ?? 'aucun';
        if (! in_array($acces, CatalogueGroupe032::ACCES_GROUPE, true)) {
            throw ValidationException::withMessages(['acces_groupe' => 'Accès groupe inconnu.']);
        }
        if (DB::table('users')->where('email', $email)->exists()) {
            throw ValidationException::withMessages(['email' => 'Cette adresse e-mail est déjà utilisée.']);
        }
        $motDePasse = $d['mot_de_passe'] ?? null;
        $genere = $motDePasse === null || $motDePasse === '';
        if ($genere) {
            $motDePasse = $this->genererMotDePasse();
        } else {
            $this->validerMotDePasse($motDePasse, $email);
        }
        $forcer = (bool) ($d['forcer_changement'] ?? $genere);
        $appartenance = $d['societe_appartenance_id'] ?? null;

        $id = DB::transaction(function () use ($acteur, $d, $email, $acces, $motDePasse, $forcer, $appartenance): int {
            $id = (int) DB::table('users')->insertGetId([
                'nom' => trim($d['nom']),
                'email' => $email,
                'password_hash' => Hash::make($motDePasse),
                'acces_groupe' => $acces,
                'actif' => 1,
                'societe_appartenance_id' => $appartenance,
                'doit_changer_mot_de_passe' => $forcer ? 1 : 0,
                'mot_de_passe_change_le' => $forcer ? null : now(),
            ]);
            $this->auditer($acteur, $appartenance, $id, 'create', null, [
                'nom' => trim($d['nom']), 'email' => $email, 'acces_groupe' => $acces, 'actif' => 1,
                'societe_appartenance_id' => $appartenance,
            ]);
            $this->evenement($acteur, 'utilisateur.cree', $id);

            return $id;
        });

        return ['id' => $id, 'mot_de_passe' => $motDePasse];
    }

    public function attribuerRole(?User $acteur, int $userId, int $societeId, string $role): void
    {
        if (! in_array($role, CatalogueGroupe032::ROLES, true)) {
            throw ValidationException::withMessages(['role' => 'Rôle inconnu.']);
        }
        DB::transaction(function () use ($acteur, $userId, $societeId, $role): void {
            if (! DB::table('societes')->where('id', $societeId)->exists()) {
                throw ValidationException::withMessages(['societe_id' => 'Société introuvable.']);
            }
            if (DB::table('user_societes')->where('user_id', $userId)->where('societe_id', $societeId)->where('role', $role)->exists()) {
                return;
            }
            DB::table('user_societes')->insert(['user_id' => $userId, 'societe_id' => $societeId, 'role' => $role]);
            DB::table('audit_log')->insert([
                'societe_id' => $societeId, 'user_id' => $acteur?->id, 'table_name' => 'user_societes', 'row_id' => $userId,
                'action' => 'create', 'avant' => null,
                'apres' => json_encode(['user_id' => $userId, 'societe_id' => $societeId, 'role' => $role], JSON_THROW_ON_ERROR),
            ]);
            if (MandatsService024::installe()) {
                app(MandatsService024::class)->synchroniser($acteur);
            }
        });
    }

    public function changerEtat(User $acteur, int $cibleId, bool $actif): void
    {
        DB::transaction(function () use ($acteur, $cibleId, $actif): void {
            $cible = DB::table('users')->where('id', $cibleId)->lockForUpdate()->first();
            if ($cible === null) {
                abort(404);
            }
            if ((bool) $cible->actif === $actif) {
                return;
            }
            if (! $actif) {
                if ((int) $cible->id === (int) $acteur->id) {
                    throw ValidationException::withMessages(['etat' => 'Vous ne pouvez pas désactiver votre propre compte.']);
                }
                if ($cible->acces_groupe === 'complet'
                    && DB::table('users')->where('acces_groupe', 'complet')->where('actif', 1)->where('id', '<>', $cible->id)->doesntExist()) {
                    throw ValidationException::withMessages(['etat' => 'Dernier accès groupe complet actif : désactivation refusée.']);
                }
            }
            DB::table('users')->where('id', $cibleId)->update(['actif' => $actif ? 1 : 0]);
            $this->auditer($acteur, $cible->societe_appartenance_id, $cibleId, 'update', ['actif' => (int) $cible->actif], ['actif' => $actif ? 1 : 0]);
            $this->evenement($acteur, $actif ? 'utilisateur.active' : 'utilisateur.desactive', $cibleId);
        });
    }

    /** Nouveau mot de passe temporaire, à remettre de vive voix ou par un canal sûr ; changement obligatoire à la connexion suivante. */
    public function reinitialiser(User $acteur, int $cibleId): string
    {
        if ($cibleId === (int) $acteur->id) {
            throw ValidationException::withMessages(['etat' => 'Pour votre propre compte, utilisez « Mon mot de passe ».']);
        }
        $motDePasse = $this->genererMotDePasse();
        DB::transaction(function () use ($acteur, $cibleId, $motDePasse): void {
            $cible = DB::table('users')->where('id', $cibleId)->lockForUpdate()->first();
            if ($cible === null) {
                abort(404);
            }
            if (! (bool) $cible->actif) {
                throw ValidationException::withMessages(['etat' => 'Compte inactif : réactivez-le avant de réinitialiser le mot de passe.']);
            }
            DB::table('users')->where('id', $cibleId)->update([
                'password_hash' => Hash::make($motDePasse),
                'doit_changer_mot_de_passe' => 1,
                'mot_de_passe_change_le' => null,
            ]);
            $this->auditer($acteur, $cible->societe_appartenance_id, $cibleId, 'update',
                ['doit_changer_mot_de_passe' => (int) $cible->doit_changer_mot_de_passe], ['doit_changer_mot_de_passe' => 1, 'motif' => 'réinitialisation']);
            $this->evenement($acteur, 'utilisateur.mot_de_passe_reinitialise', $cibleId);
        });

        return $motDePasse;
    }

    public function changerMotDePasse(User $user, string $actuel, string $nouveau): void
    {
        $ligne = DB::table('users')->where('id', $user->id)->first();
        if ($ligne === null || ! Hash::check($actuel, (string) $ligne->password_hash)) {
            throw ValidationException::withMessages(['mot_de_passe_actuel' => 'Mot de passe actuel incorrect.']);
        }
        if (hash_equals($actuel, $nouveau)) {
            throw ValidationException::withMessages(['mot_de_passe' => 'Le nouveau mot de passe doit être différent de l’actuel.']);
        }
        $this->validerMotDePasse($nouveau, (string) $ligne->email);
        DB::transaction(function () use ($user, $nouveau): void {
            DB::table('users')->where('id', $user->id)->update([
                'password_hash' => Hash::make($nouveau),
                'doit_changer_mot_de_passe' => 0,
                'mot_de_passe_change_le' => now(),
            ]);
            $this->evenement($user, 'utilisateur.mot_de_passe_change', (int) $user->id);
        });
    }

    private function auditer(?User $acteur, mixed $societe, int $cibleId, string $action, ?array $avant, ?array $apres): void
    {
        DB::table('audit_log')->insert([
            'societe_id' => $societe === null ? null : (int) $societe,
            'user_id' => $acteur?->id,
            'table_name' => 'users',
            'row_id' => $cibleId,
            'action' => $action,
            'avant' => $avant === null ? null : json_encode($avant, JSON_THROW_ON_ERROR),
            'apres' => $apres === null ? null : json_encode($apres, JSON_THROW_ON_ERROR),
        ]);
    }

    private function evenement(?User $acteur, string $type, int $cibleId): void
    {
        DB::table('security_events')->insert([
            'user_id' => $acteur?->id, 'societe_id' => null, 'event_type' => $type, 'outcome' => 'ok',
            'ip_fingerprint' => null, 'metadata' => json_encode(['cible_id' => $cibleId], JSON_THROW_ON_ERROR),
            'happened_at' => now(),
        ]);
    }
}
