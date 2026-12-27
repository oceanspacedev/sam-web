<?php

namespace App\Filament\Resources\SupportTickets\Pages;

use App\Filament\Resources\SupportTickets\SupportTicketResource;
use App\Models\SupportTicket;
use App\Services\Support\SupportDesk;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ViewRecord;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;

class ViewSupportTicket extends ViewRecord
{
    protected static string $resource = SupportTicketResource::class;

    public function getTitle(): string
    {
        return 'Laporan #'.$this->getRecord()->getKey();
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('reply')
                ->label('Balas')
                ->icon('heroicon-o-chat-bubble-left-right')
                ->authorize(fn (SupportTicket $record): bool => Gate::allows('reply', $record))
                ->schema([
                    Textarea::make('body')->label('Balasan')->rows(5)->maxLength(5000)->required(),
                    Toggle::make('done')->label('Masalah sudah selesai')->helperText('Laporan ditutup. Kalau pelapor membalas lagi, laporan terbuka kembali.'),
                ])
                ->modalHeading(fn (SupportTicket $record): string => 'Balas '.$record->reporter_name)
                ->modalWidth(Width::TwoExtraLarge)
                ->modalSubmitActionLabel('Kirim balasan')
                ->action(function (SupportTicket $record, array $data): void {
                    app(SupportDesk::class)->reply($record, Auth::user(), $data['body'], (bool) $data['done']);
                    $record->refresh()->load('messages');
                    Notification::make()->title($data['done'] ? 'Balasan terkirim, laporan selesai' : 'Balasan terkirim')->success()->send();
                }),
        ];
    }
}
