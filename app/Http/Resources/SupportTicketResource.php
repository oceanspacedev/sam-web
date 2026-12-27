<?php

namespace App\Http\Resources;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin SupportTicket */
class SupportTicketResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'category' => $this->category->value,
            'category_label' => $this->category->label(),
            'title' => $this->title,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'created_at' => $this->created_at,
            'closed_at' => $this->closed_at,
            'messages' => $this->messages->map(fn (SupportMessage $message): array => [
                'id' => $message->id,
                'from_staff' => $message->from_staff,
                'author_name' => $message->author_name,
                'body' => $message->body,
                'attachments' => $message->attachments ?? [],
                'created_at' => $message->created_at,
            ])->all(),
        ];
    }
}
