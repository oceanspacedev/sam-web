<?php

namespace App\Filament\Resources\SupportTickets;

use App\Enums\SupportCategory;
use App\Enums\SupportStatus;
use App\Filament\Infolists\Components\StorageImageEntry;
use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\StorageDisk;
use App\Support\WhatsAppNumber;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

class SupportTicketResource extends Resource
{
    protected static ?string $model = SupportTicket::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-lifebuoy';

    protected static ?string $navigationLabel = 'Bantuan Sales';

    protected static ?string $modelLabel = 'Laporan Bantuan';

    protected static ?string $pluralModelLabel = 'Bantuan Sales';

    protected static ?int $navigationSort = 5;

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')->label('#')->sortable(),
                TextColumn::make('title')
                    ->label('Laporan')
                    ->description(fn (SupportTicket $record): string => $record->category->label())
                    ->wrap()
                    ->searchable(),
                TextColumn::make('reporter_name')
                    ->label('Pelapor')
                    ->description(fn (SupportTicket $record): ?string => $record->source === SupportTicket::FROM_HELPDESK ? 'Lewat helpdesk' : $record->user?->role?->name)
                    ->searchable(),
                TextColumn::make('status')
                    ->label('Status')
                    ->formatStateUsing(fn (SupportStatus $state): string => $state->label())
                    ->color(fn (SupportStatus $state): string => $state->color())
                    ->badge(),
                TextColumn::make('updated_at')->label('Terakhir')->since()->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                SelectFilter::make('category')->label('Jenis')->options(SupportCategory::options()),
            ])
            ->recordActions([ViewAction::make()])
            ->emptyStateHeading('Belum ada laporan')
            ->emptyStateDescription('Laporan dari menu Bantuan di aplikasi SAM dan dari helpdesk tampil di sini.')
            ->paginationPageOptions([10, 25, 50]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->columns(3)->components([
            Section::make('Percakapan')
                ->columnSpan(['lg' => 2])
                ->schema([
                    RepeatableEntry::make('messages')
                        ->label('Pesan')
                        ->hiddenLabel()
                        ->schema([
                            TextEntry::make('body')
                                ->label(fn (SupportMessage $record): string => $record->author_name.($record->from_staff ? ' (admin)' : '').' · '.$record->created_at->translatedFormat('j M Y H.i'))
                                ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state))))
                                ->placeholder('Tanpa teks'),
                            Grid::make(4)
                                ->visible(fn (SupportMessage $record): bool => filled($record->attachments))
                                ->schema(fn (SupportMessage $record): array => collect($record->attachments)->map(fn (string $path, int $index): TextEntry|StorageImageEntry => str_ends_with(strtolower($path), '.pdf')
                                    ? TextEntry::make('attachment_'.$index)->label('Lampiran '.($index + 1))->hiddenLabel()->state('Buka PDF')->url(StorageDisk::url($path), true)
                                    : StorageImageEntry::make('attachment_'.$index)->label('Lampiran '.($index + 1))->hiddenLabel()->state($path))->all()),
                        ]),
                ]),
            Section::make('Laporan')
                ->columnSpan(['lg' => 1])
                ->inlineLabel()
                ->schema([
                    TextEntry::make('status')
                        ->label('Status')
                        ->formatStateUsing(fn (SupportStatus $state): string => $state->label())
                        ->color(fn (SupportStatus $state): string => $state->color())
                        ->badge(),
                    TextEntry::make('category')->label('Jenis')->formatStateUsing(fn (SupportCategory $state): string => $state->label()),
                    TextEntry::make('reporter_name')->label('Pelapor'),
                    TextEntry::make('role')
                        ->label('Jabatan')
                        ->state(fn (SupportTicket $record): ?string => $record->user?->role?->name ?? $record->reporter['unit'] ?? null)
                        ->placeholder('—'),
                    TextEntry::make('username')
                        ->label('Username')
                        ->state(fn (SupportTicket $record): ?string => $record->user?->username ?? $record->reporter['username'] ?? null)
                        ->placeholder('—'),
                    TextEntry::make('phone')
                        ->label('WhatsApp')
                        ->state(fn (SupportTicket $record): ?string => $record->user?->whatsapp_number ?? $record->reporter['phone'] ?? null)
                        ->url(fn (?string $state): ?string => ($number = WhatsAppNumber::normalize((string) $state)) !== '' ? 'https://wa.me/'.$number : null, true)
                        ->color('primary')
                        ->placeholder('—')
                        ->helperText(fn (SupportTicket $record): ?string => $record->user ? null : 'Pelapor dari helpdesk melihat balasan di helpdesk. Kabari lewat WhatsApp kalau mendesak.'),
                    TextEntry::make('created_at')->label('Dikirim')->dateTime('d M Y H:i'),
                    TextEntry::make('phone_model')
                        ->label('HP')
                        ->state(fn (SupportTicket $record): string => collect([$record->device['Tipe HP'] ?? null, $record->device['Sistem HP'] ?? null, isset($record->device['Versi aplikasi']) ? 'SAM '.$record->device['Versi aplikasi'] : null])->filter()->implode(', '))
                        ->visible(fn (SupportTicket $record): bool => filled($record->device)),
                ]),
        ]);
    }

    public static function getEloquentQuery(): Builder
    {
        $user = Auth::user();
        $query = parent::getEloquentQuery()->with(['user.role']);

        return $user instanceof User ? $query->visibleTo($user) : $query->whereRaw('1 = 0');
    }

    public static function getNavigationBadge(): ?string
    {
        $count = self::getEloquentQuery()->where('status', SupportStatus::Open)->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListSupportTickets::route('/'),
            'view' => ViewSupportTicket::route('/{record}'),
        ];
    }
}
