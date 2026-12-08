<?php

namespace App\Filament\Resources\Wiedervorlagen\Tables;

use App\Filament\Resources\Customers\CustomerResource;
use App\Filament\Resources\Tickets\TicketResource;
use App\Models\Wiedervorlage;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * Die Tabelle der Wiedervorlagen — in der Liste, an der Kundenakte und am
 * Ticket dieselbe, nur mit oder ohne die Spalten, die dort schon feststehen.
 *
 * Fällige und überfällige oben, danach die nächsten, erledigte zuletzt.
 */
class WiedervorlagenTable
{
    public static function configure(Table $table, bool $mitKunde = true, bool $mitTicket = true): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['customer:id,name,kuerzel,slug', 'ticket.customer:id,kuerzel', 'erstellerIn:id,name'])->nachDringlichkeit())
            ->columns(array_values(array_filter([
                TextColumn::make('datum')
                    ->label('Nachfassen am')
                    ->date('d.m.Y')
                    ->description(fn (Wiedervorlage $r) => match (true) {
                        $r->istErledigt() => 'erledigt am '.$r->erledigt_at->format('d.m.Y'),
                        $r->istUeberfaellig() => 'überfällig seit '.$r->datum->diffForHumans(syntax: Carbon::DIFF_ABSOLUTE),
                        $r->datum->isToday() => 'heute',
                        default => $r->datum->diffForHumans(),
                    })
                    ->color(fn (Wiedervorlage $r) => match (true) {
                        $r->istErledigt() => 'gray',
                        $r->istUeberfaellig() => 'danger',
                        $r->istFaellig() => 'warning',
                        default => null,
                    }),

                TextColumn::make('notiz')
                    ->label('Worum')
                    ->weight('medium')
                    ->searchable()
                    ->wrap()
                    ->description(fn (Wiedervorlage $r) => $r->link)
                    ->url(fn (Wiedervorlage $r) => $r->link)
                    ->openUrlInNewTab(),

                $mitKunde ? TextColumn::make('customer.name')
                    ->label('Kunde')
                    ->searchable()
                    ->url(fn (Wiedervorlage $r) => $r->customer ? CustomerResource::getUrl('view', ['record' => $r->customer]) : null) : null,

                $mitTicket ? TextColumn::make('ticket_id')
                    ->label('Ticket')
                    ->formatStateUsing(fn (Wiedervorlage $r) => $r->ticket?->kennung())
                    ->placeholder('—')
                    ->url(fn (Wiedervorlage $r) => $r->ticket ? TicketResource::getUrl('view', ['record' => $r->ticket]) : null) : null,

                TextColumn::make('status')
                    ->label('Status')
                    ->state(fn (Wiedervorlage $r) => $r->istErledigt() ? 'erledigt' : 'offen')
                    ->badge()
                    ->color(fn (string $state) => $state === 'erledigt' ? 'gray' : 'warning'),

                TextColumn::make('verlauf')
                    ->label('Verlauf')
                    ->wrap()
                    ->placeholder('—')
                    ->formatStateUsing(fn (?string $state) => $state === null ? null : nl2br(e($state)))
                    ->html()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('erstellerIn.name')
                    ->label('Angelegt von')
                    ->formatStateUsing(fn (?string $state, Wiedervorlage $r) => $r->quelle === null ? $state : $r->quelle->getLabel().' (für '.$state.')')
                    ->placeholder('—')
                    ->toggleable(isToggledHiddenByDefault: true),
            ])))
            ->filters([
                SelectFilter::make('stand')
                    ->label('Status')
                    ->options(['offen' => 'Offen', 'erledigt' => 'Erledigt'])
                    ->default('offen')
                    ->query(fn (Builder $query, array $data) => match ($data['value'] ?? null) {
                        'offen' => $query->offen(),
                        'erledigt' => $query->erledigt(),
                        default => $query,
                    }),
            ])
            ->recordActions(self::aktionen())
            ->emptyStateHeading('Keine Wiedervorlagen')
            ->emptyStateDescription('Leg eine an, wenn du zu einem Datum an etwas erinnert werden willst.')
            ->emptyStateIcon('heroicon-o-bell-alert');
    }

    /** @return array<int, Action> */
    public static function aktionen(): array
    {
        return [
            Action::make('erledigen')
                ->label('Erledigt')
                ->icon('heroicon-o-check')
                ->color('success')
                ->visible(fn (Wiedervorlage $r) => ! $r->istErledigt())
                ->modalHeading('Wiedervorlage erledigen')
                ->modalSubmitActionLabel('Erledigt')
                ->schema([
                    TextInput::make('notiz')->label('Ergebnis (optional)')->maxLength(255),
                ])
                ->action(function (Wiedervorlage $r, array $data): void {
                    $r->erledigen(auth()->user(), $data['notiz'] ?? null);
                    Notification::make()->title('Erledigt')->success()->send();
                }),

            Action::make('verschieben')
                ->label('Verschieben')
                ->icon('heroicon-o-calendar')
                ->color('gray')
                ->visible(fn (Wiedervorlage $r) => ! $r->istErledigt())
                ->modalHeading('Wiedervorlage verschieben')
                ->modalSubmitActionLabel('Verschieben')
                ->schema([
                    DatePicker::make('datum')->label('Neues Datum')->required()->native(false)->displayFormat('d.m.Y')
                        ->minDate(today())->default(today()->addWeek()),
                    TextInput::make('notiz')->label('Grund (optional)')->maxLength(255),
                ])
                ->action(function (Wiedervorlage $r, array $data): void {
                    $r->verschieben(Carbon::parse($data['datum']), auth()->user(), $data['notiz'] ?? null);
                    Notification::make()->title('Verschoben auf '.$r->datum->format('d.m.Y'))->success()->send();
                }),

            Action::make('wiederOeffnen')
                ->label('Wieder öffnen')
                ->icon('heroicon-o-arrow-uturn-left')
                ->color('gray')
                ->visible(fn (Wiedervorlage $r) => $r->istErledigt())
                ->action(fn (Wiedervorlage $r) => $r->wiederOeffnen(auth()->user())),

            EditAction::make()->label('Ändern'),
            DeleteAction::make()->label('Löschen'),
        ];
    }
}
