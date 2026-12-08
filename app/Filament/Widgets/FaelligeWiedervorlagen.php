<?php

namespace App\Filament\Widgets;

use App\Models\Wiedervorlage;
use Filament\Widgets\Widget;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * Wiedervorlagen, die heute dran oder überfällig sind — auf der Wache.
 *
 * "Was an mir hängt": die, die ich angelegt habe (auch über Sunny, die für
 * mich handelt), und die an Tickets, die mir zugewiesen sind. Wie die
 * anderen Karten erscheint sie nur, wenn etwas ansteht.
 */
class FaelligeWiedervorlagen extends Widget
{
    protected string $view = 'filament.widgets.faellige-wiedervorlagen';

    protected static ?int $sort = 2;

    protected int|string|array $columnSpan = 'full';

    private const GRENZE = 8;

    /** @var Collection<int, Wiedervorlage>|null */
    private ?Collection $geladen = null;

    /** @return Collection<int, Wiedervorlage> */
    public function getWiedervorlagen(): Collection
    {
        return $this->geladen ??= self::abfrage()?->with(['customer:id,name', 'ticket.customer:id,kuerzel'])->limit(self::GRENZE)->get() ?? collect();
    }

    public function getAnzahl(): int
    {
        return self::abfrage()?->count() ?? 0;
    }

    /** @return Builder<Wiedervorlage>|null */
    public static function abfrage(): ?Builder
    {
        $nutzer = auth()->user();

        if ($nutzer === null || $nutzer->istKunde()) {
            return null;
        }

        return Wiedervorlage::query()
            ->sichtbarFuer($nutzer)
            ->faellig()
            ->where(fn (Builder $q) => $q
                ->where('erstellt_von', $nutzer->getKey())
                ->orWhereHas('ticket', fn (Builder $t) => $t->where('assigned_to', $nutzer->getKey())))
            ->nachDringlichkeit();
    }

    public static function canView(): bool
    {
        return self::abfrage()?->exists() ?? false;
    }
}
