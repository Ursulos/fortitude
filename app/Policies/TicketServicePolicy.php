<?php
declare(strict_types=1);

namespace App\Policies;

use App\Models\TicketService;
use App\Models\User;
use App\Support\AccesOperations;
use App\Support\SocieteActive;

final class TicketServicePolicy
{
    public function viewAny(User $user): bool
    {
        return AccesOperations::voir($user);
    }

    public function view(User $user, TicketService $ticket): bool
    {
        return $this->viewAny($user) && (int) $ticket->societe_id === SocieteActive::id($user);
    }

    public function create(User $user): bool
    {
        return AccesOperations::ecrire($user);
    }

    public function update(User $user, TicketService $ticket): bool
    {
        return $this->create($user) && (int) $ticket->societe_id === SocieteActive::id($user);
    }
}
