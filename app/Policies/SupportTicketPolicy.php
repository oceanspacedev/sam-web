<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportDesk;

class SupportTicketPolicy
{
    public function viewAny(User $user): bool
    {
        return $user->can(SupportDesk::VIEW);
    }

    public function view(User $user, SupportTicket $ticket): bool
    {
        return $this->viewAny($user) && $this->covers($user, $ticket);
    }

    public function reply(User $user, SupportTicket $ticket): bool
    {
        return $user->can(SupportDesk::REPLY) && $this->covers($user, $ticket);
    }

    public function create(User $user): bool
    {
        return false;
    }

    public function update(User $user, SupportTicket $ticket): bool
    {
        return false;
    }

    public function delete(User $user, SupportTicket $ticket): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }

    private function covers(User $user, SupportTicket $ticket): bool
    {
        return SupportTicket::query()->whereKey($ticket->id)->visibleTo($user)->exists();
    }
}
