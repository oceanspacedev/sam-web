<?php

namespace App\Filament\Resources\SupportTickets\Pages;

use App\Enums\SupportStatus;
use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\HelpdeskToken;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Support\Enums\Width;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;

class ListSupportTickets extends ListRecords
{
    protected static string $resource = SupportTicketResource::class;

    public function getTabs(): array
    {
        return [
            'open' => Tab::make('Perlu dibalas')->modifyQueryUsing(fn (Builder $query) => $query->where('status', SupportStatus::Open)),
            'answered' => Tab::make('Sudah dibalas')->modifyQueryUsing(fn (Builder $query) => $query->where('status', SupportStatus::Answered)),
            'done' => Tab::make('Selesai')->modifyQueryUsing(fn (Builder $query) => $query->where('status', SupportStatus::Done)),
            'all' => Tab::make('Semua'),
        ];
    }

    protected function getHeaderActions(): array
    {
        return [
            ActionGroup::make([$this->connect(), $this->disconnect()])
                ->label('Helpdesk')
                ->icon('heroicon-o-link')
                ->color('gray')
                ->button()
                ->visible(fn (): bool => self::managesConnection()),
        ];
    }

    private function connect(): Action
    {
        return Action::make('connectHelpdesk')
            ->label('Buat kode koneksi')
            ->icon('heroicon-o-key')
            ->authorize(fn (): bool => self::managesConnection())
            ->requiresConfirmation()
            ->modalHeading('Hubungkan ke helpdesk')
            ->modalDescription(fn (): string => self::connectionState())
            ->modalSubmitActionLabel('Buat kode')
            ->action(fn () => $this->replaceMountedAction('showHelpdeskCode', ['code' => encrypt(HelpdeskToken::newConnectionCode(Auth::user(), url('/api/helpdesk/v1')))]));
    }

    public function showHelpdeskCodeAction(): Action
    {
        return Action::make('showHelpdeskCode')
            ->modalHeading('Kode koneksi helpdesk')
            ->modalWidth(Width::TwoExtraLarge)
            ->modalDescription('Salin sekarang. Kode ini hanya tampil sekali, dan siapa pun yang memegangnya bisa membaca laporan SAM.')
            ->modalContent(fn (array $arguments) => view('filament.support.connection-code', ['code' => decrypt($arguments['code'])]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Tutup');
    }

    private function disconnect(): Action
    {
        return Action::make('disconnectHelpdesk')
            ->label('Putuskan')
            ->icon('heroicon-o-x-mark')
            ->color('danger')
            ->authorize(fn (): bool => self::managesConnection())
            ->visible(fn (): bool => HelpdeskToken::query()->usable()->exists())
            ->requiresConfirmation()
            ->modalHeading('Putuskan helpdesk?')
            ->modalSubmitActionLabel('Putuskan')
            ->modalDescription('Helpdesk langsung tidak bisa membaca atau mengirim laporan SAM. Laporan yang sudah masuk tetap ada.')
            ->action(function (): void {
                HelpdeskToken::query()->delete();
                Notification::make()->title('Helpdesk terputus')->success()->send();
            });
    }

    private static function connectionState(): string
    {
        $token = HelpdeskToken::query()->usable()->latest('id')->first();
        $replaces = ' Kode baru menggantikan yang lama, yang berhenti berlaku setelah '.HelpdeskToken::GRACE_HOURS.' jam.';

        return match (true) {
            $token === null => 'Belum terhubung. Kode dari sini ditempel di pengaturan integrasi helpdesk.',
            $token->last_used_at === null => 'Kode sudah dibuat, tetapi belum dipakai helpdesk.'.$replaces,
            default => 'Terhubung. Helpdesk terakhir membaca '.$token->last_used_at->diffForHumans().'.'.$replaces,
        };
    }

    /** The code opens every report to helpdesk, also those outside somebody's own area. */
    private static function managesConnection(): bool
    {
        $user = Auth::user();

        return $user instanceof User && (bool) $user->role?->hasFullAccess();
    }
}
