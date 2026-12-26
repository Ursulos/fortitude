<?php
declare(strict_types=1);

namespace App\Services;

use App\Mail\NotificationsFortitude039;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Envoi par e-mail : pour chaque utilisateur qui l'a activé, un seul message regroupant les nouveaux éléments de ses sociétés, au niveau
 * minimal choisi. Un élément n'est envoyé qu'une fois. Un échec d'envoi ne marque rien (nouvel essai à la prochaine exécution) et
 * n'empêche jamais les autres utilisateurs d'être servis. Les adresses de test (.test) ne reçoivent rien.
 */
final class EnvoiNotifications039
{
    public const MAX_PAR_MESSAGE = 20;

    /** @return array{courriels:int, elements:int, ignores:int, echecs:int} */
    public function envoyer(): array
    {
        $r = ['courriels' => 0, 'elements' => 0, 'ignores' => 0, 'echecs' => 0];
        $notifications = app(Notifications039::class);
        $utilisateurs = DB::table('preferences_notifications_039 as p')->join('users as u', 'u.id', '=', 'p.user_id')->where('p.email_actif', 1)->where('u.actif', 1)->where('u.acces_groupe', 'aucun')
            ->get(['u.id', 'u.nom', 'u.email', 'p.niveau_email']);
        foreach ($utilisateurs as $u) {
            if (! $this->adresseValide((string) $u->email)) {
                $r['ignores']++;
                continue;
            }
            $items = [];
            foreach (DB::table('user_societes as us')->join('societes as s', 's.id', '=', 'us.societe_id')->where('us.user_id', $u->id)->whereNull('us.mandat_id')->where('s.actif', 1)
                ->distinct()->orderBy('s.nom')->get(['s.id', 's.nom']) as $societe) {
                foreach ($notifications->elements((int) $u->id, (int) $societe->id) as $e) {
                    if ($e['niveau'] >= (int) $u->niveau_email) {
                        $items[] = $e + ['societe_nom' => $societe->nom];
                    }
                }
            }
            if ($items === []) {
                continue;
            }
            $deja = DB::table('notifications_envoyees_039')->where('user_id', $u->id)->where('canal', 'email')->whereIn('cle', array_column($items, 'cle'))->pluck('cle')->flip();
            $nouveaux = array_slice(array_values(array_filter($items, static fn (array $e): bool => ! isset($deja[$e['cle']]))), 0, self::MAX_PAR_MESSAGE);
            if ($nouveaux === []) {
                continue;
            }
            try {
                Mail::to((string) $u->email)->send(new NotificationsFortitude039((string) $u->nom, array_map(static fn (array $e): array => ['titre' => $e['titre'], 'message' => $e['message'], 'niveau' => $e['niveau'],
                    'societe' => $e['societe_nom'], 'url' => url($e['lien'])], $nouveaux)));
            } catch (\Throwable $e) {
                report($e);
                $r['echecs']++;
                continue;
            }
            foreach ($nouveaux as $e) {
                DB::table('notifications_envoyees_039')->updateOrInsert(['user_id' => $u->id, 'cle' => $e['cle'], 'canal' => 'email'], ['envoye_le' => now()]);
            }
            $r['courriels']++;
            $r['elements'] += count($nouveaux);
        }

        return $r;
    }

    private function adresseValide(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false && ! str_ends_with(strtolower($email), '.test') && ! str_ends_with(strtolower($email), '.invalid');
    }
}
