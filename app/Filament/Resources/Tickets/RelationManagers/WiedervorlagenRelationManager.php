<?php

namespace App\Filament\Resources\Tickets\RelationManagers;

use App\Filament\Formulare\Wiedervorlageformular;
use App\Filament\Resources\Wiedervorlagen\Tables\WiedervorlagenTable;
use Filament\Actions\CreateAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Schemas\Schema;
use Filament\Tables\Table;

/** Wiedervorlagen an dieser Stelle — dieselbe Tabelle wie die Liste (NID-65). */
class WiedervorlagenRelationManager extends RelationManager
{
    protected static string $relationship = 'wiedervorlagen';

    protected static ?string $title = 'Wiedervorlagen';

    protected static ?string $modelLabel = 'Wiedervorlage';

    protected static ?string $pluralModelLabel = 'Wiedervorlagen';

    protected static string|\BackedEnum|null $icon = 'heroicon-o-bell-alert';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components(Wiedervorlageformular::felder(mitKundenwahl: false, mitTicketwahl: false, customerId: $this->getOwnerRecord()->customer_id));
    }

    public function table(Table $table): Table
    {
        return WiedervorlagenTable::configure($table, mitKunde: false, mitTicket: false)
            ->recordTitleAttribute('notiz')
            ->headerActions([
                CreateAction::make()
                    ->label('Wiedervorlage anlegen')
                    ->mutateDataUsing(function (array $data): array {
                        $data['customer_id'] = $this->getOwnerRecord()->customer_id;

                        return $data;
                    }),
            ]);
    }
}
