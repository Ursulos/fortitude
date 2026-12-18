<?php
declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\UtilisateursGroupe032;
use App\Support\CatalogueGroupe032;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Seul moyen d'attribuer un accès groupe (lecture / complet) : amorçage de la direction de la holding. */
final class CreerUtilisateurFortitude032 extends Command
{
    protected $signature = 'fortitude:utilisateur-creer
        {email : Adresse e-mail (identifiant de connexion)}
        {nom : Nom complet}
        {--groupe=aucun : Accès groupe : aucun, lecture ou complet}
        {--societe= : Code de la société pour un rôle local (ex. AURION)}
        {--role= : Rôle local dans cette société (ex. direction)}
        {--appartenance= : Code de la société d\'appartenance (mandats de service)}
        {--genere : Générer un mot de passe temporaire (changement obligatoire à la première connexion)}';
    protected $description = 'Crée un compte utilisateur, y compris un accès groupe pour la direction de la holding.';

    public function handle(UtilisateursGroupe032 $service): int
    {
        try {
            $societe = $this->societeId((string) $this->option('societe'));
            $appartenance = $this->societeId((string) $this->option('appartenance'));
            $role = (string) $this->option('role');
            if (($societe !== null) xor ($role !== '')) {
                $this->error('--societe et --role vont ensemble.');
                return self::FAILURE;
            }
            if ($role !== '' && ! in_array($role, CatalogueGroupe032::ROLES, true)) {
                $this->error('Rôle inconnu. Rôles : '.implode(', ', CatalogueGroupe032::ROLES));
                return self::FAILURE;
            }
            $motDePasse = null;
            if (! $this->option('genere')) {
                if (! $this->input->isInteractive()) {
                    $this->error('Mode non interactif : utilisez --genere.');
                    return self::FAILURE;
                }
                $motDePasse = (string) $this->secret('Mot de passe (12 caractères minimum, lettres et chiffres)');
                if ($motDePasse !== (string) $this->secret('Confirmer le mot de passe')) {
                    $this->error('Les deux mots de passe diffèrent.');
                    return self::FAILURE;
                }
            }
            $cree = $service->creer(null, [
                'nom' => (string) $this->argument('nom'),
                'email' => (string) $this->argument('email'),
                'acces_groupe' => (string) $this->option('groupe'),
                'societe_appartenance_id' => $appartenance,
                'mot_de_passe' => $motDePasse,
            ]);
            if ($societe !== null) {
                $service->attribuerRole(null, $cree['id'], $societe, $role);
            }
        } catch (ValidationException $e) {
            foreach ($e->errors() as $messages) {
                foreach ($messages as $message) {
                    $this->error($message);
                }
            }
            return self::FAILURE;
        }
        $this->info('Compte créé : '.mb_strtolower(trim((string) $this->argument('email'))));
        if ($this->option('genere')) {
            $this->line('Mot de passe temporaire (à changer à la première connexion) : '.$cree['mot_de_passe']);
        }

        return self::SUCCESS;
    }

    private function societeId(string $code): ?int
    {
        if ($code === '') {
            return null;
        }
        $id = DB::table('societes')->where('code', strtoupper($code))->value('id');
        if ($id === null) {
            throw ValidationException::withMessages(['societe' => "Société introuvable : $code"]);
        }

        return (int) $id;
    }
}
