<?php

namespace App\Filament\Resources\Wiedervorlagen;

use App\Filament\Formulare\Wiedervorlageformular;
use App\Filament\Resources\Wiedervorlagen\Pages\ListWiedervorlagen;
use App\Filament\Resources\Wiedervorlagen\Tables\WiedervorlagenTable;
use App\Models\Wiedervorlage;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Alle Wiedervorlagen — fällige oben (NID-65).
 *
 * Am Kunden und am Ticket gibt es dieselbe Tabelle als Reiter. Diese Seite
 * beantwortet die Frage über alle Kunden hinweg: "wo muss ich nachfassen?"
 */
class WiedervorlageResource extends Resource
{
    protected static ?string $model = Wiedervorlage::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBellAlert;

    protected static ?string $navigationLabel = 'Wiedervorlagen';

    protected static ?string $slug = 'wiedervorlagen';

    protected static ?string $modelLabel = 'Wiedervorlage';

    protected static ?string $pluralModelLabel = 'Wiedervorlagen';

    /** Direkt hinter der Messe: beides ist ein Datum, an dem etwas zu tun ist. */
    protected static ?int $navigationSort = 13;

    protected static ?string $recordTitleAttribute = 'notiz';

    /** Die Zahl am Menüpunkt: wie viele heute dran oder überfällig sind. */
    public static function getNavigationBadge(): ?string
    {
        $nutzer = auth()->user();

        if ($nutzer === null) {
            return null;
        }

        $anzahl = Wiedervorlage::query()->sichtbarFuer($nutzer)->faellig()->count();

        return $anzahl > 0 ? (string) $anzahl : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema
            ->columns(2)
            ->components(Wiedervorlageformular::felder(mitKundenwahl: true, mitTicketwahl: true));
    }

    public static function table(Table $table): Table
    {
        return WiedervorlagenTable::configure($table);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->sichtbarFuer(auth()->user());
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->istKunde() === false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListWiedervorlagen::route('/'),
        ];
    }
}
