<?php

namespace App\Filament\Livewire;

use App\Enums\OutletRequestNotice;
use App\Filament\Resources\OutletRequests\OutletRequestResource;
use Filament\Actions\Action;
use Filament\Livewire\DatabaseNotifications as BaseDatabaseNotifications;
use Filament\Notifications\Notification;
use Filament\Support\Components\Attributes\Exposed;
use Filament\Support\Components\Attributes\Unexposed;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Str;
use Livewire\Attributes\On;

/**
 * The bell of SAM Web, over the same rows as the bell of the app. A request
 * that waits for this user cannot be dismissed here: it leaves once handled.
 */
class DatabaseNotifications extends BaseDatabaseNotifications
{
    #[Exposed]
    #[On('notificationClosed')]
    public function removeNotification(string $id): void
    {
        $this->isOpenTask($id) ? $this->explain() : parent::removeNotification($id);
    }

    #[Exposed]
    #[On('markedNotificationAsRead')]
    public function markNotificationAsRead(string $id): void
    {
        $this->isOpenTask($id) ? $this->explain() : parent::markNotificationAsRead($id);
    }

    #[Exposed]
    #[On('markedNotificationAsUnread')]
    public function markNotificationAsUnread(string $id): void
    {
        if (Str::isUuid($id)) {
            $this->getNotificationsQuery()->whereKey($id)->whereNull('data->task')->update(['read_at' => null]);
        }
    }

    #[Exposed]
    public function clearNotifications(): void
    {
        $this->clearable()->delete();
        $this->explainWhatStays();
    }

    #[Exposed]
    public function markAllNotificationsAsRead(): void
    {
        $this->unreadNews()->update(['read_at' => now()]);
        $this->explainWhatStays();
    }

    #[Unexposed]
    public function markAllNotificationsAsReadAction(): Action
    {
        return parent::markAllNotificationsAsReadAction()
            ->visible(fn (): bool => $this->isOpen && $this->unreadNews()->exists());
    }

    #[Unexposed]
    public function clearNotificationsAction(): Action
    {
        return parent::clearNotificationsAction()
            ->color('gray')
            ->visible(fn (): bool => $this->isOpen && $this->clearable()->exists());
    }

    #[Unexposed]
    public function getNotification(DatabaseNotification $notification): Notification
    {
        $item = parent::getNotification($notification);
        $notice = OutletRequestNotice::tryFrom($notification->data['notice'] ?? '');

        return $notice === null ? $item : $item->view('filament.notifications.outlet-request', [
            'notice' => $notice,
            'isTask' => isset($notification->data['task']),
            'isUnread' => $notification->unread(),
            'url' => OutletRequestResource::getUrl('view', ['record' => $notification->data['outlet_request_id']]),
        ]);
    }

    private function unreadNews(): Builder|Relation
    {
        return $this->getUnreadNotificationsQuery()->whereNull('data->task');
    }

    private function clearable(): Builder|Relation
    {
        return $this->getNotificationsQuery()
            ->where(fn (Builder $done) => $done->whereNull('data->task')->orWhereNotNull('read_at'));
    }

    private function isOpenTask(string $id): bool
    {
        return Str::isUuid($id) && $this->getUnreadNotificationsQuery()->whereKey($id)->whereNotNull('data->task')->exists();
    }

    private function explainWhatStays(): void
    {
        if ($this->getUnreadNotificationsQuery()->exists()) {
            $this->explain();
        }
    }

    private function explain(): void
    {
        Notification::make()
            ->title('Pengajuan yang menunggu Anda tetap di daftar')
            ->body('Hilang sendiri setelah diputuskan atau diperbaiki.')
            ->warning()
            ->send();
    }
}
