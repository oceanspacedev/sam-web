<?php

namespace App\Http\Resources;

use App\Enums\OutletRequestNotice;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Notifications\DatabaseNotification;

/** @mixin DatabaseNotification */
class NotificationResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'notice' => $this->data['notice'] ?? null,
            'label' => OutletRequestNotice::tryFrom($this->data['notice'] ?? '')?->label() ?? $this->data['label'] ?? null,
            'title' => $this->data['title'] ?? null,
            'body' => $this->data['body'] ?? null,
            'outlet_request_id' => $this->data['outlet_request_id'] ?? null,
            'support_ticket_id' => $this->data['support_ticket_id'] ?? null,
            'status' => match (isset($this->data['task'])) {
                true => $this->read_at ? 'DONE' : 'TODO',
                false => $this->read_at ? 'READ' : 'UNREAD',
            },
            'created_at' => $this->created_at,
        ];
    }
}
