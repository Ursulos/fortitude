<?php
declare(strict_types=1);

namespace App\Services\Notifications039;

/**
 * Un fournisseur calcule, pour un utilisateur et une société, les éléments à signaler d'un module. Il ne reçoit que des identifiants
 * (jamais la session) : le même calcul sert à l'affichage et à l'envoi par e-mail.
 *
 * Un élément : cle (stable), niveau (1 information, 2 important, 3 urgent), titre, message, lien (chemin interne), date,
 * actionnable (true : reste affiché tant que la situation n'est pas réglée ; false : disparaît une fois lu).
 */
interface FournisseurNotifications039
{
    /**
     * @param list<string> $roles rôles DIRECTS de l'utilisateur dans la société (en minuscules)
     * @return list<array{cle:string, niveau:int, titre:string, message:string, lien:string, date:string, actionnable:bool}>
     */
    public function elements(int $userId, array $roles, int $societe): array;
}
